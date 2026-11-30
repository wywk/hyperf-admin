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
        // 开放平台 API Key：secret 只存哈希，签发时展示一次
        Schema::create('api_keys', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 64)->comment('用途名称');
            $table->string('key_id', 64)->unique()->comment('公开的 Key 标识 ak_xxx');
            $table->string('secret_cipher', 512)->comment('Secret 的 AES-256-GCM 密文（可解密用于 HMAC 验签）');
            $table->json('scopes')->comment('授权范围 users.read / notifications.push ...');
            $table->tinyInteger('status')->default(1)->comment('1 启用 0 停用');
            $table->dateTime('expires_at')->nullable()->comment('过期时间，null 永不过期');
            $table->dateTime('last_used_at')->nullable();
            $table->string('last_ip', 45)->default('');
            $table->unsignedBigInteger('creator_id')->default(0);
            $table->timestamps();
        });

        // 开放接口调用审计：每次 API Key 调用都落一条
        Schema::create('open_api_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('api_key_id')->index();
            $table->string('key_name', 64)->default('');
            $table->string('method', 10);
            $table->string('path', 255);
            $table->string('ip', 45)->default('');
            $table->unsignedInteger('status_code')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('error', 255)->default('');
            $table->dateTime('created_at');
            $table->index(['api_key_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_api_logs');
        Schema::dropIfExists('api_keys');
    }
};
