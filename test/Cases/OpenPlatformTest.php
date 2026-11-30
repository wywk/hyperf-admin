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

use App\Exception\BusinessException;
use App\Middleware\OpenApiAuthMiddleware;
use App\Model\ApiKey;
use App\Model\User;
use App\Model\UserSocial;
use App\Service\ApiKeyService;
use App\Service\Social\SocialAuthService;
use App\Service\Social\SocialUser;
use App\Support\SecretCipher;
use Hyperf\Context\ApplicationContext;
use Hyperf\Testing\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
class OpenPlatformTest extends TestCase
{
    private SecretCipher $cipher;

    private ApiKeyService $keys;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cipher = new SecretCipher('test-master-secret');
        $this->keys = ApplicationContext::getContainer()->get(ApiKeyService::class);
    }

    public function testSecretCipherRoundTripAndSign(): void
    {
        $secret = 'sk_' . bin2hex(random_bytes(16));
        $cipher = $this->cipher->encrypt($secret);

        $this->assertNotSame($secret, $cipher, '密文不应等于明文');
        $this->assertSame($secret, $this->cipher->decrypt($cipher), '解密应还原明文');

        $sig1 = $this->cipher->sign($secret, 'GET', '/open/v1/ping', '1700000000', '');
        $sig2 = $this->cipher->sign($secret, 'GET', '/open/v1/ping', '1700000000', '');
        $sig3 = $this->cipher->sign($secret, 'POST', '/open/v1/ping', '1700000000', '');

        $this->assertSame($sig1, $sig2, '同样输入签名应一致');
        $this->assertNotSame($sig1, $sig3, '方法不同签名应不同');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $sig1);
    }

    public function testSecretCipherRejectsTamperedPayload(): void
    {
        $cipher = $this->cipher->encrypt('sk_secret_value');
        $raw = base64_decode($cipher, true);
        $this->assertNotFalse($raw);
        $tampered = base64_encode(substr($raw, 0, -1) . chr(ord(substr($raw, -1)) ^ 1));

        $this->expectException(RuntimeException::class);
        $this->cipher->decrypt($tampered);
    }

    public function testCreateRotateAndDeleteApiKey(): void
    {
        $issued = $this->keys->create('单测 Key', [ApiKey::SCOPE_USERS_READ], null, 1);

        $this->assertStringStartsWith('ak_', $issued['key_id']);
        $this->assertStringStartsWith('sk_', $issued['secret']);
        $this->assertSame([ApiKey::SCOPE_USERS_READ], $issued['scopes']);

        /** @var null|ApiKey $row */
        $row = ApiKey::query()->find($issued['id']);
        $this->assertNotNull($row);
        $this->assertNotSame($issued['secret'], (string) $row->secret_cipher, '库里只存密文');

        $rotated = $this->keys->rotate($issued['id']);
        $this->assertNotSame($issued['secret'], $rotated['secret'], '轮换应换发新 secret');

        $this->keys->setStatus($issued['id'], ApiKey::STATUS_DISABLED);
        $this->assertSame(ApiKey::STATUS_DISABLED, (int) ApiKey::query()->find($issued['id'])?->status);

        $this->keys->delete($issued['id']);
        $this->assertNull(ApiKey::query()->find($issued['id']));
    }

    public function testInvalidScopesAreFiltered(): void
    {
        $issued = $this->keys->create('范围过滤', [ApiKey::SCOPE_USERS_READ, 'invalid.scope'], null, 1);
        $this->assertSame([ApiKey::SCOPE_USERS_READ], $issued['scopes']);
        $this->keys->delete($issued['id']);
    }

    public function testSocialBindThenReloginReusesSameUser(): void
    {
        $service = ApplicationContext::getContainer()->get(SocialAuthService::class);
        $openid = 'test_github_' . bin2hex(random_bytes(6));
        $identity = new SocialUser(
            provider: UserSocial::PROVIDER_GITHUB,
            openid: $openid,
            nickname: '测试用户',
            email: $openid . '@example.test',
        );

        // 用反射直接测绑定逻辑（不依赖真实 OAuth 网络）
        $method = new ReflectionMethod(SocialAuthService::class, 'bindOrRegister');
        $method->setAccessible(true);
        $user1 = $method->invoke($service, $identity);
        $user2 = $method->invoke($service, $identity);

        $this->assertSame($user1->id, $user2->id, '同一第三方身份应复用同一账号');
        $this->assertSame(1, UserSocial::query()
            ->where('provider', UserSocial::PROVIDER_GITHUB)
            ->where('openid', $openid)->count());

        // 清理本次创建的绑定与用户
        UserSocial::query()->where('openid', $openid)->delete();
        User::query()->where('id', $user1->id)->delete();
    }

    public function testUnsupportedSocialProviderRejected(): void
    {
        $service = ApplicationContext::getContainer()->get(SocialAuthService::class);

        $this->expectException(BusinessException::class);
        $service->redirect('unknown_provider', 'http://localhost/callback');
    }

    public function testAvailableScopesCoverAllModules(): void
    {
        $scopes = $this->keys->availableScopes();

        foreach ([
            ApiKey::SCOPE_USERS_READ,
            ApiKey::SCOPE_DEPARTMENTS_READ,
            ApiKey::SCOPE_ROLES_READ,
            ApiKey::SCOPE_DICTS_READ,
            ApiKey::SCOPE_NOTIFICATIONS_PUSH,
        ] as $scope) {
            $this->assertArrayHasKey($scope, $scopes);
        }
    }

    public function testRouteScopeMappingSupportsModulePlaceholders(): void
    {
        $method = new ReflectionMethod(OpenApiAuthMiddleware::class, 'resolveScope');
        $method->setAccessible(true);

        $this->assertSame('', $method->invoke(null, '/ping'));
        $this->assertSame(ApiKey::SCOPE_USERS_READ, $method->invoke(null, '/users'));
        $this->assertSame(ApiKey::SCOPE_USERS_READ, $method->invoke(null, '/users/12'));
        $this->assertSame(ApiKey::SCOPE_DEPARTMENTS_READ, $method->invoke(null, '/departments'));
        $this->assertSame(ApiKey::SCOPE_ROLES_READ, $method->invoke(null, '/roles'));
        $this->assertSame(ApiKey::SCOPE_DICTS_READ, $method->invoke(null, '/dicts/common_status'));
        $this->assertSame(ApiKey::SCOPE_NOTIFICATIONS_PUSH, $method->invoke(null, '/notifications'));
        $this->assertNull($method->invoke(null, '/unknown'));
        $this->assertNull($method->invoke(null, '/users/1/extra'));
    }

    public function testSignedRequestsReachEveryReadOnlyModule(): void
    {
        // 每次新建 Key，key_id 不同可避免测试重跑时命中防重放缓存
        $issued = $this->keys->create('模块联调 Key', [
            ApiKey::SCOPE_USERS_READ,
            ApiKey::SCOPE_DEPARTMENTS_READ,
            ApiKey::SCOPE_ROLES_READ,
            ApiKey::SCOPE_DICTS_READ,
        ], null, 1);

        try {
            foreach ([
                '/open/v1/ping',
                '/open/v1/users',
                '/open/v1/users/1',
                '/open/v1/departments',
                '/open/v1/roles',
                '/open/v1/dicts/common_status',
            ] as $path) {
                $timestamp = (string) time();
                $signature = $this->cipher->sign($issued['secret'], 'GET', $path, $timestamp, '');
                $resp = $this->get($path, [], [
                    'X-API-Key' => $issued['key_id'],
                    'X-API-Timestamp' => $timestamp,
                    'X-API-Signature' => $signature,
                ]);

                $body = $resp->json();
                $this->assertSame(0, $body['code'], $path . ' 应调用成功：' . ($body['message'] ?? ''));
                $resp->assertOk();
                $this->assertNotNull($body['data'], $path . ' 应返回数据');
            }
        } finally {
            $this->keys->delete($issued['id']);
        }
    }
}
