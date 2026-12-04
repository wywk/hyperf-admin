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
        ['security', 'webauthn_enabled', '0', Config::TYPE_BOOLEAN, '启用通行密钥登录', '开启后登录页出现「通行密钥登录」入口，用户可在个人中心绑定设备；生产环境须配置可信 origin', 120],
        ['security', 'webauthn_rp_id', '', Config::TYPE_STRING, 'WebAuthn RP ID', '依赖方标识，一般是域名（不含协议和端口）；留空则自动取请求 Host', 130],
        ['security', 'webauthn_rp_name', 'Hyperf Admin', Config::TYPE_STRING, 'WebAuthn 站点名称', '通行密钥注册时显示给用户的服务名', 140],
        ['security', 'webauthn_origins', '', Config::TYPE_STRING, '可信 Origin 列表', '逗号分隔，如 https://admin.example.com,http://localhost:5173；留空则自动取请求来源', 150],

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

        // AI 助手：OpenAI 兼容接口，默认关闭；密钥仅存配置中心，不落到前端
        ['ai', 'ai_enabled', '0', Config::TYPE_BOOLEAN, '启用 AI 助手', '开启后顶栏出现 AI 助手入口；需填 API Key 与 Base URL', 10],
        ['ai', 'ai_base_url', 'https://api.openai.com/v1', Config::TYPE_STRING, 'API Base URL', 'OpenAI 兼容接口地址，如 https://api.openai.com/v1 或中转地址', 20],
        ['ai', 'ai_api_key', '', Config::TYPE_STRING, 'API Key', '大模型服务的 API Key（仅服务端使用，不会下发前端）', 30],
        ['ai', 'ai_model', 'gpt-4o-mini', Config::TYPE_STRING, '模型名称', '如 gpt-4o-mini / deepseek-chat / qwen-plus', 40],
        ['ai', 'ai_temperature', '0.3', Config::TYPE_NUMBER, '温度', '0-1，越低回答越稳定', 50],
        ['ai', 'ai_max_tokens', '1024', Config::TYPE_NUMBER, '最大返回 token', '单次回复的 token 上限', 60],
        ['ai', 'ai_system_prompt', '你是 Hyperf Admin 后台管理系统的智能助手，熟悉 RBAC 权限、用户管理、审批流、系统运维等模块。回答简洁、准确，用中文。', Config::TYPE_STRING, '系统提示词', '定义 AI 助手的角色与回答风格', 70],
        ['ai', 'ai_tools_enabled', '1', Config::TYPE_BOOLEAN, '启用内置工具', '允许助手查询系统统计、配置摘要与文档（只读），不会执行写操作', 80],
        ['ai', 'ai_rag_enabled', '0', Config::TYPE_BOOLEAN, '启用文档向量检索', '开启后文档检索改用 embedding 语义匹配（需模型支持 /embeddings）；关闭时用关键词匹配', 90],
        ['ai', 'ai_embedding_model', 'text-embedding-3-small', Config::TYPE_STRING, '向量模型', '用于文档与问题向量化的模型（OpenAI 兼容 /embeddings 接口）', 100],
        ['ai', 'ai_embedding_dimensions', '0', Config::TYPE_NUMBER, '向量输出维度', '部分模型支持降维（text-embedding-3、bge-m3）；0 表示使用模型默认维度', 105],
        ['ai', 'ai_embedding_base_url', '', Config::TYPE_STRING, '向量 API Base URL', '向量化专用渠道地址；留空则复用 AI 助手主渠道（许多中转渠道不支持 /embeddings）', 106],
        ['ai', 'ai_embedding_api_key', '', Config::TYPE_STRING, '向量 API Key', '向量化专用渠道密钥（仅服务端使用）；留空则复用主渠道密钥', 107],
        ['ai', 'ai_rag_top_k', '4', Config::TYPE_NUMBER, '检索片段数', '语义检索返回的最相关片段数量（1-10）', 110],
        // relay v1.7 检索缓存：归一化查询后缓存检索结果，近似重复提问不再重复调用向量/知识库
        ['ai', 'ai_rag_cache_enabled', '1', Config::TYPE_BOOLEAN, '启用检索缓存', '开启后相同/近似提问复用检索结果；重建索引时自动清理缓存', 111],
        ['ai', 'ai_rag_cache_ttl', '300', Config::TYPE_NUMBER, '检索缓存 TTL', '检索结果缓存秒数，默认 300；0 表示不过期', 112],
        ['ai', 'ai_rag_cache_store', 'hyperf', Config::TYPE_STRING, '检索缓存后端', 'hyperf（跟随缓存配置，多 worker 共享）/ array（进程内）/ redis / JSON 配置数组', 113],
        ['ai', 'ai_rag_cache_synonyms', '{}', Config::TYPE_STRING, '检索缓存同义词', 'JSON 对象，如 {"怎么装":"如何安装"}；只影响缓存键，不改变实际检索词', 114],
        // relay v1.9 语义缓存：query 向量化后存 Milvus，相近问法直接复用检索结果（需 Milvus 可用）
        ['ai', 'ai_rag_semantic_cache_enabled', '0', Config::TYPE_BOOLEAN, '启用语义缓存', '开启后相近问法复用检索结果（走 Milvus 向量匹配）；依赖本地 Milvus 服务', 115],
        ['ai', 'ai_rag_semantic_cache_threshold', '0.92', Config::TYPE_NUMBER, '语义缓存相似度阈值', '0-1，越大越严格；中文问法相近度通常在 0.85-0.95，出现误命中时上调', 116],
        ['ai', 'ai_rag_semantic_cache_ttl', '300', Config::TYPE_NUMBER, '语义缓存 TTL', '语义缓存条目过期秒数，默认 300；0 表示不过期', 117],
        ['ai', 'ai_rag_milvus_base_uri', 'http://milvus:19530', Config::TYPE_STRING, 'Milvus 地址', 'Milvus REST API v2 地址；Docker 部署默认 http://milvus:19530', 118],
        ['ai', 'ai_rag_milvus_token', '', Config::TYPE_STRING, 'Milvus Token', 'Milvus 开启鉴权时的 Authorization 头值（不带 Bearer）；默认未鉴权留空', 119],
        ['ai', 'ai_rag_milvus_collection', 'relay_rag_semantic_cache', Config::TYPE_STRING, 'Milvus Collection', '语义缓存使用的集合名；不同集合可隔离多套环境', 120],
        ['ai', 'ai_rag_milvus_index_collection', 'hyperf_rag_chunks', Config::TYPE_STRING, '文档索引集合', '文档切片向量在 Milvus 中的集合名（主检索存储）', 122],
        ['ai', 'ai_rag_milvus_dimension', '0', Config::TYPE_NUMBER, 'Milvus 向量维度', '0 表示按向量模型自动推断（text-embedding-3-small=1536、bge-m3=1024 等）；换模型后需重建集合', 121],
        // relay v1.15 重排序：over-fetch 后用 /rerank 端点精排，提升喂给模型的切片精度；失败自动降级原排序
        ['ai', 'ai_rag_rerank_enabled', '0', Config::TYPE_BOOLEAN, '启用检索重排序', '开启后检索候选会先过度召回再经 rerank 模型精排；依赖 Cohere 兼容 /rerank 端点（如硅基流动），失败自动降级', 123],
        ['ai', 'ai_rag_rerank_base_url', '', Config::TYPE_STRING, '重排序渠道地址', 'Cohere 兼容 /rerank 端点的 Base URL；留空回落向量渠道再回落主渠道', 124],
        ['ai', 'ai_rag_rerank_api_key', '', Config::TYPE_STRING, '重排序渠道密钥', '重排序端点的 API Key；留空回落向量渠道再回落主渠道', 125],
        ['ai', 'ai_rag_rerank_model', 'BAAI/bge-reranker-v2-m3', Config::TYPE_STRING, '重排序模型', '如硅基流动 BAAI/bge-reranker-v2-m3、Cohere rerank-v3.5', 126],
        ['ai', 'ai_rag_rerank_over_fetch', '4', Config::TYPE_NUMBER, '重排序过度召回倍数', '先召回 top_k × N 个候选再精排取 top_k；0/1 表示不过度召回，建议 4', 127],
        ['ai', 'ai_codegen_enabled', '0', Config::TYPE_BOOLEAN, '启用 AI 生成代码', '开启后助手可把自然语言需求转成 CRUD 模块；生成仍需用户预览确认且需 gen.create 权限', 120],
        // relay 网关：开启后纯文本对话走 relay（重试 + 降级 + 结构化日志 + token 统计）；工具调用/代码生成/RAG 不受影响
        ['ai', 'ai_gateway_enabled', '0', Config::TYPE_BOOLEAN, '启用 relay 对话网关', '开启后纯文本对话经 relay 客户端发送，自动重试、支持备用模型降级并记录 token 用量', 125],
        // 备用模型（relay 降级链）：三项都填齐后，主模型重试耗尽会自动切换到备用模型
        ['ai', 'ai_fallback_base_url', '', Config::TYPE_STRING, '备用 API Base URL', 'relay 网关降级用；留空则不启用降级', 130],
        ['ai', 'ai_fallback_api_key', '', Config::TYPE_STRING, '备用 API Key', 'relay 网关降级用（仅服务端，不下发前端）', 140],
        ['ai', 'ai_fallback_model', '', Config::TYPE_STRING, '备用模型名称', 'relay 网关降级用，如 deepseek-chat；可与主模型不同', 150],
        // relay 熔断器：连续失败达到阈值后临时摘除故障 provider，冷却后半开探测恢复；0 表示关闭
        ['ai', 'ai_circuit_threshold', '0', Config::TYPE_NUMBER, '熔断失败阈值', 'relay 网关：某 provider 连续失败达到该次数后临时摘除；0 表示不启用熔断', 160],
        ['ai', 'ai_circuit_reset_ms', '30000', Config::TYPE_NUMBER, '熔断冷却毫秒', 'relay 网关：熔断后多久允许一次半开探测，默认 30000 毫秒', 170],
        // Anthropic（Claude）第三备用通道：三项填齐后追加到降级链末尾，走 Messages 协议跨协议降级
        ['ai', 'ai_anthropic_base_url', '', Config::TYPE_STRING, 'Anthropic Base URL', 'Claude Messages 协议地址，如 https://api.anthropic.com/v1；留空则不启用该通道', 180],
        ['ai', 'ai_anthropic_api_key', '', Config::TYPE_STRING, 'Anthropic API Key', 'Claude 通道密钥（仅服务端，不下发前端）', 190],
        ['ai', 'ai_anthropic_model', '', Config::TYPE_STRING, 'Anthropic 模型名称', 'Claude 通道模型，如 claude-3-5-sonnet-20241022；与 OpenAI 模型 id 不同，会自动覆写', 200],
        // relay v1.3~v1.5：重试策略 / 上下文裁剪 / 出站脱敏
        ['ai', 'ai_retry_strategy', 'linear', Config::TYPE_STRING, '重试退避策略', 'relay 网关：linear 固定延迟（默认）/ exponential 指数退避+抖动；429 Retry-After 始终优先生效', 210],
        ['ai', 'ai_retry_base_ms', '300', Config::TYPE_NUMBER, '退避基础毫秒', '指数退避的初始延迟，默认 300ms（按 multiplier 逐次放大，上限见 max_ms）', 220],
        ['ai', 'ai_retry_multiplier', '2.0', Config::TYPE_STRING, '退避倍数', '指数退避每次放大的倍数，默认 2.0', 230],
        ['ai', 'ai_retry_max_ms', '30000', Config::TYPE_NUMBER, '退避上限毫秒', '指数退避的单次最大等待，默认 30000ms', 240],
        ['ai', 'ai_retry_jitter', '0.2', Config::TYPE_STRING, '退避抖动比例', '指数退避的随机抖动比例 0-1，默认 0.2，避免多实例同时重试', 250],
        ['ai', 'ai_context_max_tokens', '0', Config::TYPE_NUMBER, '上下文最大 token', 'relay 网关：>0 时按 token 预算裁剪历史（保留系统提示与工具调用对），0 表示不裁剪', 260],
        ['ai', 'ai_redaction_enabled', '0', Config::TYPE_BOOLEAN, '出站脱敏', '开启后出站前擦除手机号/邮箱/身份证（relay RedactionMiddleware），避免敏感数据进入第三方模型', 270],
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
