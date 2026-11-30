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

namespace App\Service\Social;

use App\Common\ApiCode;
use App\Exception\BusinessException;
use App\Model\UserSocial;
use App\Service\ConfigService;
use GuzzleHttp\Client;
use Hyperf\Guzzle\ClientFactory;
use Throwable;

/**
 * GitHub OAuth2 登录：authorize -> access_token -> /user。
 */
class GitHubProvider implements SocialProviderInterface
{
    protected Client $http;

    public function __construct(
        protected ConfigService $config,
        ClientFactory $clientFactory,
    ) {
        $this->http = $clientFactory->create([
            'timeout' => 10,
            'headers' => [
                'Accept' => 'application/json',
                'User-Agent' => 'hyperf-admin',
            ],
        ]);
    }

    public function name(): string
    {
        return UserSocial::PROVIDER_GITHUB;
    }

    public function enabled(): bool
    {
        return $this->config->bool('social_github_enabled', false)
            && $this->config->string('social_github_client_id') !== ''
            && $this->config->string('social_github_client_secret') !== '';
    }

    public function redirectUrl(string $state, string $redirectUri): string
    {
        $this->assertEnabled();

        return 'https://github.com/login/oauth/authorize?' . http_build_query([
            'client_id' => $this->config->string('social_github_client_id'),
            'redirect_uri' => $redirectUri,
            'scope' => 'read:user user:email',
            'state' => $state,
        ]);
    }

    public function handleCallback(string $code, string $redirectUri): SocialUser
    {
        $this->assertEnabled();

        try {
            $tokenResp = $this->http->post('https://github.com/login/oauth/access_token', [
                'json' => [
                    'client_id' => $this->config->string('social_github_client_id'),
                    'client_secret' => $this->config->string('social_github_client_secret'),
                    'code' => $code,
                    'redirect_uri' => $redirectUri,
                ],
            ]);
            $token = json_decode((string) $tokenResp->getBody(), true);
            $accessToken = (string) ($token['access_token'] ?? '');
            if ($accessToken === '') {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, 'GitHub 授权失败：未取得访问令牌');
            }

            $userResp = $this->http->get('https://api.github.com/user', [
                'headers' => ['Authorization' => 'Bearer ' . $accessToken],
            ]);
            $user = json_decode((string) $userResp->getBody(), true);

            $openid = (string) ($user['id'] ?? '');
            if ($openid === '') {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, 'GitHub 用户信息获取失败');
            }

            $email = (string) ($user['email'] ?? '');
            if ($email === '') {
                // 主邮箱设置为私有时，/user 不返回 email，尝试从邮箱列表接口取公开主邮箱
                try {
                    $emailsResp = $this->http->get('https://api.github.com/user/emails', [
                        'headers' => ['Authorization' => 'Bearer ' . $accessToken],
                    ]);
                    foreach (json_decode((string) $emailsResp->getBody(), true) ?: [] as $item) {
                        if (! empty($item['primary']) && ! empty($item['verified'])) {
                            $email = (string) $item['email'];
                            break;
                        }
                    }
                } catch (Throwable) {
                    // 邮箱拿不到不影响登录，只是无法按邮箱自动绑定已有账号
                }
            }

            return new SocialUser(
                provider: $this->name(),
                openid: $openid,
                nickname: (string) ($user['name'] ?: $user['login'] ?? ''),
                email: $email,
                avatar: (string) ($user['avatar_url'] ?? ''),
            );
        } catch (BusinessException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, 'GitHub 登录失败：' . $e->getMessage());
        }
    }

    public function verifyCredentials(string $username, string $password): SocialUser
    {
        throw new BusinessException(ApiCode::VALIDATION_FAILED, 'GitHub 登录不支持账号密码验证');
    }

    private function assertEnabled(): void
    {
        if (! $this->enabled()) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, 'GitHub 登录未启用或配置不完整');
        }
    }
}
