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
use Hyperf\Database\Migrations\Migration;
use Hyperf\Database\Schema\Blueprint;
use Hyperf\Database\Schema\Schema;

return new class extends Migration {
    public function up(): void
    {
        // AI 助手消息：归属会话，role=user|assistant，附带工具与来源元数据
        Schema::create('ai_chat_messages', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('session_id')->comment('所属会话 id');
            $table->unsignedBigInteger('user_id')->comment('所属用户 id（冗余，便于隔离与清理）');
            $table->string('role', 16)->comment('user 或 assistant');
            $table->text('content')->comment('消息正文');
            $table->text('tools_used')->nullable()->comment('使用的工具名 JSON 数组');
            $table->text('sources')->nullable()->comment('RAG 引用来源 JSON 数组');
            $table->dateTime('created_at');
            $table->index(['session_id', 'id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_chat_messages');
    }
};
