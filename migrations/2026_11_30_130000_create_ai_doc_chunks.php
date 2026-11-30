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
        // 文档向量切片：embedding 以 JSON 数组存储，检索时在 PHP 内做余弦相似度
        Schema::create('ai_doc_chunks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('source', 255)->comment('来源文档相对路径');
            $table->string('heading', 255)->default('')->comment('切片所属标题');
            $table->text('content')->comment('切片正文');
            $table->longText('embedding')->comment('向量 JSON 数组');
            $table->string('model', 64)->default('')->comment('生成该向量的模型');
            $table->string('hash', 32)->comment('切片内容 hash，用于增量更新');
            $table->dateTime('indexed_at');
            $table->timestamps();
            $table->index(['source', 'hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_doc_chunks');
    }
};
