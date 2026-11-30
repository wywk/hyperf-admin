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
use App\Model\LoginLog;
use App\Model\User;
use App\Model\UserSocial;
use App\Service\AuthService;
use App\Service\LoginLogService;
use Hyperf\Redis\Redis;
use Throwable;

/**
 * 第三方登录编排：state 防护、授权码换身份、绑定/自动注册、一次性 ticket 换 token。
 *
 * 浏览器回调拿到的是一次性 ticket（60 秒），前端再用 ticket 换正式 token 对，
 * 避免 token 出现在 URL/浏览器历史里。
 */
class SocialAuthService
{
    private const STATE_PREFIX = 'social:state:';

    private const TICKET_PREFIX = 'social:ticket:';

    private const STATE_TTL = 300;

    private const TICKET_TTL = 60;

    public function __construct(
        protected GitHubProvider $github,
        protected WeComProvider $wecom,
        protected LdapProvider $ldap,
        protected AuthService $auth,
        protected LoginLogService $audit,
        protected Redis $redis,
    ) {
    }

    /**
     * 渠道标识 -> 渠道实例。
     *
     * @return array<string, SocialProviderInterface>
     */
    public function providers(): array
    {
        return [
            $this->github->name() => $this->github,
            $this->wecom->name() => $this->wecom,
            $this->ldap->name() => $this->ldap,
        ];
    }

    /**
     * 已启用渠道的公开信息（登录页渲染第三方按钮用）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function publicProviders(): array
    {
        $list = [];
        foreach ($this->providers() as $name => $provider) {
            if (! $provider->enabled()) {
                continue;
            }
            // OAuth 渠道返回跳转按钮；LDAP 是表单直连，返回 enabled 标记即可
            $list[] = [
                'provider' => $name,
                'mode' => $name === UserSocial::PROVIDER_LDAP ? 'form' : 'oauth',
            ];
        }

        return $list;
    }

    /**
     * 生成授权跳转地址，同时下发一次性 state（5 分钟有效）。
     */
    public function redirect(string $provider, string $redirectUri): string
    {
        $instance = $this->provider($provider);
        $state = bin2hex(random_bytes(16));
        $this->redis->setex(self::STATE_PREFIX . $state, self::STATE_TTL, json_encode([
            'provider' => $provider,
            'redirect_uri' => $redirectUri,
        ]));

        return $instance->redirectUrl($state, $redirectUri);
    }

    /**
     * OAuth 回调：校验 state、换取身份、绑定/注册，最后签发一次性 ticket。
     *
     * @return array{ticket: string, user: array<string, mixed>}
     */
    public function handleCallback(string $provider, string $code, string $state, string $ip, string $userAgent): array
    {
        $instance = $this->provider($provider);

        $stateKey = self::STATE_PREFIX . $state;
        $raw = $this->redis->get($stateKey);
        if (! is_string($raw) || $raw === '') {
            $this->auditFail($provider, $ip, $userAgent, 'state 校验失败');

            throw new BusinessException(ApiCode::VALIDATION_FAILED, '授权状态已过期或无效，请重新发起登录');
        }
        $stateData = json_decode($raw, true);
        if (($stateData['provider'] ?? '') !== $provider) {
            $this->auditFail($provider, $ip, $userAgent, 'state 与渠道不匹配');

            throw new BusinessException(ApiCode::VALIDATION_FAILED, '授权状态与渠道不匹配');
        }
        // state 一次性：立刻删除，防止重放
        $this->redis->del($stateKey);

        try {
            $socialUser = $instance->handleCallback($code, (string) ($stateData['redirect_uri'] ?? ''));
        } catch (BusinessException $e) {
            $this->auditFail($provider, $ip, $userAgent, $e->getMessage());

            throw $e;
        }

        return $this->loginViaSocial($socialUser, $ip, $userAgent);
    }

    /**
     * LDAP 表单直连登录。
     *
     * @return array<string, mixed> token 对 + 用户信息
     */
    public function ldapLogin(string $username, string $password, string $ip, string $userAgent): array
    {
        try {
            $socialUser = $this->ldap->verifyCredentials($username, $password);
        } catch (BusinessException $e) {
            $this->auditFail(UserSocial::PROVIDER_LDAP, $ip, $userAgent, $e->getMessage());

            throw $e;
        }

        return $this->loginViaSocial($socialUser, $ip, $userAgent, false);
    }

    /**
     * 用一次性 ticket 换正式 token 对。
     *
     * @return array<string, mixed>
     */
    public function consumeTicket(string $ticket, string $ip, string $userAgent): array
    {
        $key = self::TICKET_PREFIX . $ticket;
        $raw = $this->redis->get($key);
        if (! is_string($raw) || $raw === '') {
            throw new BusinessException(ApiCode::UNAUTHORIZED, '登录凭证已过期，请重新登录');
        }
        $this->redis->del($key);

        $data = json_decode($raw, true);
        if (! is_array($data) || empty($data['access_token'])) {
            throw new BusinessException(ApiCode::UNAUTHORIZED, '登录凭证无效，请重新登录');
        }

        return $data;
    }

    /**
     * 取渠道实例，未知渠道直接拒绝。
     */
    private function provider(string $name): SocialProviderInterface
    {
        $provider = $this->providers()[$name] ?? null;
        if ($provider === null) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '不支持的第三方登录渠道：' . $name);
        }

        return $provider;
    }

    /**
     * 绑定或自动注册后完成登录：结果包成一次性 ticket。
     *
     * @return array{ticket: string, user: array<string, mixed>}
     */
    private function loginViaSocial(SocialUser $socialUser, string $ip, string $userAgent, bool $viaTicket = true): array
    {
        $user = $this->bindOrRegister($socialUser);

        if (! $user->isEnabled()) {
            $this->auditFail($socialUser->provider, $ip, $userAgent, '账号已禁用');

            throw new BusinessException(ApiCode::FORBIDDEN, '账号已被禁用');
        }

        $result = $this->auth->finishLogin($user, $ip, $userAgent);

        $this->audit->record(
            LoginLog::EVENT_SOCIAL_LOGIN,
            (string) $user->username,
            $ip,
            (int) $user->id,
            '第三方登录成功：' . $socialUser->provider,
            $userAgent
        );

        if (! $viaTicket) {
            // LDAP 表单登录：前端直接拿到 token 对，无需中转 ticket
            return $result;
        }

        $ticket = bin2hex(random_bytes(24));
        $this->redis->setex(self::TICKET_PREFIX . $ticket, self::TICKET_TTL, json_encode($result));

        return ['ticket' => $ticket, 'user' => $result['user']];
    }

    /**
     * 绑定关系优先；同邮箱自动绑定；否则自动注册新账号（普通角色）。
     */
    private function bindOrRegister(SocialUser $socialUser): User
    {
        /** @var null|UserSocial $binding */
        $binding = UserSocial::query()
            ->where('provider', $socialUser->provider)
            ->where('openid', $socialUser->openid)
            ->first();

        if ($binding !== null) {
            /** @var null|User $user */
            $user = User::query()->find($binding->user_id);
            if ($user === null) {
                // 绑定指向的用户已被删除：清掉脏绑定，走重新注册
                $binding->delete();
            } else {
                // 同步昵称/头像变化
                if ($socialUser->nickname !== '' && (string) $user->nickname !== $socialUser->nickname) {
                    $user->nickname = mb_substr($socialUser->nickname, 0, 64);
                    $user->save();
                }

                return $user;
            }
        }

        // 同邮箱（非空且唯一命中）自动绑定已有账号
        if ($socialUser->email !== '') {
            /** @var null|User $matched */
            $matched = User::query()->where('email', $socialUser->email)->first();
            if ($matched !== null) {
                $this->createBinding($matched->id, $socialUser);

                return $matched;
            }
        }

        // 自动注册：普通角色，随机密码（第三方登录不使用本地密码）
        $user = User::query()->create([
            'username' => $this->uniqueUsername($socialUser),
            'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT),
            'nickname' => $socialUser->nickname !== ''
                ? mb_substr($socialUser->nickname, 0, 64)
                : $socialUser->provider . '_' . mb_substr($socialUser->openid, 0, 32),
            'email' => $socialUser->email,
            'status' => 1,
            'role' => 'user',
        ]);
        $this->createBinding((int) $user->id, $socialUser);

        return $user;
    }

    private function createBinding(int $userId, SocialUser $socialUser): void
    {
        UserSocial::query()->create([
            'user_id' => $userId,
            'provider' => $socialUser->provider,
            'openid' => mb_substr($socialUser->openid, 0, 128),
            'nickname' => mb_substr($socialUser->nickname, 0, 64),
            'email' => mb_substr($socialUser->email, 0, 128),
            'avatar' => mb_substr($socialUser->avatar, 0, 255),
        ]);
    }

    /**
     * 生成唯一用户名：provider_openid 截断到 64 内，撞名追加随机后缀。
     */
    private function uniqueUsername(SocialUser $socialUser): string
    {
        $base = mb_substr($socialUser->provider . '_' . preg_replace('/[^A-Za-z0-9_.-]/', '', $socialUser->openid), 0, 56);
        if ($base === '' || $base === $socialUser->provider . '_') {
            $base = $socialUser->provider . '_user';
        }

        $username = $base;
        $attempt = 0;
        while (User::query()->where('username', $username)->exists()) {
            $username = $base . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
            if (++$attempt > 5) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, '第三方账号用户名生成失败，请稍后重试');
            }
        }

        return $username;
    }

    private function auditFail(string $provider, string $ip, string $userAgent, string $reason): void
    {
        try {
            $this->audit->record(LoginLog::EVENT_SOCIAL_FAILED, $provider, $ip, null, $reason, $userAgent);
        } catch (Throwable) {
            // 审计失败不阻断主流程
        }
    }
}
