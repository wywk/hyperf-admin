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

use App\Exception\BusinessException;

/**
 * 第三方登录渠道抽象：OAuth 类渠道实现授权跳转 + 回调换取身份，
 * LDAP 类表单渠道只需实现 verifyCredentials。
 */
interface SocialProviderInterface
{
    /**
     * 渠道标识，与 user_socials.provider 对应。
     */
    public function name(): string;

    /**
     * 该渠道是否已在配置中心启用且配置完整。
     */
    public function enabled(): bool;

    /**
     * 构造授权跳转地址。表单直连类渠道（LDAP）抛出异常即可。
     *
     * @throws BusinessException 未启用时
     */
    public function redirectUrl(string $state, string $redirectUri): string;

    /**
     * 用授权码换取标准化身份。
     *
     * @throws BusinessException 换取失败时
     */
    public function handleCallback(string $code, string $redirectUri): SocialUser;

    /**
     * 表单直连验证（LDAP 用户名密码登录），OAuth 类渠道抛出异常即可。
     *
     * @throws BusinessException 凭据无效时
     */
    public function verifyCredentials(string $username, string $password): SocialUser;
}
