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

namespace App\Middleware;

use App\Common\ApiCode;
use App\Common\ApiResponse;
use App\Exception\BusinessException;
use App\Model\ApiKey;
use App\Model\OpenApiLog;
use App\Support\SecretCipher;
use Hyperf\Context\Context;
use Hyperf\Redis\Redis;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * 开放接口签名鉴权：.
 *
 * Headers:
 *   X-API-Key: ak_xxx
 *   X-API-Timestamp: Unix 秒（容差 ±300 秒）
 *   X-API-Signature: hex(hmac_sha256(secret, METHOD \n PATH \n TIMESTAMP \n sha256_hex(BODY)))
 *
 * 防重放：同一 key + 签名 10 分钟内只允许出现一次（Redis 原子写入）。
 * 每次调用（成功或失败）都会写入 open_api_logs 审计。
 */
class OpenApiAuthMiddleware implements MiddlewareInterface
{
    /**
     * 路径模式 -> 所需 scope（/open/v1 前缀已在路由组剥离）。
     *
     * 键支持 {id} / {code} 占位符，按路径段匹配；空字符串表示无需额外 scope。
     * 新增模块时只需在此登记，鉴权与审计自动生效。
     *
     * @var array<string, string>
     */
    public const ROUTE_SCOPES = [
        '/ping' => '',
        '/users' => ApiKey::SCOPE_USERS_READ,
        '/users/{id}' => ApiKey::SCOPE_USERS_READ,
        '/departments' => ApiKey::SCOPE_DEPARTMENTS_READ,
        '/roles' => ApiKey::SCOPE_ROLES_READ,
        '/dicts/{code}' => ApiKey::SCOPE_DICTS_READ,
        '/notifications' => ApiKey::SCOPE_NOTIFICATIONS_PUSH,
    ];

    private const TIMESTAMP_TOLERANCE = 300;

    private const NONCE_TTL = 600;

    public function __construct(
        protected Redis $redis,
        protected SecretCipher $cipher,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // 同一请求只鉴权一次：测试框架多次初始化 HTTP Client 会把路由中间件重复注册，
        // 重复执行会让防重放误判。按请求对象去重，不影响不同请求之间的隔离。
        $fingerprint = spl_object_hash($request);
        if (Context::get('openapi_auth_request') === $fingerprint) {
            return $handler->handle($request);
        }
        Context::set('openapi_auth_request', $fingerprint);

        $startedAt = microtime(true);
        $method = strtoupper($request->getMethod());
        // PSR-7 getPath() 已带前导斜杠，不能再拼 '/'
        $path = $request->getUri()->getPath();
        // 路由组前缀剥离，映射到 scope 表
        $relativePath = preg_replace('#^/open/v1#', '', $path) ?? $path;
        $requiredScope = self::resolveScope($relativePath);

        $keyId = (string) $request->getHeaderLine('X-API-Key');
        $timestamp = (string) $request->getHeaderLine('X-API-Timestamp');
        $signature = (string) $request->getHeaderLine('X-API-Signature');
        $ip = (string) ($request->getServerParams()['remote_addr'] ?? '');

        $body = (string) $request->getBody();

        try {
            if ($keyId === '' || $timestamp === '' || $signature === '') {
                throw new BusinessException(ApiCode::UNAUTHORIZED, '缺少 API Key 鉴权头');
            }

            if (! ctype_digit($timestamp) || abs((int) $timestamp - time()) > self::TIMESTAMP_TOLERANCE) {
                throw new BusinessException(ApiCode::UNAUTHORIZED, '请求时间戳超出容差，请校准系统时间');
            }

            /** @var null|ApiKey $key */
            $key = ApiKey::query()->where('key_id', $keyId)->first();
            if ($key === null) {
                throw new BusinessException(ApiCode::UNAUTHORIZED, 'API Key 无效');
            }

            if ((int) $key->status !== ApiKey::STATUS_ENABLED) {
                throw new BusinessException(ApiCode::FORBIDDEN, 'API Key 已停用');
            }

            if ($key->expires_at !== null && $key->expires_at->isPast()) {
                throw new BusinessException(ApiCode::FORBIDDEN, 'API Key 已过期');
            }

            if ($requiredScope === null) {
                throw new BusinessException(ApiCode::NOT_FOUND, '开放接口不存在');
            }

            if ($requiredScope !== '' && ! in_array($requiredScope, (array) $key->scopes, true)) {
                throw new BusinessException(ApiCode::FORBIDDEN, 'API Key 无该接口的授权范围：' . $requiredScope);
            }

            // 解密 secret 计算 HMAC 并对比（时序安全）
            $secret = $this->cipher->decrypt((string) $key->secret_cipher);
            $expected = $this->cipher->sign($secret, $method, $path, $timestamp, $body);
            if (! hash_equals($expected, strtolower($signature))) {
                throw new BusinessException(ApiCode::UNAUTHORIZED, '签名校验失败');
            }

            // 防重放：同一 key + 签名 10 分钟内仅一次。
            // 用全局唯一的 key_id 而非自增数据库 id，避免 Key 删除重建后 id 复用导致误判。
            $nonceKey = 'openapi:nonce:' . $keyId . ':' . hash('sha256', $signature);
            if (! $this->redis->set($nonceKey, 1, ['nx', 'ex' => self::NONCE_TTL])) {
                throw new BusinessException(ApiCode::UNAUTHORIZED, '检测到重放请求');
            }

            $response = $handler->handle($request);

            $this->log($key, $method, $path, $ip, $response->getStatusCode(), $startedAt, '');

            // 开放接口补充统一头部，便于调用方排查
            return $response->withHeader('X-Api-Request-Id', (string) ($request->getHeaderLine('X-Request-Id') ?: bin2hex(random_bytes(8))));
        } catch (BusinessException $e) {
            $this->logFail($e, $keyId, $method, $path, $ip, $startedAt);

            return ApiResponse::fail($e->getApiCode(), $e->getMessage());
        } catch (Throwable $e) {
            $this->logFail($e, $keyId, $method, $path, $ip, $startedAt);

            return ApiResponse::fail(ApiCode::FAILED, '开放接口内部错误');
        }
    }

    /**
     * 按路径段解析所需 scope：精确匹配优先，其次匹配带 {param} 占位符的模式。
     *
     * 返回 null 表示开放接口不存在（对应 404），返回空串表示无需额外 scope。
     */
    private static function resolveScope(string $path): ?string
    {
        if (array_key_exists($path, self::ROUTE_SCOPES)) {
            return self::ROUTE_SCOPES[$path];
        }

        $segments = explode('/', trim($path, '/'));
        foreach (self::ROUTE_SCOPES as $pattern => $scope) {
            $patternSegments = explode('/', trim($pattern, '/'));
            if (count($segments) !== count($patternSegments)) {
                continue;
            }

            foreach ($patternSegments as $index => $segment) {
                $isPlaceholder = str_starts_with($segment, '{') && str_ends_with($segment, '}');
                if (! $isPlaceholder && $segment !== $segments[$index]) {
                    continue 2;
                }
            }

            return $scope;
        }

        return null;
    }

    /**
     * 候选签名已废弃：签名验证在 process() 内用解密后的 secret 直接计算。
     */
    private function log(ApiKey $key, string $method, string $path, string $ip, int $statusCode, float $startedAt, string $error): void
    {
        try {
            OpenApiLog::query()->create([
                'api_key_id' => (int) $key->id,
                'key_name' => (string) $key->name,
                'method' => $method,
                'path' => mb_substr($path, 0, 255),
                'ip' => $ip,
                'status_code' => $statusCode,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'error' => $error,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            ApiKey::query()->where('id', $key->id)->update([
                'last_used_at' => date('Y-m-d H:i:s'),
                'last_ip' => $ip,
            ]);
        } catch (Throwable) {
            // 审计失败不阻断调用
        }
    }

    private function logFail(Throwable $e, string $keyId, string $method, string $path, string $ip, float $startedAt): void
    {
        try {
            $key = $keyId === '' ? null : ApiKey::query()->where('key_id', $keyId)->first();
            OpenApiLog::query()->create([
                'api_key_id' => $key?->id ?? 0,
                'key_name' => (string) ($key?->name ?? ''),
                'method' => $method,
                'path' => mb_substr($path, 0, 255),
                'ip' => $ip,
                'status_code' => $e instanceof BusinessException ? $e->getApiCode()->value : 500,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'error' => mb_substr($e->getMessage(), 0, 255),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable) {
        }
    }
}
