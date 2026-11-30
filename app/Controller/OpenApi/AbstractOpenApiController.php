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

namespace App\Controller\OpenApi;

use App\Common\ApiCode;
use App\Common\ApiResponse;
use App\Controller\AbstractController;
use Psr\Http\Message\ResponseInterface;

/**
 * 开放接口模块控制器基类。
 *
 * 目录组织与后台 app/Controller/Api 对齐，但鉴权不同：
 * 这里的接口不走登录态，由 OpenApiAuthMiddleware 校验 API Key 签名与 scope。
 */
abstract class AbstractOpenApiController extends AbstractController
{
    /**
     * 解析 JSON 请求体；非法 JSON 按空数组处理，由各模块自行校验必填项。
     *
     * @return array<string, mixed>
     */
    protected function jsonBody(): array
    {
        $body = json_decode((string) $this->request->getBody(), true);

        return is_array($body) ? $body : [];
    }

    /**
     * 统一分页参数：page >= 1，page_size 限定在 1..maxSize。
     *
     * @return array{0: int, 1: int} [page, pageSize]
     */
    protected function pagination(int $defaultSize = 20, int $maxSize = 100): array
    {
        $params = $this->request->getQueryParams();

        return [
            max(1, (int) ($params['page'] ?? 1)),
            min($maxSize, max(1, (int) ($params['page_size'] ?? $defaultSize))),
        ];
    }

    protected function validationFail(string $message): ResponseInterface
    {
        return ApiResponse::fail(ApiCode::VALIDATION_FAILED, $message);
    }

    protected function notFound(string $message = '资源不存在'): ResponseInterface
    {
        return ApiResponse::fail(ApiCode::NOT_FOUND, $message);
    }
}
