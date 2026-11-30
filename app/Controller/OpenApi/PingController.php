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

use App\Common\ApiResponse;
use Psr\Http\Message\ResponseInterface;

/**
 * 连通性自检模块：无需额外 scope，验证签名链路是否正确。
 */
class PingController extends AbstractOpenApiController
{
    public function ping(): ResponseInterface
    {
        return ApiResponse::success([
            'pong' => true,
            'time' => date('Y-m-d H:i:s'),
        ]);
    }
}
