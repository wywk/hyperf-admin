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
use App\Model\Config;
use Hyperf\Database\Seeders\Seeder;

/**
 * 系统配置的初始键。幂等：已存在的键不会覆盖你在后台改过的值。
 *
 * php bin/hyperf.php db:seed
 */
class ConfigSeeder extends Seeder
{
    /**
     * @var array<int, array{group: string, key: string, value: string, type: string, name: string, description: string, sort: int}>
     */
    private const DEFAULTS = [
        ['basic', 'site_name', 'Hyperf Admin', Config::TYPE_STRING, '站点名称', '显示在登录页与浏览器标题', 10],
        ['basic', 'site_description', '开箱即用的 Hyperf 后台管理系统', Config::TYPE_STRING, '站点描述', '登录页副标题', 20],
        ['basic', 'page_size', '20', Config::TYPE_NUMBER, '默认分页大小', '列表页默认每页条数（1-100）', 30],
        ['basic', 'frontend_url', 'http://localhost:5173', Config::TYPE_STRING, '前端站点地址', '第三方登录回调后 302 回该地址的 /login', 40],

        ['security', 'login_max_attempts', '5', Config::TYPE_NUMBER, '登录失败次数上限', '同一 IP + 用户名连续失败多少次后锁定，默认 5', 10],
        ['security', 'login_decay_seconds', '900', Config::TYPE_NUMBER, '登录锁定时长（秒）', '达到失败上限后锁定的秒数，默认 900（15 分钟）', 20],
        ['security', 'crontab_fail_alert_threshold', '3', Config::TYPE_NUMBER, '任务失败告警阈值', '定时任务连续失败多少次触发一次告警', 30],
        ['security', 'alert_webhook_url', '', Config::TYPE_STRING, '告警 Webhook', '任务告警 POST 的地址，留空则只写日志', 40],
        ['security', 'login_captcha_enabled', '0', Config::TYPE_BOOLEAN, '强制登录验证码', '开启后每次登录都要输入图形验证码（关闭时失败达到阈值仍会要求）', 50],
        ['security', 'login_captcha_threshold', '3', Config::TYPE_NUMBER, '验证码触发阈值', '同一 IP + 用户名连续失败多少次后要求验证码，默认 3', 60],
        ['security', 'password_min_length', '8', Config::TYPE_NUMBER, '密码最小长度', '新建账号、重置密码、自助改密都会校验，最小 6', 70],
        ['security', 'password_require_complexity', '1', Config::TYPE_BOOLEAN, '密码复杂度校验', '要求密码同时包含字母和数字，且不能包含用户名', 80],
        ['security', 'password_expire_days', '0', Config::TYPE_NUMBER, '密码有效期（天）', '0 表示不过期；到期后登录不拦截，但个人中心会提示修改', 90],
        ['security', 'risk_enabled', '0', Config::TYPE_BOOLEAN, '登录风控', '登录成功时评估风险（新 IP / 陌生网段 / 异常时段），中高风险推安全提醒；默认关闭，可在配置中心开启', 100],
        ['security', 'risk_odd_hours', '23-6', Config::TYPE_STRING, '异常时段', '格式「起-止」小时（含首含尾，可跨零点），该时段登录会提升风险等级；留空关闭时段规则', 110],

        ['audit', 'login_log_enabled', '1', Config::TYPE_BOOLEAN, '记录登录日志', '关闭后不再写 login_logs（不建议）', 10],
        ['audit', 'operation_log_enabled', '1', Config::TYPE_BOOLEAN, '记录操作日志', '关闭后不再写 operation_logs（不建议）', 20],
        ['audit', 'login_log_retention_days', '90', Config::TYPE_NUMBER, '登录日志保留天数', '超过天数的记录可被清理任务删除', 30],
        ['audit', 'operation_log_retention_days', '180', Config::TYPE_NUMBER, '操作日志保留天数', '超过天数的记录可被清理任务删除', 40],

        ['notify', 'mail_enabled', '0', Config::TYPE_BOOLEAN, '启用邮件通知', '开启后通知会同时发邮件，需先填好 SMTP 参数', 10],
        ['notify', 'mail_host', '', Config::TYPE_STRING, 'SMTP 服务器', '如 smtp.example.com', 20],
        ['notify', 'mail_port', '465', Config::TYPE_NUMBER, 'SMTP 端口', 'SSL 通常 465，STARTTLS 通常 587', 30],
        ['notify', 'mail_secure', 'ssl', Config::TYPE_STRING, '加密方式', 'ssl / tls / 空（明文，不推荐）', 40],
        ['notify', 'mail_username', '', Config::TYPE_STRING, 'SMTP 账号', '发件邮箱账号', 50],
        ['notify', 'mail_password', '', Config::TYPE_STRING, 'SMTP 密码', '邮箱授权码或密码', 60],
        ['notify', 'mail_from', '', Config::TYPE_STRING, '发件邮箱', '显示为发件人的邮箱地址', 70],
        ['notify', 'mail_from_name', 'Hyperf Admin', Config::TYPE_STRING, '发件人名称', '', 80],
        ['notify', 'wecom_enabled', '0', Config::TYPE_BOOLEAN, '启用企业微信机器人', '开启后通知会推送到企业微信群机器人', 90],
        ['notify', 'wecom_webhook', '', Config::TYPE_STRING, '企业微信 Webhook', '群机器人 Webhook 完整地址', 100],
        ['notify', 'external_types', '["crontab","security"]', Config::TYPE_JSON, '外部渠道通知类型', '哪些类型的通知会转发到邮件/企微，可选 system/crontab/account/security', 110],

        // 第三方登录：Oauth 应用凭据与 LDAP 目录参数，默认全部关闭
        ['social', 'social_github_enabled', '0', Config::TYPE_BOOLEAN, '启用 GitHub 登录', '开启前需填 Client ID 与 Client Secret，回调地址为 /api/auth/social/github/callback', 10],
        ['social', 'social_github_client_id', '', Config::TYPE_STRING, 'GitHub Client ID', 'GitHub OAuth App 的 Client ID', 20],
        ['social', 'social_github_client_secret', '', Config::TYPE_STRING, 'GitHub Client Secret', 'GitHub OAuth App 的 Client Secret', 30],
        ['social', 'social_wecom_enabled', '0', Config::TYPE_BOOLEAN, '启用企业微信扫码登录', '开启前需填 CorpID / AgentID / Secret，回调地址为 /api/auth/social/wecom/callback', 40],
        ['social', 'social_wecom_corp_id', '', Config::TYPE_STRING, '企业微信 CorpID', '企业微信管理后台的企业 ID', 50],
        ['social', 'social_wecom_agent_id', '', Config::TYPE_STRING, '企业微信 AgentID', '自建应用的 AgentID', 60],
        ['social', 'social_wecom_secret', '', Config::TYPE_STRING, '企业微信 Secret', '自建应用的 Secret', 70],
        ['social', 'social_ldap_enabled', '0', Config::TYPE_BOOLEAN, '启用 LDAP 登录', '需 PHP 安装 ldap 扩展，登录页会出现 LDAP 登录入口', 80],
        ['social', 'social_ldap_host', '', Config::TYPE_STRING, 'LDAP 服务器地址', '如 ldap.example.com，不含协议前缀', 90],
        ['social', 'social_ldap_port', '389', Config::TYPE_NUMBER, 'LDAP 端口', 'LDAPS 通常为 636', 100],
        ['social', 'social_ldap_ssl', '0', Config::TYPE_BOOLEAN, '使用 LDAPS', '开启后使用 ldaps:// 连接', 110],
        ['social', 'social_ldap_base_dn', '', Config::TYPE_STRING, 'LDAP Base DN', '如 ou=people,dc=example,dc=com', 120],
        ['social', 'social_ldap_bind_dn', '', Config::TYPE_STRING, 'LDAP 服务账号 DN', '用于搜索用户的只读账号，留空则匿名绑定', 130],
        ['social', 'social_ldap_bind_password', '', Config::TYPE_STRING, 'LDAP 服务账号密码', '服务账号密码', 140],
        ['social', 'social_ldap_filter', '(uid=%U)', Config::TYPE_STRING, 'LDAP 用户过滤器', '%U 会替换为输入账号，%u 为转义后的账号', 150],
    ];

    public function run(): void
    {
        foreach (self::DEFAULTS as [$group, $key, $value, $type, $name, $description, $sort]) {
            /** @var null|Config $config */
            $config = Config::query()->where('key', $key)->first();
            if ($config === null) {
                Config::query()->create([
                    'group' => $group,
                    'key' => $key,
                    'value' => $value,
                    'type' => $type,
                    'name' => $name,
                    'description' => $description,
                    'sort' => $sort,
                    'is_system' => 1,
                ]);
                continue;
            }

            // 已存在：只补齐结构信息，不动 value
            $config->group = $config->group ?: $group;
            $config->type = $config->type ?: $type;
            $config->name = $config->name ?: $name;
            $config->description = $config->description ?: $description;
            $config->is_system = 1;
            $config->save();
        }
    }
}
