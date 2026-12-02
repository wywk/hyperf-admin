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
use App\Controller\Api\AiController;
use App\Controller\Api\ApiKeyController;
use App\Controller\Api\AuthController;
use App\Controller\Api\BackupController;
use App\Controller\Api\CategoryController;
use App\Controller\Api\ConfigController;
use App\Controller\Api\CrontabController;
use App\Controller\Api\DashboardController;
use App\Controller\Api\DepartmentController;
use App\Controller\Api\DictController;
use App\Controller\Api\DocsController;
use App\Controller\Api\FileController;
use App\Controller\Api\FormController;
use App\Controller\Api\GenController;
use App\Controller\Api\HealthController;
use App\Controller\Api\JobController;
use App\Controller\Api\LoginLogController;
use App\Controller\Api\MallCategoryController;
use App\Controller\Api\MallGoodsController;
use App\Controller\Api\MallGoodsSkuController;
use App\Controller\Api\MallOrderController;
use App\Controller\Api\MallOrderItemController;
use App\Controller\Api\NotificationController;
use App\Controller\Api\OperationLogController;
use App\Controller\Api\PermissionController;
use App\Controller\Api\ProductController;
use App\Controller\Api\RoleController;
use App\Controller\Api\SearchController;
use App\Controller\Api\SessionController;
use App\Controller\Api\SocialAuthController;
use App\Controller\Api\UserController;
use App\Controller\Api\WebAuthnController;
use App\Controller\Api\WorkflowController;
use App\Controller\OpenApi\DepartmentController as OpenDepartmentController;
use App\Controller\OpenApi\DictController as OpenDictController;
use App\Controller\OpenApi\NotificationController as OpenNotificationController;
use App\Controller\OpenApi\PingController as OpenPingController;
use App\Controller\OpenApi\RoleController as OpenRoleController;
use App\Controller\OpenApi\UserController as OpenUserController;
use App\Controller\UploadServeController;
use App\Controller\WsController;
use App\Middleware\AuthMiddleware;
use App\Middleware\OpenApiAuthMiddleware;
use App\Middleware\OperationLogMiddleware;
use Hyperf\HttpServer\Router\Router;

Router::addRoute(['GET', 'POST', 'HEAD'], '/', 'App\Controller\IndexController@index');

Router::get('/favicon.ico', function () {
    return '';
});

// 接口文档（公开）：自带样式的页面 + OpenAPI 3.0 规范
Router::get('/api/docs', [DocsController::class, 'index']);
Router::get('/api/docs/redoc', [DocsController::class, 'redoc']);
Router::get('/api/docs/openapi.json', [DocsController::class, 'json']);

// 公开接口
Router::addGroup('/api', function () {
    Router::post('/auth/login', [AuthController::class, 'login']);
    Router::post('/auth/refresh', [AuthController::class, 'refresh']);
    Router::get('/auth/captcha', [AuthController::class, 'captcha']);
    Router::post('/auth/totp/verify', [AuthController::class, 'verifyTotp']);

    // 第三方登录：渠道列表 / 授权跳转 / OAuth 回调 / ticket 换 token / LDAP 直连
    Router::get('/auth/social/providers', [SocialAuthController::class, 'providers']);
    Router::get('/auth/social/{provider:[a-z]+}/redirect', [SocialAuthController::class, 'redirect']);
    Router::get('/auth/social/{provider:[a-z]+}/callback', [SocialAuthController::class, 'callback']);
    Router::post('/auth/social/ticket', [SocialAuthController::class, 'ticket']);
    Router::post('/auth/ldap-login', [SocialAuthController::class, 'ldapLogin']);
    // WebAuthn 通行密钥：认证选项与登录验证无需登录态
    Router::get('/auth/webauthn/options', [WebAuthnController::class, 'options']);
    Router::post('/auth/webauthn/verify', [WebAuthnController::class, 'verify']);

    // 表单公开接口：按标识取已发布 Schema、提交数据（渲染方可以是任意前端/静态页）
    Router::get('/form/{code:[a-z][a-z0-9_-]*}', [FormController::class, 'publicSchema']);
    Router::post('/form/{code:[a-z][a-z0-9_-]*}/submit', [FormController::class, 'submit']);
});

// 需要登录的接口
Router::addGroup('/api', function () {
    Router::get('/auth/me', [AuthController::class, 'me']);
    Router::get('/dashboard/stats', [DashboardController::class, 'stats']);
    Router::get('/dashboard/overview', [DashboardController::class, 'overview']);

    // 全局搜索（仅需登录，结果为脱敏摘要）
    Router::get('/search', [SearchController::class, 'search']);
    // AI 助手（需登录）
    Router::get('/ai/bootstrap', [AiController::class, 'bootstrap']);
    Router::post('/ai/chat', [AiController::class, 'chat']);
    Router::get('/ai/sessions', [AiController::class, 'sessionList']);
    Router::post('/ai/sessions', [AiController::class, 'sessionCreate']);
    Router::get('/ai/sessions/{id:[0-9]+}', [AiController::class, 'sessionMessages']);
    Router::post('/ai/sessions/{id:[0-9]+}/rename', [AiController::class, 'sessionRename']);
    Router::post('/ai/sessions/{id:[0-9]+}/delete', [AiController::class, 'sessionDelete']);
    Router::get('/ai/rag/stats', [AiController::class, 'ragStats']);
    Router::get('/ai/rag/doc', [AiController::class, 'ragDoc']);
    Router::post('/ai/rag/reindex', [AiController::class, 'ragReindex']);
    Router::post('/ai/codegen/parse', [AiController::class, 'codegenParse']);
    Router::post('/ai/codegen/preview', [AiController::class, 'codegenPreview']);
    Router::post('/ai/codegen/apply', [AiController::class, 'codegenApply']);

    // 数据库备份/恢复（控制器内做 backup.* 权限校验）
    Router::get('/backups', [BackupController::class, 'index']);
    Router::post('/backups', [BackupController::class, 'create']);
    Router::get('/backups/{name:[a-zA-Z0-9_.\-]+}/download', [BackupController::class, 'download']);
    Router::post('/backups/{name:[a-zA-Z0-9_.\-]+}/restore', [BackupController::class, 'restore']);
    Router::delete('/backups/{name:[a-zA-Z0-9_.\-]+}', [BackupController::class, 'destroy']);
    Router::post('/auth/logout', [AuthController::class, 'logout']);
    Router::post('/auth/password', [AuthController::class, 'changePassword']);
    Router::post('/auth/totp/setup', [AuthController::class, 'setupTotp']);
    Router::post('/auth/totp/enable', [AuthController::class, 'enableTotp']);
    Router::post('/auth/totp/disable', [AuthController::class, 'disableTotp']);
    // WebAuthn 通行密钥管理（需登录）
    Router::post('/auth/webauthn/register/options', [WebAuthnController::class, 'registerOptions']);
    Router::post('/auth/webauthn/register', [WebAuthnController::class, 'register']);
    Router::get('/auth/webauthn/credentials', [WebAuthnController::class, 'credentials']);
    Router::delete('/auth/webauthn/credentials/{id:\d+}', [WebAuthnController::class, 'remove']);
    Router::get('/auth/login-logs', [LoginLogController::class, 'index']);
    Router::get('/auth/login-logs/export', [LoginLogController::class, 'export']);
    Router::get('/operation-logs', [OperationLogController::class, 'index']);
    Router::get('/operation-logs/export', [OperationLogController::class, 'export']);
    Router::get('/operation-logs/{id:\d+}', [OperationLogController::class, 'show']);

    // 站内消息：只操作自己的消息，登录即可
    Router::get('/notifications', [NotificationController::class, 'index']);
    Router::get('/notifications/summary', [NotificationController::class, 'summary']);
    Router::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Router::post('/notifications/{id:\d+}/read', [NotificationController::class, 'read']);
    Router::delete('/notifications/read', [NotificationController::class, 'clearRead']);
    Router::delete('/notifications/{id:\d+}', [NotificationController::class, 'destroy']);

    // 异步任务中心：创建任务登录即可；列表按 jobs.view 权限决定看全部还是只看自己
    Router::get('/jobs', [JobController::class, 'index']);
    Router::get('/jobs/running', [JobController::class, 'running']);
    Router::post('/jobs/export', [JobController::class, 'createExport']);
    Router::post('/jobs/{id:\d+}/retry', [JobController::class, 'retry']);
    Router::delete('/jobs/{id:\d+}', [JobController::class, 'destroy']);

    // 系统健康监控（health.view 权限）
    Router::get('/health', [HealthController::class, 'overview']);

    // 定时任务（接口内部做 crontab.* 权限校验）
    Router::get('/crontabs', [CrontabController::class, 'index']);
    Router::post('/crontabs', [CrontabController::class, 'store']);
    Router::put('/crontabs/{id:\d+}', [CrontabController::class, 'update']);
    Router::delete('/crontabs/{id:\d+}', [CrontabController::class, 'destroy']);
    Router::post('/crontabs/{id:\d+}/run', [CrontabController::class, 'run']);
    Router::get('/crontabs/{id:\d+}/logs', [CrontabController::class, 'logs']);

    // 权限树（接口内部再做 permission.* 权限校验；角色授权弹窗也读它）
    Router::get('/permissions', [PermissionController::class, 'index']);
    Router::post('/permissions', [PermissionController::class, 'store']);
    Router::put('/permissions/{id:\d+}', [PermissionController::class, 'update']);
    Router::delete('/permissions/{id:\d+}', [PermissionController::class, 'destroy']);

    // 角色管理 + 角色授权
    // 角色 / 用户（接口内部做 user.* 权限校验）
    Router::get('/users', [UserController::class, 'index']);
    Router::post('/users', [UserController::class, 'store']);
    Router::put('/users/{id:\d+}', [UserController::class, 'update']);
    Router::put('/users/{id:\d+}/status', [UserController::class, 'updateStatus']);
    Router::put('/users/{id:\d+}/password', [UserController::class, 'resetPassword']);
    Router::delete('/users/{id:\d+}', [UserController::class, 'destroy']);

    // 部门（数据权限的基础数据）
    Router::get('/departments', [DepartmentController::class, 'index']);
    Router::post('/departments', [DepartmentController::class, 'store']);
    Router::put('/departments/{id:\d+}', [DepartmentController::class, 'update']);
    Router::delete('/departments/{id:\d+}', [DepartmentController::class, 'destroy']);

    // 在线会话（接口内部做 session.* 权限校验）
    Router::get('/sessions', [SessionController::class, 'index']);
    Router::delete('/sessions/user/{userId:\d+}', [SessionController::class, 'kickUser']);
    Router::delete('/sessions/{userId:\d+}/{familyId:[a-zA-Z0-9]+}', [SessionController::class, 'kick']);

    // 系统配置（接口内部做 config.* 权限校验）
    Router::get('/configs', [ConfigController::class, 'index']);
    Router::put('/configs', [ConfigController::class, 'update']);

    Router::get('/roles', [RoleController::class, 'index']);
    Router::post('/roles', [RoleController::class, 'store']);
    Router::put('/roles/{id:\d+}', [RoleController::class, 'update']);
    Router::delete('/roles/{id:\d+}', [RoleController::class, 'destroy']);
    Router::get('/roles/{id:\d+}/permissions', [RoleController::class, 'permissions']);
    Router::put('/roles/{id:\d+}/permissions', [RoleController::class, 'syncPermissions']);

    // 表单管理（接口内部再做 form.* 权限校验）
    Router::get('/forms', [FormController::class, 'index']);
    Router::post('/forms', [FormController::class, 'store']);
    Router::get('/forms/{id:\d+}', [FormController::class, 'show']);
    Router::put('/forms/{id:\d+}', [FormController::class, 'update']);
    Router::delete('/forms/{id:\d+}', [FormController::class, 'destroy']);
    Router::get('/forms/{id:\d+}/submissions', [FormController::class, 'submissions']);

    // 代码生成器（接口内部做 gen.* 权限校验）
    Router::get('/gen/tables', [GenController::class, 'tables']);
    Router::get('/gen/tables/{table:[a-zA-Z_][a-zA-Z0-9_]*}/fields', [GenController::class, 'fields']);
    Router::post('/gen/preview', [GenController::class, 'preview']);
    Router::post('/gen/generate', [GenController::class, 'generate']);

    // 文件管理（接口内部做 file.* 权限校验）
    Router::post('/files/upload', [FileController::class, 'upload']);
    Router::get('/files', [FileController::class, 'index']);
    Router::delete('/files/{id:\d+}', [FileController::class, 'destroy']);
    Router::get('/files/{id:\d+}/download', [FileController::class, 'download']);

    // 数据字典（管理接口内部做 dict.* 权限校验；items/batch 只需登录）
    // 注意：{code} 路由要放在 types/items 之后，避免吞掉两段路径
    Router::get('/dict/types', [DictController::class, 'types']);
    Router::post('/dict/types', [DictController::class, 'storeType']);
    Router::put('/dict/types/{id:\d+}', [DictController::class, 'updateType']);
    Router::delete('/dict/types/{id:\d+}', [DictController::class, 'destroyType']);
    Router::get('/dict/types/{id:\d+}/items', [DictController::class, 'items']);
    Router::post('/dict/types/{id:\d+}/items', [DictController::class, 'storeItem']);
    Router::put('/dict/items/{id:\d+}', [DictController::class, 'updateItem']);
    Router::delete('/dict/items/{id:\d+}', [DictController::class, 'destroyItem']);
    Router::post('/dict/batch', [DictController::class, 'batch']);
    Router::get('/dict/{code:[a-z][a-z0-9_]*}', [DictController::class, 'data']);

    // 工作流：实例数据始终按申请人/审批任务隔离，流程定义需 workflow.manage。
    Router::get('/workflows', [WorkflowController::class, 'workflows']);
    Router::get('/workflows/users', [WorkflowController::class, 'users']);
    Router::post('/workflows', [WorkflowController::class, 'store']);
    Router::put('/workflows/{id:\d+}', [WorkflowController::class, 'update']);
    Router::delete('/workflows/{id:\d+}', [WorkflowController::class, 'destroy']);
    Router::get('/workflow/available', [WorkflowController::class, 'available']);
    Router::get('/workflow/instances', [WorkflowController::class, 'index']);
    Router::post('/workflow/instances/{id:\d+}', [WorkflowController::class, 'start']);
    Router::get('/workflow/instances/{id:\d+}', [WorkflowController::class, 'detail']);
    Router::post('/workflow/tasks/{id:\d+}', [WorkflowController::class, 'handle']);
    Router::post('/workflow/instances/{id:\d+}/withdraw', [WorkflowController::class, 'withdraw']);
    // 操作日志中间件放 AuthMiddleware 之后：保证 user 已解析进协程上下文
}, ['middleware' => [AuthMiddleware::class, OperationLogMiddleware::class]]);

// 本地上传文件的公开访问（文件名为随机 UUID，路径由 LocalDriver::absolute 校验防穿越）
Router::get('/uploads/{path:.*}', [UploadServeController::class, 'show']);

// [gen:mall_category] start（代码生成器维护，勿手改）
Router::addGroup('/api', function () {
    Router::get('/mall_category', [MallCategoryController::class, 'index']);
    Router::post('/mall_category', [MallCategoryController::class, 'store']);
    Router::get('/mall_category/{id:\d+}', [MallCategoryController::class, 'show']);
    Router::put('/mall_category/{id:\d+}', [MallCategoryController::class, 'update']);
    Router::delete('/mall_category/{id:\d+}', [MallCategoryController::class, 'destroy']);
}, ['middleware' => [AuthMiddleware::class]]);
// [gen:mall_category] end

// [gen:mall_goods] start（代码生成器维护，勿手改）
Router::addGroup('/api', function () {
    Router::get('/mall_goods', [MallGoodsController::class, 'index']);
    Router::post('/mall_goods', [MallGoodsController::class, 'store']);
    Router::get('/mall_goods/{id:\d+}', [MallGoodsController::class, 'show']);
    Router::put('/mall_goods/{id:\d+}', [MallGoodsController::class, 'update']);
    Router::delete('/mall_goods/{id:\d+}', [MallGoodsController::class, 'destroy']);
}, ['middleware' => [AuthMiddleware::class]]);
// [gen:mall_goods] end

// [gen:mall_goods_sku] start（代码生成器维护，勿手改）
Router::addGroup('/api', function () {
    Router::get('/mall_goods_sku', [MallGoodsSkuController::class, 'index']);
    Router::post('/mall_goods_sku', [MallGoodsSkuController::class, 'store']);
    Router::get('/mall_goods_sku/{id:\d+}', [MallGoodsSkuController::class, 'show']);
    Router::put('/mall_goods_sku/{id:\d+}', [MallGoodsSkuController::class, 'update']);
    Router::delete('/mall_goods_sku/{id:\d+}', [MallGoodsSkuController::class, 'destroy']);
}, ['middleware' => [AuthMiddleware::class]]);
// [gen:mall_goods_sku] end

// [gen:mall_order] start（代码生成器维护，勿手改）
Router::addGroup('/api', function () {
    Router::get('/mall_order', [MallOrderController::class, 'index']);
    Router::post('/mall_order', [MallOrderController::class, 'store']);
    Router::get('/mall_order/{id:\d+}', [MallOrderController::class, 'show']);
    Router::put('/mall_order/{id:\d+}', [MallOrderController::class, 'update']);
    Router::delete('/mall_order/{id:\d+}', [MallOrderController::class, 'destroy']);
}, ['middleware' => [AuthMiddleware::class]]);
// [gen:mall_order] end

// [gen:mall_order_item] start（代码生成器维护，勿手改）
Router::addGroup('/api', function () {
    Router::get('/mall_order_item', [MallOrderItemController::class, 'index']);
    Router::post('/mall_order_item', [MallOrderItemController::class, 'store']);
    Router::get('/mall_order_item/{id:\d+}', [MallOrderItemController::class, 'show']);
    Router::put('/mall_order_item/{id:\d+}', [MallOrderItemController::class, 'update']);
    Router::delete('/mall_order_item/{id:\d+}', [MallOrderItemController::class, 'destroy']);
}, ['middleware' => [AuthMiddleware::class]]);
// [gen:mall_order_item] end

// [gen:category] start（代码生成器维护，勿手改）
Router::addGroup('/api', function () {
    Router::get('/category', [CategoryController::class, 'index']);
    Router::get('/category/export', [CategoryController::class, 'export']);
    Router::post('/category/import', [CategoryController::class, 'import']);
    Router::post('/category', [CategoryController::class, 'store']);
    Router::get('/category/{id:\d+}', [CategoryController::class, 'show']);
    Router::put('/category/{id:\d+}', [CategoryController::class, 'update']);
    Router::delete('/category/{id:\d+}', [CategoryController::class, 'destroy']);
    Router::post('/category/batch-delete', [CategoryController::class, 'batchDestroy']);
}, ['middleware' => [AuthMiddleware::class]]);
// [gen:category] end

// [gen:product] start（代码生成器维护，勿手改）
Router::addGroup('/api', function () {
    Router::get('/product', [ProductController::class, 'index']);
    Router::get('/product/export', [ProductController::class, 'export']);
    Router::post('/product/import', [ProductController::class, 'import']);
    Router::post('/product', [ProductController::class, 'store']);
    Router::get('/product/{id:\d+}', [ProductController::class, 'show']);
    Router::put('/product/{id:\d+}', [ProductController::class, 'update']);
    Router::delete('/product/{id:\d+}', [ProductController::class, 'destroy']);
    Router::post('/product/batch-delete', [ProductController::class, 'batchDestroy']);
}, ['middleware' => [AuthMiddleware::class]]);
// [gen:product] end

// 开放平台 API Key 管理（需登录 + openapi.manage 权限，方法内校验）
Router::addGroup('/api', function () {
    Router::get('/open-keys/scopes', [ApiKeyController::class, 'scopes']);
    Router::get('/open-keys', [ApiKeyController::class, 'index']);
    Router::post('/open-keys', [ApiKeyController::class, 'create']);
    Router::post('/open-keys/{id:\d+}/rotate', [ApiKeyController::class, 'rotate']);
    Router::post('/open-keys/{id:\d+}/status', [ApiKeyController::class, 'status']);
    Router::get('/open-keys/{id:\d+}/logs', [ApiKeyController::class, 'logs']);
    Router::delete('/open-keys/{id:\d+}', [ApiKeyController::class, 'destroy']);
}, ['middleware' => [AuthMiddleware::class]]);

// 开放接口：按模块拆分为独立控制器，独立鉴权（API Key 签名），不走登录态
Router::addGroup('/open/v1', function () {
    // 自检
    Router::get('/ping', [OpenPingController::class, 'ping']);

    // 用户模块（users.read）
    Router::get('/users', [OpenUserController::class, 'index']);
    Router::get('/users/{id:\d+}', [OpenUserController::class, 'show']);

    // 组织与权限基础数据（departments.read / roles.read）
    Router::get('/departments', [OpenDepartmentController::class, 'index']);
    Router::get('/roles', [OpenRoleController::class, 'index']);

    // 数据字典（dicts.read）
    Router::get('/dicts/{code:[a-z][a-z0-9_]*}', [OpenDictController::class, 'data']);

    // 通知下发（notifications.push）
    Router::post('/notifications', [OpenNotificationController::class, 'push']);
}, ['middleware' => [OpenApiAuthMiddleware::class]]);

// WebSocket：握手走独立 server，鉴权中间件把 token 校验结果写入 WsContext
Router::addServer('websocket', function () {
    Router::get('/ws', WsController::class);
});
