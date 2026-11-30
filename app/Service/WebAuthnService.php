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

namespace App\Service;

use App\Common\ApiCode;
use App\Exception\BusinessException;
use App\Model\User;
use App\Model\WebAuthnCredential;
use App\Support\Cbor;
use App\Support\WebAuthn;
use Hyperf\Context\Context;
use Hyperf\Redis\Redis;
use RuntimeException;
use Throwable;

/**
 * WebAuthn 通行密钥服务。
 *
 * 注册与认证流程都把一次性 challenge 存 Redis（5 分钟有效、取一次即删），
 * 凭证公钥以 COSE 原始字节存库，登录成功后复用 AuthService::finishLogin 签发 token。
 */
class WebAuthnService
{
    private const CHALLENGE_TTL = 300;

    private const CHALLENGE_PREFIX = 'webauthn:challenge:';

    public function __construct(
        protected Redis $redis,
        protected AuthService $authService,
        protected ConfigService $config
    ) {
    }

    /**
     * 是否启用通行密钥登录。
     */
    public function isEnabled(): bool
    {
        return $this->config->bool('webauthn_enabled', false);
    }

    /**
     * 前端渲染登录入口用：只在启用时返回 rpId 与已登记凭据数（不暴露 credentialId）。
     *
     * @return array{enabled: bool, rp_id: string}
     */
    public function loginOptions(): array
    {
        return ['enabled' => $this->isEnabled(), 'rp_id' => $this->rpId()];
    }

    /**
     * 生成注册挑战（需登录）。
     *
     * @return array<string, mixed>
     */
    public function registrationOptions(User $user): array
    {
        $this->assertEnabled();
        $challenge = $this->issueChallenge('reg:' . $user->id);

        return [
            'challenge' => $challenge,
            'rp' => ['name' => $this->config->string('webauthn_rp_name', 'Hyperf Admin'), 'id' => $this->rpId()],
            'user' => [
                'id' => WebAuthn::base64UrlEncode((string) $user->id),
                'name' => (string) $user->username,
                'displayName' => (string) ($user->nickname ?: $user->username),
            ],
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => -7],   // ES256
                ['type' => 'public-key', 'alg' => -257], // RS256
            ],
            'authenticatorSelection' => [
                'authenticatorAttachment' => 'platform',
                'userVerification' => 'preferred',
                'residentKey' => 'preferred',
            ],
            'timeout' => 60000,
            'attestation' => 'none',
        ];
    }

    /**
     * 生成认证挑战（登录页用，可指定用户名缩小凭据范围）。
     *
     * @return array<string, mixed>
     */
    public function authenticationOptions(string $username = ''): array
    {
        $this->assertEnabled();
        $challenge = $this->issueChallenge('auth:' . $username);
        $allowCredentials = [];
        if ($username !== '') {
            /** @var null|User $user */
            $user = User::query()->where('username', $username)->first();
            if ($user !== null) {
                foreach (WebAuthnCredential::query()->where('user_id', $user->id)->get() as $cred) {
                    /* @var WebAuthnCredential $cred */
                    $allowCredentials[] = [
                        'type' => 'public-key',
                        'id' => (string) $cred->credential_id,
                        'transports' => (string) $cred->transport !== '' ? explode(',', (string) $cred->transport) : [],
                    ];
                }
            }
        }

        return [
            'challenge' => $challenge,
            'rpId' => $this->rpId(),
            'allowCredentials' => $allowCredentials,
            'userVerification' => 'preferred',
            'timeout' => 60000,
        ];
    }

    /**
     * 已登录用户列出自己的通行密钥（脱敏，不返回公钥）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function credentials(User $user): array
    {
        return WebAuthnCredential::query()->where('user_id', $user->id)->orderByDesc('id')
            ->get()->map(static fn ($c) => [
                'id' => (int) $c->id,
                'device_name' => (string) $c->device_name,
                'transport' => (string) $c->transport,
                'last_used_at' => $c->last_used_at?->toDateTimeString(),
                'created_at' => $c->created_at?->toDateTimeString(),
            ])->all();
    }

    /**
     * 注册凭证：校验 attestation，落库。
     *
     * @param array<string, mixed> $payload
     */
    public function register(User $user, array $payload): WebAuthnCredential
    {
        $this->assertEnabled();
        $clientDataJson = (string) ($payload['clientDataJSON'] ?? '');
        $attestationObject = (string) ($payload['attestationObject'] ?? '');
        if ($clientDataJson === '' || $attestationObject === '') {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '缺少 WebAuthn 注册数据');
        }

        $challenge = $this->consumeChallenge('reg:' . $user->id);
        $client = WebAuthn::parseClientData($clientDataJson, WebAuthn::TYPE_CREATE, $challenge, $this->origins());
        $attestation = WebAuthn::base64UrlDecode($attestationObject);
        $decoded = Cbor::decode($attestation);
        $authData = is_array($decoded) ? (string) ($decoded['authData'] ?? '') : '';
        if ($authData === '') {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, 'attestationObject 缺少 authData');
        }
        $parsed = WebAuthn::parseAuthenticatorData($authData, $this->rpId(), true);
        $attested = $parsed['attested'];
        if ($attested === null) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '无法解析凭证信息');
        }

        // "none" attestation 不做 attStmt 签名校验（平台认证器常见）；有签名时按 COSE 公钥验
        $stmt = is_array($decoded) ? ($decoded['attStmt'] ?? null) : null;
        if (is_array($stmt) && isset($stmt['sig'])) {
            WebAuthn::verifySignature($attested['cose'], $authData, $client['raw'], (string) $stmt['sig']);
        }

        $credentialId = WebAuthn::base64UrlEncode($attested['credential_id']);
        // 直接存 authenticator 返回的 COSE 原始字节，认证时原样解码，避免重编码差异
        $publicKey = WebAuthn::base64UrlEncode($attested['cose_raw']);
        $exists = WebAuthnCredential::query()->where('credential_id', $credentialId)->exists();
        if ($exists) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '该通行密钥已登记');
        }

        return WebAuthnCredential::query()->create([
            'user_id' => (int) $user->id,
            'credential_id' => $credentialId,
            'public_key' => $publicKey,
            'sign_count' => $parsed['signCount'],
            'device_name' => mb_substr(trim((string) ($payload['device_name'] ?? '')) ?: '通行密钥', 0, 64),
            'transport' => implode(',', array_map('strval', (array) ($payload['transports'] ?? []))),
        ]);
    }

    /**
     * 删除自己的通行密钥。
     */
    public function remove(User $user, int $credentialId): void
    {
        $cred = WebAuthnCredential::query()->where('id', $credentialId)->where('user_id', $user->id)->first();
        if ($cred === null) {
            throw new BusinessException(ApiCode::NOT_FOUND, '通行密钥不存在');
        }
        $cred->delete();
    }

    /**
     * 认证登录：校验断言签名 → 签发 token。
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function authenticate(array $payload, string $ip = '', string $userAgent = ''): array
    {
        $this->assertEnabled();
        $credentialId = (string) ($payload['id'] ?? '');
        $clientDataJson = (string) ($payload['clientDataJSON'] ?? '');
        $authDataStr = (string) ($payload['authenticatorData'] ?? '');
        $signature = (string) ($payload['signature'] ?? '');
        $username = trim((string) ($payload['username'] ?? ''));
        if ($credentialId === '' || $clientDataJson === '' || $authDataStr === '' || $signature === '') {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '缺少 WebAuthn 认证数据');
        }

        /** @var null|WebAuthnCredential $cred */
        $cred = WebAuthnCredential::query()->where('credential_id', $credentialId)->first();
        if ($cred === null) {
            throw new BusinessException(ApiCode::UNAUTHORIZED, '未登记的通行密钥');
        }
        /** @var null|User $user */
        $user = User::query()->find($cred->user_id);
        if ($user === null || ! $user->isEnabled()) {
            throw new BusinessException(ApiCode::FORBIDDEN, '账号不存在或已禁用');
        }
        // 认证挑战按用户名签发，登录时必须提供同一用户名（避免凭据枚举）
        $challenge = $this->consumeChallenge('auth:' . $username);
        $client = WebAuthn::parseClientData($clientDataJson, WebAuthn::TYPE_GET, $challenge, $this->origins());
        $authData = WebAuthn::base64UrlDecode($authDataStr);
        $parsed = WebAuthn::parseAuthenticatorData($authData, $this->rpId(), false);

        $cose = Cbor::decode(WebAuthn::base64UrlDecode((string) $cred->public_key));
        if (! is_array($cose)) {
            throw new BusinessException(ApiCode::UNAUTHORIZED, '凭证公钥损坏');
        }
        WebAuthn::verifySignature($cose, $authData, $client['raw'], WebAuthn::base64UrlDecode($signature));

        // 防克隆：计数器必须递增（设备不支持时双方都为 0，跳过）
        if ((int) $cred->sign_count > 0 && $parsed['signCount'] <= (int) $cred->sign_count) {
            throw new BusinessException(ApiCode::UNAUTHORIZED, '检测到凭证签名计数器异常，可能已被克隆');
        }
        $cred->sign_count = $parsed['signCount'];
        $cred->last_used_at = date('Y-m-d H:i:s');
        $cred->save();

        return $this->authService->finishLogin($user, $ip, $userAgent);
    }

    private function assertEnabled(): void
    {
        if (! $this->isEnabled()) {
            throw new BusinessException(ApiCode::FORBIDDEN, '通行密钥登录未启用');
        }
    }

    private function issueChallenge(string $scope): string
    {
        $challenge = WebAuthn::base64UrlEncode(random_bytes(32));
        $this->redis->setex(self::CHALLENGE_PREFIX . $scope, self::CHALLENGE_TTL, $challenge);

        return $challenge;
    }

    private function consumeChallenge(string $scope): string
    {
        try {
            $value = $this->redis->get(self::CHALLENGE_PREFIX . $scope);
        } catch (Throwable $e) {
            throw new RuntimeException('无法读取挑战值：' . $e->getMessage());
        }
        if (! is_string($value) || $value === '') {
            throw new BusinessException(ApiCode::UNAUTHORIZED, '挑战值已失效，请重试');
        }
        $this->redis->del(self::CHALLENGE_PREFIX . $scope);

        return $value;
    }

    /**
     * 可信 RP ID：默认取请求域名，可通过配置固定（正式部署建议固定）。
     */
    private function rpId(): string
    {
        $configured = trim($this->config->string('webauthn_rp_id', ''));
        if ($configured !== '') {
            return $configured;
        }
        // 由 Controller 在上下文注入 host；兜底本地开发域名
        $host = (string) (Context::get('webauthn_host') ?? 'localhost');

        return preg_replace('/:\d+$/', '', $host) ?: 'localhost';
    }

    /**
     * 可信 origin 列表。
     *
     * @return array<int, string>
     */
    private function origins(): array
    {
        $configured = trim($this->config->string('webauthn_origins', ''));
        if ($configured !== '') {
            return array_values(array_filter(array_map('trim', explode(',', $configured))));
        }
        $host = (string) (Context::get('webauthn_origin') ?? 'http://localhost:5173');

        return [$host];
    }
}
