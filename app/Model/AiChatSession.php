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
 * AI 助手会话：一个用户可拥有多条对话，消息归属其中。
 */
class AiChatSession extends Model
{
    protected ?string $table = 'ai_chat_sessions';

    protected array $fillable = [
        'user_id',
        'title',
        'last_active_at',
    ];

    protected array $casts = [
        'id' => 'integer',
        'user_id' => 'integer',
        'last_active_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
