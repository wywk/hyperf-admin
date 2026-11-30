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

namespace App\Service;

use App\Model\User;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Redis\Redis;
use Hyperf\WebSocketServer\Sender;
use Throwable;

/**
 * 实时推送：维护 userId → fd 集合（Redis，跨 worker 共享），通过 Sender 推送到指定连接。
 *
 * 设计取舍：
 * - 一个用户可能有多个连接（多标签页/多设备），用 Redis set 存 fd，推送时逐个发
 * - 推送是「旁路」能力：Redis 异常或连接失效都只记日志，绝不影响业务主流程
 * - fd 与 worker 的绑定由 Hyperf Sender 内部处理（跨 worker 走 pipe message），
 *   因此这里只需记录 fd，不需要关心它落在哪个 worker
 */
class PushService
{
    private const USER_FDS = 'ws:user:fds:';

    private const FD_USER = 'ws:fd:user:';

    /** fd 映射的 TTL（秒）：略长于 access token 默认有效期，连接未正常关闭也能自然回收 */
    private const TTL = 9000;

    public function __construct(
        protected Redis $redis,
        protected Sender $sender,
        protected StdoutLoggerInterface $logger,
    ) {
    }

    /** 连接建立：登记 fd 与用户的双向映射 */
    public function bind(int $userId, int $fd): void
    {
        try {
            $this->redis->sAdd($this->userKey($userId), (string) $fd);
            $this->redis->expire($this->userKey($userId), self::TTL);
            $this->redis->setEx($this->fdKey($fd), self::TTL, (string) $userId);
        } catch (Throwable $e) {
            $this->logger->warning('[WS] 连接登记失败：' . $e->getMessage());
        }
    }

    /** 连接断开：清除映射 */
    public function unbind(int $fd): void
    {
        try {
            $userId = $this->redis->get($this->fdKey($fd));
            if (is_string($userId) && $userId !== '') {
                $this->redis->sRem($this->userKey((int) $userId), (string) $fd);
            }
            $this->redis->del($this->fdKey($fd));
        } catch (Throwable $e) {
            $this->logger->warning('[WS] 连接清理失败：' . $e->getMessage());
        }
    }

    /**
     * 给指定用户推送事件。所有连接都能收到；失效 fd 会被清理。
     *
     * @param array<string, mixed> $data
     */
    public function toUser(int $userId, string $event, array $data = []): void
    {
        if ($userId <= 0) {
            return;
        }
        $this->broadcastFds($this->fdsOf($userId), $event, $data, [$userId]);
    }

    /**
     * 给多个用户推送（如按角色群发）。
     *
     * @param array<int, int> $userIds
     * @param array<string, mixed> $data
     */
    public function toUsers(array $userIds, string $event, array $data = []): void
    {
        $fds = [];
        $owners = [];
        foreach (array_unique(array_filter(array_map('intval', $userIds))) as $userId) {
            foreach ($this->fdsOf($userId) as $fd) {
                $fds[$fd] = $fd;
                $owners[$fd] = $userId;
            }
        }
        $this->broadcastFds(array_values($fds), $event, $data, $owners);
    }

    /** 按角色推送（复用用户表的 role 字段） */
    public function toRole(string $role, string $event, array $data = []): void
    {
        if ($role === '') {
            return;
        }
        /** @var array<int, int> $ids */
        $ids = User::query()->where('role', $role)->where('status', 1)->pluck('id')->all();
        $this->toUsers($ids, $event, $data);
    }

    /** 广播给所有在线连接 */
    public function broadcast(string $event, array $data = []): void
    {
        try {
            $keys = $this->redis->keys($this->fdKey('*'));
            $fds = [];
            foreach ((array) $keys as $key) {
                $fds[] = (int) str_replace($this->fdKey(''), '', (string) $key);
            }
            $this->broadcastFds($fds, $event, $data, []);
        } catch (Throwable $e) {
            $this->logger->warning('[WS] 广播失败：' . $e->getMessage());
        }
    }

    /** 某用户当前在线连接数 */
    public function onlineCount(int $userId): int
    {
        try {
            return (int) $this->redis->sCard($this->userKey($userId));
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @param array<int, int> $fds
     * @param array<int, int> $owners fd => userId，用于失效时精确清理
     */
    private function broadcastFds(array $fds, string $event, array $data, array $owners): void
    {
        if ($fds === []) {
            return;
        }
        $payload = (string) json_encode([
            'event' => $event,
            'data' => $data,
            'time' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);

        foreach ($fds as $fd) {
            try {
                $ok = $this->sender->push($fd, $payload);
                if (! $ok) {
                    // push 返回 false 通常是连接已断，顺手清理映射
                    $this->unbind($fd);
                }
            } catch (Throwable $e) {
                $this->logger->warning(sprintf('[WS] 推送 fd=%d 失败：%s', $fd, $e->getMessage()));
                $this->unbind($fd);
            }
        }
    }

    /**
     * @return array<int, int>
     */
    private function fdsOf(int $userId): array
    {
        try {
            $raw = $this->redis->sMembers($this->userKey($userId));
        } catch (Throwable) {
            return [];
        }

        $fds = [];
        foreach ((array) $raw as $fd) {
            $fds[] = (int) $fd;
        }

        return $fds;
    }

    private function userKey(int $userId): string
    {
        return self::USER_FDS . $userId;
    }

    private function fdKey(int|string $fd): string
    {
        return self::FD_USER . $fd;
    }
}
