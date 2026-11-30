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
use App\Middleware\CorsMiddleware;
use App\Middleware\RequestIdMiddleware;
use App\Middleware\WsAuthMiddleware;

/*
 * This file is part of Hyperf.
 *
 * @see     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */
return [
    'http' => [
        // 先注入 request_id，后续中间件与异常处理都能拿到
        RequestIdMiddleware::class,
        CorsMiddleware::class,
    ],
    // WebSocket 握手鉴权：?token=<access_token>
    'websocket' => [
        WsAuthMiddleware::class,
    ],
];
