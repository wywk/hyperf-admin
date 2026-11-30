<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace App\Support;

use RuntimeException;

/**
 * WebAuthn 底层校验原语：base64url、clientDataJSON / authData 解析、签名验证。
 *
 * 严格校验点（对应 WebAuthn Level 2 规范的核心安全要求）：
 * - clientData.type 必须是 webauthn.create / webauthn.get
 * - clientData.origin 必须与配置的可信 origin 完全一致（防钓鱼）
 * - clientData.challenge 必须与服务端签发的一次性 challenge 一致（防重放）
 * - authData 前 32 字节是 rpIdHash，须等于 SHA256(rpId)
 * - flags.UP（用户存在）必须为 1
 * - 注册时 flags.AT（attested credential data）须存在，从中提取 credentialId 与 COSE 公钥
 * - 签名验证用 COSE 公钥（支持 ES256 / RS256），认证数据为 authData || SHA256(clientDataJSON)
 * - signCount 单调递增（双方都 > 0 时），防克隆凭证
 */
final class WebAuthn
{
    public const TYPE_CREATE = 'webauthn.create';

    public const TYPE_GET = 'webauthn.get';

    public static function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $value): string
    {
        $remainder = strlen($value) % 4;
        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) {
            throw new RuntimeException('base64url 解码失败');
        }

        return $decoded;
    }

    /**
     * 解析并校验 clientDataJSON。
     *
     * @return array{type: string, origin: string, challenge: string, raw: string}
     */
    public static function parseClientData(string $clientDataJson, string $expectedType, string $challenge, array $allowedOrigins): array
    {
        $decoded = json_decode($clientDataJson, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('clientDataJSON 不是合法 JSON');
        }
        if (($decoded['type'] ?? '') !== $expectedType) {
            throw new RuntimeException('客户端数据类型不匹配');
        }
        $origin = (string) ($decoded['origin'] ?? '');
        if (! in_array($origin, $allowedOrigins, true)) {
            throw new RuntimeException('来源 origin 不在可信列表中');
        }
        $clientChallenge = self::base64UrlDecode((string) ($decoded['challenge'] ?? ''));
        $expected = self::base64UrlDecode($challenge);
        if (! hash_equals($expected, $clientChallenge)) {
            throw new RuntimeException('challenge 校验失败');
        }

        return [
            'type' => (string) $decoded['type'],
            'origin' => $origin,
            'challenge' => (string) $decoded['challenge'],
            'raw' => $clientDataJson,
        ];
    }

    /**
     * 解析 authenticatorData，校验 rpIdHash 与标志位。
     *
     * @return array{rpIdHash: string, flags: int, signCount: int, attested: ?array{credential_id: string, cose: array, cose_raw: string, aaguid: string}}
     */
    public static function parseAuthenticatorData(string $authData, string $rpId, bool $expectAttestation): array
    {
        if (strlen($authData) < 37) {
            throw new RuntimeException('authData 长度不足');
        }
        $rpIdHash = substr($authData, 0, 32);
        if (! hash_equals(hash('sha256', $rpId, true), $rpIdHash)) {
            throw new RuntimeException('rpIdHash 校验失败（不是本站点的凭证）');
        }
        $flags = ord($authData[32]);
        $up = ($flags & 0x01) !== 0;
        if (! $up) {
            throw new RuntimeException('用户未通过验证（UP 标志缺失）');
        }
        $signCount = unpack('N', substr($authData, 33, 4))[1];

        $attested = null;
        $at = ($flags & 0x40) !== 0;
        if ($expectAttestation) {
            if (! $at) {
                throw new RuntimeException('注册数据缺少凭证信息（AT 标志缺失）');
            }
            $offset = 37;
            $aaguid = substr($authData, $offset, 16);
            $offset += 16;
            $credIdLen = unpack('n', substr($authData, $offset, 2))[1];
            $offset += 2;
            $credentialId = substr($authData, $offset, $credIdLen);
            $offset += $credIdLen;
            $coseBytes = substr($authData, $offset);
            $cose = Cbor::decode($coseBytes);
            if (! is_array($cose)) {
                throw new RuntimeException('COSE 公钥格式错误');
            }
            $attested = ['credential_id' => $credentialId, 'cose' => $cose, 'cose_raw' => $coseBytes, 'aaguid' => $aaguid];
        }

        return ['rpIdHash' => $rpIdHash, 'flags' => $flags, 'signCount' => (int) $signCount, 'attested' => $attested];
    }

    /**
     * 把 COSE_Key 转成 PEM 公钥并验证签名。
     *
     * @param array<string, mixed> $cose
     */
    public static function verifySignature(array $cose, string $authData, string $clientDataJson, string $signature): void
    {
        $alg = (int) ($cose['3'] ?? 0);
        $pem = match ($alg) {
            -7 => self::es256Pem($cose),    // ECDSA SHA-256
            -257 => self::rs256Pem($cose),  // RSASSA-PKCS1-v1_5 SHA-256
            default => throw new RuntimeException('不支持的签名算法: ' . $alg),
        };
        $signedData = $authData . hash('sha256', $clientDataJson, true);
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new RuntimeException('公钥解析失败');
        }
        $ok = openssl_verify($signedData, $signature, $key, $alg === -7 ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new RuntimeException('签名验证失败');
        }
    }

    /**
     * ES256：COSE 的 -1=crv, -2=x, -3=y → 未压缩点 04||x||y 的 EC 公钥。
     *
     * @param array<string, mixed> $cose
     */
    private static function es256Pem(array $cose): string
    {
        $x = self::base64UrlDecode((string) ($cose['-2'] ?? ''));
        $y = self::base64UrlDecode((string) ($cose['-3'] ?? ''));
        if (strlen($x) !== 32 || strlen($y) !== 32) {
            throw new RuntimeException('ES256 公钥坐标长度不正确');
        }
        $point = "\x04" . $x . $y;
        // prime256v1 的 DER SubjectPublicKeyInfo 前缀（固定 26 字节）
        $prefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        if ($prefix === false) {
            throw new RuntimeException('无法构造 EC 公钥前缀');
        }

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($prefix . $point), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    /**
     * RS256：COSE 的 -1=n, -2=e → DER 编码的 RSA 公钥。
     *
     * @param array<string, mixed> $cose
     */
    private static function rs256Pem(array $cose): string
    {
        $n = self::base64UrlDecode((string) ($cose['-1'] ?? ''));
        $e = self::base64UrlDecode((string) ($cose['-2'] ?? ''));
        if ($n === '' || $e === '') {
            throw new RuntimeException('RS256 公钥参数缺失');
        }
        $rsa = [
            'n' => self::toBignum($n),
            'e' => self::toBignum($e),
        ];
        $rsaDer = self::encodeSequence(self::encodeInteger($rsa['n']) . self::encodeInteger($rsa['e']));
        $bitString = "\x03" . self::encodeLength(strlen($rsaDer) + 1) . "\x00" . $rsaDer;
        $spki = self::encodeSequence(hex2bin('300d06092a864886f70d0101010500') . $bitString);

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private static function toBignum(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            $bytes = "\x00";
        }
        // DER INTEGER 正数高位需补 0
        return (ord($bytes[0]) & 0x80) !== 0 ? "\x00" . $bytes : $bytes;
    }

    private static function encodeInteger(string $value): string
    {
        return "\x02" . self::encodeLength(strlen($value)) . $value;
    }

    private static function encodeSequence(string $content): string
    {
        return "\x30" . self::encodeLength(strlen($content)) . $content;
    }

    private static function encodeLength(int $length): string
    {
        if ($length < 128) {
            return chr($length);
        }
        $bytes = '';
        while ($length > 0) {
            $bytes = chr($length & 0xFF) . $bytes;
            $length >>= 8;
        }

        return chr(0x80 | strlen($bytes)) . $bytes;
    }
}
