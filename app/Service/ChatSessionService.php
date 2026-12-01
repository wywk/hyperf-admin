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

use App\Common\ApiCode;
use App\Exception\BusinessException;
use App\Model\AiChatMessage;
use App\Model\AiChatSession;

/**
 * AI 助手会话持久化：所有读写都按 user_id 隔离，避免跨用户串数据。
 */
class ChatSessionService
{
    public const MAX_HISTORY = 20;

    /** 会话列表，按最近活跃时间倒序。 */
    public function list(int $userId): array
    {
        $rows = AiChatSession::query()
            ->where('user_id', $userId)
            ->orderByDesc('last_active_at')
            ->limit(100)
            ->get();

        return $rows->map(static fn (AiChatSession $s): array => [
            'id' => (int) $s->id,
            'title' => (string) $s->title,
            'last_active_at' => $s->last_active_at?->toDateTimeString() ?? '',
            'created_at' => $s->created_at?->toDateTimeString() ?? '',
        ])->all();
    }

    /** 新建会话。 */
    public function create(int $userId, string $title = '新对话'): array
    {
        $title = mb_substr(trim($title) ?: '新对话', 0, 120);
        $now = date('Y-m-d H:i:s');
        $session = AiChatSession::query()->create([
            'user_id' => $userId,
            'title' => $title,
            'last_active_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'id' => (int) $session->id,
            'title' => (string) $session->title,
            'last_active_at' => $now,
            'created_at' => $now,
        ];
    }

    /** 重命名会话（仅本人可操作）。 */
    public function rename(int $userId, int $sessionId, string $title): array
    {
        $session = $this->findOwned($userId, $sessionId);
        $title = mb_substr(trim($title), 0, 120);
        if ($title === '') {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '会话标题不能为空');
        }
        $session->title = $title;
        $session->save();

        return [
            'id' => (int) $session->id,
            'title' => $title,
            'last_active_at' => $session->last_active_at?->toDateTimeString() ?? '',
            'created_at' => $session->created_at?->toDateTimeString() ?? '',
        ];
    }

    /** 删除会话及其全部消息（仅本人可操作）。 */
    public function delete(int $userId, int $sessionId): bool
    {
        $session = $this->findOwned($userId, $sessionId);
        AiChatMessage::query()->where('session_id', $session->id)->where('user_id', $userId)->delete();

        return (bool) $session->delete();
    }

    /** 读取某会话的全部消息（仅本人可访问）。 */
    public function messages(int $userId, int $sessionId): array
    {
        $session = $this->findOwned($userId, $sessionId);
        $rows = AiChatMessage::query()
            ->where('session_id', $session->id)
            ->where('user_id', $userId)
            ->orderBy('id')
            ->get();

        return $rows->map(static fn (AiChatMessage $m): array => [
            'id' => (int) $m->id,
            'role' => (string) $m->role,
            'content' => (string) $m->content,
            'tools_used' => self::decodeList($m->tools_used),
            'sources' => self::decodeList($m->sources),
            'created_at' => $m->created_at?->toDateTimeString() ?? '',
        ])->all();
    }

    /** 取某会话最近的对话上下文，供下一轮 chat 使用。 */
    public function historyFor(int $userId, int $sessionId, int $limit = self::MAX_HISTORY): array
    {
        $session = $this->findOwned($userId, $sessionId);
        $rows = AiChatMessage::query()
            ->where('session_id', $session->id)
            ->where('user_id', $userId)
            ->whereIn('role', ['user', 'assistant'])
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 100)))
            ->get()
            ->reverse()
            ->all();

        $history = [];
        foreach ($rows as $m) {
            /* @var AiChatMessage $m */
            $history[] = ['role' => (string) $m->role, 'content' => (string) $m->content];
        }

        return $history;
    }

    /** 追加一条消息并刷新会话活跃时间。 */
    public function append(
        int $userId,
        int $sessionId,
        string $role,
        string $content,
        array $tools = [],
        array $sources = []
    ): array {
        $session = $this->findOwned($userId, $sessionId);
        $now = date('Y-m-d H:i:s');
        $message = AiChatMessage::query()->create([
            'session_id' => (int) $session->id,
            'user_id' => $userId,
            'role' => $role,
            'content' => mb_substr($content, 0, 8000),
            'tools_used' => $tools ? json_encode($tools, JSON_UNESCAPED_UNICODE) : null,
            'sources' => $sources ? json_encode($sources, JSON_UNESCAPED_UNICODE) : null,
            'created_at' => $now,
        ]);

        $session->last_active_at = $now;
        $session->save();

        return [
            'id' => (int) $message->id,
            'role' => $role,
            'content' => (string) $message->content,
            'tools_used' => $tools,
            'sources' => $sources,
            'created_at' => $now,
        ];
    }

    /** 校验会话归属，归属不符按「不存在」处理，不泄露他人会话。 */
    private function findOwned(int $userId, int $sessionId): AiChatSession
    {
        /** @var null|AiChatSession $session */
        $session = AiChatSession::query()
            ->where('id', $sessionId)
            ->where('user_id', $userId)
            ->first();
        if (! $session) {
            throw new BusinessException(ApiCode::NOT_FOUND, '会话不存在');
        }

        return $session;
    }

    private static function decodeList(mixed $value): array
    {
        if (! is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
