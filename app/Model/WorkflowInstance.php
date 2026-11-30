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

class WorkflowInstance extends Model
{
    public const STATUS_PENDING = 0;

    public const STATUS_APPROVED = 1;

    public const STATUS_REJECTED = 2;

    public const STATUS_WITHDRAWN = 3;

    protected ?string $table = 'workflow_instances';

    protected array $fillable = ['workflow_id', 'workflow_name', 'workflow_code', 'applicant_id', 'applicant_name', 'data', 'status', 'current_step', 'finished_at'];

    protected array $casts = ['id' => 'integer', 'workflow_id' => 'integer', 'applicant_id' => 'integer', 'data' => 'array', 'status' => 'integer', 'current_step' => 'integer', 'finished_at' => 'datetime'];
}
