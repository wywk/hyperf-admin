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

namespace App\Model;

/**
 * AI 助手消息：表中只有 created_at，写入时手动维护。
 */
class AiChatMessage extends Model
{
    public bool $timestamps = false;

    protected ?string $table = 'ai_chat_messages';

    protected array $fillable = [
        'session_id',
        'user_id',
        'role',
        'content',
        'tools_used',
        'sources',
        'created_at',
    ];

    protected array $casts = [
        'id' => 'integer',
        'session_id' => 'integer',
        'user_id' => 'integer',
        'created_at' => 'datetime',
    ];
}
