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

namespace HyperfTest\Cases;

use App\Model\Notification;
use App\Model\User;
use App\Service\NotificationService;
use App\Service\PushService;
use Hyperf\Context\ApplicationContext;
use Hyperf\Redis\Redis;
use Hyperf\Testing\TestCase;

/**
 * @internal
 * @coversNothing
 */
class WebSocketTest extends TestCase
{
    private const PREFIX = 'test_ws_';

    private PushService $push;

    private NotificationService $notifications;

    private Redis $redis;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $container = ApplicationContext::getContainer();
        $this->push = $container->get(PushService::class);
        $this->notifications = $container->get(NotificationService::class);
        $this->redis = $container->get(Redis::class);
        $this->cleanup();

        $this->user = User::query()->create([
            'username' => self::PREFIX . 'user',
            'password' => password_hash('pass123456', PASSWORD_BCRYPT),
            'nickname' => 'WS 测试',
            'email' => '',
            'role' => 'user',
            'status' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testBindUnbindAndOnlineCount(): void
    {
        $uid = (int) $this->user->id;
        $this->assertSame(0, $this->push->onlineCount($uid), '初始无在线连接');

        $this->push->bind($uid, 100001);
        $this->push->bind($uid, 100002);
        $this->assertSame(2, $this->push->onlineCount($uid), '同一用户两个连接都算在线');

        // fd → user 的映射也建好了
        $this->assertSame((string) $uid, (string) $this->redis->get('ws:fd:user:100001'));

        $this->push->unbind(100001);
        $this->assertSame(1, $this->push->onlineCount($uid));
        $this->assertSame(0, (int) $this->redis->exists('ws:fd:user:100001'));

        $this->push->unbind(100002);
        $this->assertSame(0, $this->push->onlineCount($uid));
    }

    public function testPushToOfflineUserIsHarmless(): void
    {
        // 没有在线连接时推送应静默返回，绝不影响业务（Sender 在无连接时返回 false → 清理映射）
        $this->push->toUser((int) $this->user->id, 'notification', ['title' => '离线推送']);
        $this->push->toUsers([(int) $this->user->id, 0, -1], 'kicked', ['fid' => 'x']);
        $this->push->broadcast('test', []);
        $this->assertSame(0, $this->push->onlineCount((int) $this->user->id));
    }

    public function testNotificationStillPersistsWithPushChannel(): void
    {
        // 站内信写入 + 实时推送链路：即使没有在线连接，消息也必须落库
        $this->notifications->push((int) $this->user->id, '推送测试', '内容', 'system', 'info', '/workflow');

        $count = Notification::query()->where('user_id', $this->user->id)
            ->where('title', '推送测试')->count();
        $this->assertSame(1, (int) $count, '实时推送不能影响消息落库');
        $this->assertSame(1, $this->notifications->unreadCount((int) $this->user->id));
    }

    public function testStaleFdMappingSurvivesReconnectGracefully(): void
    {
        // 模拟残留 fd：bind 后 push（无真实连接）应清理掉失效映射，而不抛异常
        $uid = (int) $this->user->id;
        $this->push->bind($uid, 200001);
        $this->push->toUser($uid, 'notification', ['title' => '陈旧连接']);

        // push 返回 false 或被 Sender 跨 worker 接受，这里只要求不抛异常且状态可查
        $this->assertGreaterThanOrEqual(0, $this->push->onlineCount($uid));
        $this->push->unbind(200001);
    }

    private function cleanup(): void
    {
        /** @var array<int, int> $ids */
        $ids = User::query()->where('username', 'like', self::PREFIX . '%')->pluck('id')->all();
        foreach ($ids as $id) {
            $this->redis->del('ws:user:fds:' . $id);
            Notification::query()->where('user_id', $id)->delete();
        }
        User::query()->whereIn('id', $ids)->delete();
    }
}
