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
use Throwable;

/**
 * LDAP 登录：先用服务账号 bind 搜索用户 DN，再用用户密码 bind 验证。
 * 依赖 PHP ldap 扩展；未安装时给出明确错误并提示如何开启。
 */
class LdapProvider implements SocialProviderInterface
{
    public function __construct(protected ConfigService $config)
    {
    }

    public function name(): string
    {
        return UserSocial::PROVIDER_LDAP;
    }

    public function enabled(): bool
    {
        return $this->config->bool('social_ldap_enabled', false)
            && $this->config->string('social_ldap_host') !== '';
    }

    public function redirectUrl(string $state, string $redirectUri): string
    {
        throw new BusinessException(ApiCode::VALIDATION_FAILED, 'LDAP 登录为表单直连验证，无授权跳转');
    }

    public function handleCallback(string $code, string $redirectUri): SocialUser
    {
        throw new BusinessException(ApiCode::VALIDATION_FAILED, 'LDAP 登录为表单直连验证，无授权回调');
    }

    public function verifyCredentials(string $username, string $password): SocialUser
    {
        if (! $this->enabled()) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, 'LDAP 登录未启用或配置不完整');
        }

        if (! extension_loaded('ldap')) {
            throw new BusinessException(
                ApiCode::VALIDATION_FAILED,
                '服务器未安装 PHP ldap 扩展，无法使用 LDAP 登录（安装方式见 README「LDAP 登录」章节）'
            );
        }

        if ($username === '' || $password === '') {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '请输入 LDAP 账号与密码');
        }

        $host = $this->config->string('social_ldap_host');
        $port = max(1, $this->config->int('social_ldap_port', 389));
        $useSsl = $this->config->bool('social_ldap_ssl', false);
        $baseDn = $this->config->string('social_ldap_base_dn');
        $bindDn = $this->config->string('social_ldap_bind_dn');
        $bindPassword = $this->config->string('social_ldap_bind_password');
        $filter = str_replace(
            ['%u', '%U'],
            [ldap_escape($username, '', LDAP_ESCAPE_FILTER), $username],
            $this->config->string('social_ldap_filter', '(uid=%U)')
        );

        $connection = $useSsl ? ldap_connect('ldaps://' . $host, $port) : ldap_connect('ldap://' . $host, $port);
        if ($connection === false) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '无法连接 LDAP 服务器');
        }

        ldap_set_option($connection, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($connection, LDAP_OPT_REFERRALS, 0);

        try {
            if (! @ldap_bind($connection, $bindDn ?: null, $bindPassword ?: '')) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, 'LDAP 服务账号绑定失败，请检查 bind_dn 配置');
            }

            $search = @ldap_search($connection, $baseDn, $filter, ['dn', 'cn', 'mail'], '', 5);
            if ($search === false) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, 'LDAP 用户搜索失败，请检查 base_dn 配置');
            }

            $entries = ldap_get_entries($connection, $search);
            if ((int) ($entries['count'] ?? 0) === 0) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, 'LDAP 中未找到该用户');
            }

            $dn = (string) ($entries[0]['dn'] ?? '');
            if ($dn === '') {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, 'LDAP 用户 DN 为空');
            }

            if (! @ldap_bind($connection, $dn, $password)) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, 'LDAP 账号或密码错误');
            }

            $cn = (string) ($entries[0]['cn'][0] ?? $username);
            $mail = (string) ($entries[0]['mail'][0] ?? '');

            return new SocialUser(
                provider: $this->name(),
                openid: $dn,
                nickname: $cn,
                email: $mail,
            );
        } catch (BusinessException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, 'LDAP 登录失败：' . $e->getMessage());
        } finally {
            @ldap_unbind($connection);
        }
    }
}
