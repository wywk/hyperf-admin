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
use Hyperf\Redis\Redis;
use Throwable;

/**
 * 企业微信扫码登录：qrConnect 授权 -> code 换 userid -> 拉取成员详情。
 * access_token 复用企业微信全局凭证，缓存到 Redis（官方有效期 7200 秒）。
 */
class WeComProvider implements SocialProviderInterface
{
    private const TOKEN_CACHE_KEY = 'social:wecom:access_token';

    protected Client $http;

    public function __construct(
        protected ConfigService $config,
        protected Redis $redis,
        ClientFactory $clientFactory,
    ) {
        $this->http = $clientFactory->create(['timeout' => 10]);
    }

    public function name(): string
    {
        return UserSocial::PROVIDER_WECOM;
    }

    public function enabled(): bool
    {
        return $this->config->bool('social_wecom_enabled', false)
            && $this->config->string('social_wecom_corp_id') !== ''
            && $this->config->string('social_wecom_agent_id') !== ''
            && $this->config->string('social_wecom_secret') !== '';
    }

    public function redirectUrl(string $state, string $redirectUri): string
    {
        $this->assertEnabled();

        return 'https://open.work.weixin.qq.com/wwopen/sso/qrConnect?' . http_build_query([
            'appid' => $this->config->string('social_wecom_corp_id'),
            'agentid' => $this->config->string('social_wecom_agent_id'),
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ]);
    }

    public function handleCallback(string $code, string $redirectUri): SocialUser
    {
        $this->assertEnabled();

        try {
            $info = $this->request('cgi-bin/auth/getuserinfo', [
                'access_token' => $this->accessToken(),
                'code' => $code,
            ]);
            $userid = (string) ($info['userid'] ?? '');
            if ($userid === '') {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, '企业微信授权失败：未取得成员身份');
            }

            // 成员详情（姓名/邮箱/头像）拿不到不阻断登录
            $nickname = '';
            $email = '';
            $avatar = '';
            try {
                $detail = $this->request('cgi-bin/user/get', [
                    'access_token' => $this->accessToken(),
                    'userid' => $userid,
                ]);
                $nickname = (string) ($detail['name'] ?? '');
                $email = (string) ($detail['biz_mail'] ?? $detail['email'] ?? '');
                $avatar = (string) ($detail['thumb_avatar'] ?? $detail['avatar'] ?? '');
            } catch (Throwable) {
            }

            return new SocialUser(
                provider: $this->name(),
                openid: $userid,
                nickname: $nickname,
                email: $email,
                avatar: $avatar,
            );
        } catch (BusinessException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '企业微信登录失败：' . $e->getMessage());
        }
    }

    public function verifyCredentials(string $username, string $password): SocialUser
    {
        throw new BusinessException(ApiCode::VALIDATION_FAILED, '企业微信登录不支持账号密码验证');
    }

    /**
     * 调用企业微信 API 并检查返回码。
     *
     * @return array<string, mixed>
     */
    private function request(string $path, array $query): array
    {
        $resp = $this->http->get('https://qyapi.weixin.qq.com/' . $path, ['query' => $query]);
        $data = json_decode((string) $resp->getBody(), true);
        if ((int) ($data['errcode'] ?? 0) !== 0) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '企业微信接口错误：' . (string) ($data['errmsg'] ?? 'unknown'));
        }

        return $data;
    }

    /**
     * 全局 access_token，缓存至过期前 5 分钟。
     */
    private function accessToken(): string
    {
        $cached = $this->redis->get(self::TOKEN_CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $resp = $this->http->get('https://qyapi.weixin.qq.com/cgi-bin/gettoken', [
            'query' => [
                'corpid' => $this->config->string('social_wecom_corp_id'),
                'corpsecret' => $this->config->string('social_wecom_secret'),
            ],
        ]);
        $data = json_decode((string) $resp->getBody(), true);
        $token = (string) ($data['access_token'] ?? '');
        if ($token === '') {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '企业微信凭证获取失败：' . (string) ($data['errmsg'] ?? 'unknown'));
        }

        $expiresIn = max(300, (int) ($data['expires_in'] ?? 7200) - 300);
        $this->redis->setex(self::TOKEN_CACHE_KEY, $expiresIn, $token);

        return $token;
    }

    private function assertEnabled(): void
    {
        if (! $this->enabled()) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '企业微信登录未启用或配置不完整');
        }
    }
}
