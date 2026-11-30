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
        // 第三方登录绑定关系：一个第三方身份只能绑定一个本地账号
        Schema::create('user_socials', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->index();
            $table->string('provider', 32)->comment('github / wecom / ldap ...');
            $table->string('openid', 128)->comment('第三方唯一标识');
            $table->string('nickname', 64)->default('');
            $table->string('email', 128)->default('');
            $table->string('avatar', 255)->default('');
            $table->timestamps();
            $table->unique(['provider', 'openid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_socials');
    }
};
