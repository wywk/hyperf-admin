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

namespace App\Controller;

use App\Service\PushService;
use Hyperf\Contract\OnCloseInterface;
use Hyperf\Contract\OnMessageInterface;
use Hyperf\Contract\OnOpenInterface;
use Hyperf\WebSocketServer\Context as WsContext;
use Swoole\Http\Request;
use Swoole\WebSocket\Server;

/**
 * WebSocket 连接处理器：注册在 websocket server 的 /ws 路由上。
 *
 * - onOpen：握手鉴权中间件已把 user_id 放进 request attribute，这里登记 fd 映射并回一条 connected
 * - onMessage：只处理心跳 ping → pong，其余消息忽略（推送是单向的，客户端不需要上行业务数据）
 * - onClose：清理 fd 映射
 */
class WsController implements OnOpenInterface, OnMessageInterface, OnCloseInterface
{
    public function __construct(protected PushService $push)
    {
    }

    public function onOpen($server, $request): void
    {
        $fd = (int) ($request->fd ?? 0);

        // 鉴权结果由中间件写入 WsContext（按 fd 隔离），onOpen 里按 fd 读取
        $userId = (int) WsContext::get('user_id', 0, $fd);
        if ($fd <= 0 || $userId <= 0) {
            return;
        }

        $this->push->bind($userId, $fd);
        $server->push($fd, (string) json_encode([
            'event' => 'connected',
            'data' => ['user_id' => $userId],
            'time' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE));
    }

    public function onMessage($server, $frame): void
    {
        $data = json_decode((string) $frame->data, true);
        if (is_array($data) && ($data['event'] ?? '') === 'ping') {
            $server->push($frame->fd, (string) json_encode([
                'event' => 'pong',
                'time' => date('Y-m-d H:i:s'),
            ], JSON_UNESCAPED_UNICODE));
        }
    }

    public function onClose($server, int $fd, int $reactorId): void
    {
        $this->push->unbind($fd);
    }
}
