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

class Workflow extends Model
{
    protected ?string $table = 'workflows';

    protected array $fillable = ['name', 'code', 'description', 'schema', 'status', 'created_by'];

    protected array $casts = ['id' => 'integer', 'schema' => 'array', 'status' => 'integer', 'created_by' => 'integer'];
}
