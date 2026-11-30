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
 * 开放平台 Secret 的对称加密（AES-256-GCM）。
 *
 * 设计取舍：HMAC 签名鉴权要求服务端能还原明文 secret，bcrypt 等单向哈希做不到，
 * 因此 secret 以密文落库——加密密钥由 JWT_SECRET 派生，数据库泄露不会直接暴露 secret。
 */
class SecretCipher
{
    private string $key;

    public function __construct(?string $masterSecret = null)
    {
        $master = $masterSecret ?? (getenv('JWT_SECRET') ?: '');
        if ($master === '') {
            throw new RuntimeException('缺少 JWT_SECRET，无法加密开放平台 Secret');
        }
        $this->key = hash('sha256', $master . ':openapi', true);
    }

    public function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('Secret 加密失败');
        }

        // iv(12) + tag(16) + ciphertext，整体 base64
        return base64_encode($iv . $tag . $cipher);
    }

    public function decrypt(string $payload): string
    {
        $raw = base64_decode($payload, true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Secret 密文格式无效');
        }

        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);

        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new RuntimeException('Secret 解密失败（密钥是否变更过？）');
        }

        return $plain;
    }

    /**
     * 计算开放接口请求签名（与调用方约定一致）：
     * hex(hmac_sha256(secret, "METHOD\nPATH\nTIMESTAMP\nsha256_hex(BODY)")).
     */
    public function sign(string $secret, string $method, string $path, string $timestamp, string $body): string
    {
        $stringToSign = implode("\n", [
            strtoupper($method),
            $path,
            $timestamp,
            hash('sha256', $body),
        ]);

        return hash_hmac('sha256', $stringToSign, $secret);
    }
}
