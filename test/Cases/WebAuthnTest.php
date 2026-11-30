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

namespace HyperfTest\Cases;

use App\Support\Cbor;
use App\Support\WebAuthn;
use Hyperf\Testing\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
class WebAuthnTest extends TestCase
{
    public function testCborDecodesWebAuthnTypes(): void
    {
        // map{-1: "K", 1: 2, 2: [1,2,3], 3: h'0102', 4: "文本", 5: true, 6: false}
        $hex = 'a720614b01020283010203034201020466e69687e69cac05f506f4';
        $decoded = Cbor::decode(hex2bin($hex));
        $this->assertIsArray($decoded);
        $this->assertSame('K', $decoded['-1']);
        $this->assertSame(2, $decoded[1]);
        $this->assertSame([1, 2, 3], $decoded[2]);
        $this->assertSame("\x01\x02", $decoded[3]);
        $this->assertSame('文本', $decoded[4]);
        $this->assertTrue($decoded[5]);
        $this->assertFalse($decoded[6]);
    }

    public function testBase64UrlRoundTrip(): void
    {
        $binary = random_bytes(32);
        $encoded = WebAuthn::base64UrlEncode($binary);
        $this->assertStringNotContainsString('+', $encoded);
        $this->assertStringNotContainsString('/', $encoded);
        $this->assertStringNotContainsString('=', $encoded);
        $this->assertSame($binary, WebAuthn::base64UrlDecode($encoded));
    }

    public function testClientDataValidationRejectsWrongOriginAndChallenge(): void
    {
        $challenge = WebAuthn::base64UrlEncode(random_bytes(32));
        $client = json_encode([
            'type' => WebAuthn::TYPE_GET,
            'challenge' => $challenge,
            'origin' => 'http://localhost:5173',
        ], JSON_UNESCAPED_UNICODE);
        $parsed = WebAuthn::parseClientData($client, WebAuthn::TYPE_GET, $challenge, ['http://localhost:5173']);
        $this->assertSame(WebAuthn::TYPE_GET, $parsed['type']);

        try {
            WebAuthn::parseClientData($client, WebAuthn::TYPE_GET, $challenge, ['https://evil.example']);
            $this->fail('不可信 origin 应被拒绝');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('origin', $e->getMessage());
        }

        try {
            WebAuthn::parseClientData($client, WebAuthn::TYPE_GET, WebAuthn::base64UrlEncode(random_bytes(32)), ['http://localhost:5173']);
            $this->fail('challenge 不匹配应被拒绝');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('challenge', $e->getMessage());
        }
    }

    public function testEs256SignatureVerificationEndToEnd(): void
    {
        // 进程内生成密钥对，仅用于验证签名链路，不向外部输出密钥材料
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($private);
        $details = openssl_pkey_get_details($private);
        $x = substr($details['ec']['x'], 0, 32);
        $y = substr($details['ec']['y'], 0, 32);
        $cose = ['3' => -7, '-2' => WebAuthn::base64UrlEncode($x), '-3' => WebAuthn::base64UrlEncode($y)];

        $client = json_encode(['type' => WebAuthn::TYPE_GET, 'challenge' => 'x', 'origin' => 'http://localhost:5173'], JSON_UNESCAPED_UNICODE);
        $authData = hash('sha256', 'localhost', true) . "\x01" . pack('N', 7);
        $signature = '';
        openssl_sign($authData . hash('sha256', $client, true), $signature, $private, OPENSSL_ALGO_SHA256);

        WebAuthn::verifySignature($cose, $authData, $client, $signature);
        $this->assertTrue(true, '合法签名应验证通过');

        try {
            WebAuthn::verifySignature($cose, $authData, $client, strrev($signature));
            $this->fail('被篡改的签名应被拒绝');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('签名验证失败', $e->getMessage());
        }
    }

    public function testAuthenticatorDataChecksRpIdAndFlags(): void
    {
        $authData = hash('sha256', 'localhost', true) . "\x01" . pack('N', 3);
        $parsed = WebAuthn::parseAuthenticatorData($authData, 'localhost', false);
        $this->assertSame(3, $parsed['signCount']);
        $this->assertNull($parsed['attested']);

        try {
            WebAuthn::parseAuthenticatorData($authData, 'evil.example', false);
            $this->fail('rpId 不匹配应被拒绝');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('rpIdHash', $e->getMessage());
        }
    }
}
