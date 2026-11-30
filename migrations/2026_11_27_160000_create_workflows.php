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
        Schema::create('workflows', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 100);
            $table->string('code', 64)->unique();
            $table->string('description', 255)->default('');
            $table->json('schema');
            $table->tinyInteger('status')->default(1);
            $table->unsignedBigInteger('created_by')->default(0);
            $table->timestamps();
        });

        Schema::create('workflow_instances', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('workflow_id');
            $table->string('workflow_name', 100);
            $table->string('workflow_code', 64);
            $table->unsignedBigInteger('applicant_id');
            $table->string('applicant_name', 64);
            $table->json('data');
            $table->tinyInteger('status')->default(0)->comment('0 pending,1 approved,2 rejected,3 withdrawn');
            $table->unsignedInteger('current_step')->default(0);
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();
            $table->index(['applicant_id', 'status']);
            $table->index(['workflow_id', 'created_at']);
        });

        Schema::create('workflow_tasks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('instance_id');
            $table->unsignedInteger('step');
            $table->unsignedBigInteger('approver_id');
            $table->string('approver_name', 64);
            $table->tinyInteger('status')->default(0)->comment('0 pending,1 approved,2 rejected,3 cancelled');
            $table->string('comment', 500)->default('');
            $table->dateTime('handled_at')->nullable();
            $table->timestamps();
            $table->index(['approver_id', 'status']);
            $table->index(['instance_id', 'step']);
        });

        Schema::create('workflow_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('instance_id');
            $table->unsignedBigInteger('user_id');
            $table->string('user_name', 64);
            $table->string('action', 20);
            $table->string('comment', 500)->default('');
            $table->dateTime('created_at');
            $table->index(['instance_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_logs');
        Schema::dropIfExists('workflow_tasks');
        Schema::dropIfExists('workflow_instances');
        Schema::dropIfExists('workflows');
    }
};
