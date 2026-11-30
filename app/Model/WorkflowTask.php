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

class WorkflowTask extends Model
{
    public const STATUS_PENDING = 0;

    public const STATUS_APPROVED = 1;

    public const STATUS_REJECTED = 2;

    public const STATUS_CANCELLED = 3;

    protected ?string $table = 'workflow_tasks';

    protected array $fillable = ['instance_id', 'step', 'approver_id', 'approver_name', 'status', 'comment', 'handled_at'];

    protected array $casts = ['id' => 'integer', 'instance_id' => 'integer', 'step' => 'integer', 'approver_id' => 'integer', 'status' => 'integer', 'handled_at' => 'datetime'];
}
