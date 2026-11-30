# 开放平台 API

后台通过 API Key + HMAC-SHA256 签名向外提供接口，鉴权独立于后台登录态，适用于外部系统对接。

## 管理 API Key

进入后台「工具开发 → 开放平台」，用有 `openapi.manage` 权限的账号操作：

1. 点击「签发 Key」，填写名称、勾选授权范围（scope），可选过期时间。
2. 签发成功后页面展示 `key_id` 与 `secret`——**secret 仅展示一次**，关闭弹窗后无法再次查看，请立即复制保存。
3. secret 遗失可在列表点「轮换」，旧 secret 立即失效；也可停用/删除 Key。
4. 每个 Key 的「调用日志」可查看每次调用的时间、方法、路径、IP、状态码、耗时与错误原因。

密钥在数据库中以 AES-256-GCM 密文存储（加密密钥由 `JWT_SECRET` 派生），数据库泄露不会直接暴露 secret。

## 签名算法

请求需带三个 Header：

| Header | 说明 |
|---|---|
| `X-API-Key` | 签发时得到的 `key_id`（`ak_` 开头） |
| `X-API-Timestamp` | 当前 Unix 秒时间戳，与服务端相差超过 ±300 秒会被拒绝 |
| `X-API-Signature` | 请求签名，64 位小写十六进制 |

签名串由四行组成，用换行符 `\n` 连接：

```text
HTTP方法
完整请求路径
时间戳
请求体的 SHA256 十六进制
```

签名 = `HMAC_SHA256(secret, 签名串)`。

> 注意：`请求体` 指原始 body 字符串；GET 请求 body 为空，其 SHA256 为 `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`。
> 路径含 `/open/v1` 前缀，且不含 query 参数。

### 示例（PHP）

```php
$secret = 'sk_你的密钥';
$method = 'GET';
$path   = '/open/v1/ping';
$ts     = (string) time();
$body   = '';

$stringToSign = implode("\n", [
    $method,
    $path,
    $ts,
    hash('sha256', $body),
]);
$signature = hash_hmac('sha256', $stringToSign, $secret);

// 请求时带上：
// X-API-Key: ak_xxx
// X-API-Timestamp: $ts
// X-API-Signature: $signature
```

### 示例（curl）

```bash
TS=$(date +%s)
SIG=$(php -r '$s=$argv[1];echo hash_hmac("sha256", implode("\n",["GET","/open/v1/ping",$argv[2],hash("sha256","")]),$s);' 'sk_你的密钥' "$TS")
curl -H "X-API-Key: ak_你的KeyID" \
     -H "X-API-Timestamp: $TS" \
     -H "X-API-Signature: $SIG" \
     http://你的域名/open/v1/ping
```

## 开放接口

接口按模块组织在 `app/Controller/OpenApi/`（与后台 `app/Controller/Api/` 目录结构对齐），统一前缀 `/open/v1`，统一走 API Key 签名鉴权。

### 自检模块

| 方法 | 路径 | 所需 scope | 说明 |
|---|---|---|---|
| GET | `/open/v1/ping` | 无 | 连通性与签名自检，返回 `pong` 与服务端时间 |

### 用户模块

| 方法 | 路径 | 所需 scope | 说明 |
|---|---|---|---|
| GET | `/open/v1/users` | `users.read` | 启用用户分页列表，支持 `page` / `page_size`（最大 100） |
| GET | `/open/v1/users/{id}` | `users.read` | 启用用户详情；不存在或已停用返回 404 |

用户数据仅返回 `id` / `username` / `nickname` / `email` / `dept_id` / `status` / `created_at`，不含密码、TOTP 密钥与登录风控字段。

### 组织与角色模块

| 方法 | 路径 | 所需 scope | 说明 |
|---|---|---|---|
| GET | `/open/v1/departments` | `departments.read` | 启用部门平铺列表（`id` / `parent_id` / `name` / `code` / `leader` / `sort`），按 `sort` 排序，调用方自行组装树 |
| GET | `/open/v1/roles` | `roles.read` | 角色列表（`id` / `code` / `name` / `description` / `sort`），不下发权限点与数据范围 |

### 字典模块

| 方法 | 路径 | 所需 scope | 说明 |
|---|---|---|---|
| GET | `/open/v1/dicts/{code}` | `dicts.read` | 按编码取启用字典项，返回 `code` / `name` / `description` / `items`（`label` / `value` / `remark`）；编码不存在或已停用返回 404 |

### 通知模块

| 方法 | 路径 | 所需 scope | 说明 |
|---|---|---|---|
| POST | `/open/v1/notifications` | `notifications.push` | 向指定用户推送站内通知，body：`{"user_ids":[1],"title":"标题","content":"正文","level":"info"}` |

`level` 支持 `info` / `warn` / `error`，`title` 最多 128 字、`content` 最多 1000 字。

成功响应统一为 `{"code":0,"message":"ok","data":{...}}`；鉴权失败返回对应 HTTP 状态码与业务错误码。

### 扩展新模块

新增第三方接口只需三步：

1. 在 `app/Controller/OpenApi/` 增加模块控制器，继承 `AbstractOpenApiController`；
2. 在 `config/routes.php` 的 `/open/v1` 组内注册路由；
3. 在 `OpenApiAuthMiddleware::ROUTE_SCOPES` 登记路径模式与 scope，并在 `ApiKey` / `ApiKeyService` 增加 scope 常量与说明。

签名校验、防重放、审计日志由中间件统一处理，新模块自动继承。

## 安全说明

- **防重放**：同一 Key + 同一签名在 10 分钟内只能使用一次（Redis 原子写入），重复请求返回 401「检测到重放请求」。因此每次请求都要重新生成时间戳与签名。
- **scope 隔离**：Key 只拥有签发时勾选的 scope，调用超出范围的接口返回 403。
- **密文存储**：secret 不明文落库；JWT_SECRET 变更会导致旧 secret 无法解密，需要轮换全部 Key。
- **全程 HTTPS**：生产环境务必使用 HTTPS，避免请求头被窃听。

## 第三方登录 / LDAP

配置中心「第三方登录」分组提供 GitHub OAuth、企业微信扫码、LDAP 三类渠道参数，默认全部关闭：

- **GitHub OAuth**：创建 GitHub OAuth App，回调地址填 `http(s)://你的域名/api/auth/social/github/callback`，把 Client ID / Secret 填入配置并开启开关。
- **企业微信扫码**：在企微管理后台自建应用，配置可信域名与回调地址 `/api/auth/social/wecom/callback`，填入 CorpID / AgentID / Secret 并开启。
- **LDAP**：需 PHP 安装 `ldap` 扩展，填入服务器地址、端口、`base_dn`、服务账号与用户过滤器（`(uid=%U)`，`%U` 替换为输入账号），开启后登录页出现 LDAP 登录入口。

登录流程为：授权跳转（state 防 CSRF）→ 回调校验 → 按第三方唯一标识查找绑定关系 → 同邮箱自动关联已有账号，否则自动注册普通账号 → 签发一次性 ticket → 前端用 ticket 换取 token（token 不出现在 URL 中）。
