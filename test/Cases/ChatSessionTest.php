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

use App\Exception\BusinessException;
use App\Model\AiChatMessage;
use App\Model\AiChatSession;
use App\Model\User;
use App\Service\ChatSessionService;
use Hyperf\Context\ApplicationContext;
use Hyperf\Testing\TestCase;

/**
 * @internal
 * @coversNothing
 */
class ChatSessionTest extends TestCase
{
    private const PREFIX = 'chat_sess_t_';

    private ChatSessionService $sessions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessions = ApplicationContext::getContainer()->get(ChatSessionService::class);
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testCreateListRenameAndDelete(): void
    {
        $userId = $this->createUser('a')->id;
        $created = $this->sessions->create((int) $userId, '第一条会话');
        $this->assertSame('第一条会话', $created['title']);
        $this->assertGreaterThan(0, $created['id']);

        $list = $this->sessions->list((int) $userId);
        $this->assertCount(1, $list);
        $this->assertSame('第一条会话', $list[0]['title']);

        $renamed = $this->sessions->rename((int) $userId, (int) $created['id'], '改名后');
        $this->assertSame('改名后', $renamed['title']);
        $this->assertSame('改名后', $this->sessions->list((int) $userId)[0]['title']);

        $this->assertTrue($this->sessions->delete((int) $userId, (int) $created['id']));
        $this->assertCount(0, $this->sessions->list((int) $userId));
    }

    public function testMessagesAppendAndHistory(): void
    {
        $userId = (int) $this->createUser('b')->id;
        $session = $this->sessions->create($userId);

        $this->sessions->append($userId, (int) $session['id'], 'user', '问题一');
        $this->sessions->append($userId, (int) $session['id'], 'assistant', '回答一', ['system_stats'], [['source' => 'x.md']]);

        $messages = $this->sessions->messages($userId, (int) $session['id']);
        $this->assertCount(2, $messages);
        $this->assertSame('user', $messages[0]['role']);
        $this->assertSame('问题一', $messages[0]['content']);
        $this->assertSame(['system_stats'], $messages[1]['tools_used']);
        $this->assertSame([['source' => 'x.md']], $messages[1]['sources']);

        $history = $this->sessions->historyFor($userId, (int) $session['id']);
        $this->assertSame([
            ['role' => 'user', 'content' => '问题一'],
            ['role' => 'assistant', 'content' => '回答一'],
        ], $history);
    }

    public function testCrossUserAccessIsRejected(): void
    {
        $userA = (int) $this->createUser('a2')->id;
        $userB = (int) $this->createUser('b2')->id;
        $session = $this->sessions->create($userA, 'A 的私密会话');
        $sid = (int) $session['id'];

        $this->assertCount(1, $this->sessions->list($userA));
        $this->assertCount(0, $this->sessions->list($userB));

        foreach ([
            fn () => $this->sessions->messages($userB, $sid),
            fn () => $this->sessions->rename($userB, $sid, '篡改'),
            fn () => $this->sessions->delete($userB, $sid),
            fn () => $this->sessions->append($userB, $sid, 'user', '注入'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('跨用户访问会话应被拒绝');
            } catch (BusinessException $e) {
                $this->assertStringContainsString('会话不存在', $e->getMessage());
            }
        }

        // B 的操作未影响 A 的数据
        $this->assertCount(1, $this->sessions->list($userA));
        $this->assertCount(0, $this->sessions->messages($userA, $sid));
    }

    public function testDeletingSessionRemovesItsMessages(): void
    {
        $userId = (int) $this->createUser('c')->id;
        $session = $this->sessions->create($userId);
        $sid = (int) $session['id'];
        $this->sessions->append($userId, $sid, 'user', '要被删掉的消息');
        $this->assertCount(1, $this->sessions->messages($userId, $sid));

        $this->sessions->delete($userId, $sid);
        $this->assertSame(0, AiChatMessage::query()->where('session_id', $sid)->count());
    }

    private function createUser(string $suffix): User
    {
        return User::query()->create([
            'username' => self::PREFIX . $suffix,
            'password' => password_hash('pass123456', PASSWORD_BCRYPT),
            'nickname' => 'cs-' . $suffix,
            'email' => '',
            'role' => 'user',
            'status' => 1,
        ]);
    }

    private function cleanup(): void
    {
        $userIds = User::query()->where('username', 'like', self::PREFIX . '%')->pluck('id')->all();
        if ($userIds !== []) {
            AiChatMessage::query()->whereIn('user_id', $userIds)->delete();
            AiChatSession::query()->whereIn('user_id', $userIds)->delete();
            User::query()->whereIn('id', $userIds)->delete();
        }
    }
}
