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
        // WebAuthn 通行密钥：一个用户可绑定多台设备/多个密钥
        Schema::create('webauthn_credentials', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->index();
            $table->string('credential_id', 512)->comment('凭证 ID（base64url），查找凭据用');
            $table->string('public_key', 1024)->comment('COSE 公钥（base64url 编码的原始 CBOR）');
            $table->unsignedBigInteger('sign_count')->default(0)->comment('签名计数器，认证时须单调递增');
            $table->string('device_name', 64)->default('通行密钥')->comment('用户可读的设备名');
            $table->string('transport', 64)->default('')->comment('内部/USB/NFC/蓝牙等传输方式');
            $table->dateTime('last_used_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'credential_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webauthn_credentials');
    }
};
