<?php

declare(strict_types=1);

namespace App\Model;

class Workflow extends Model
{
    protected ?string $table = 'workflows';

    protected array $fillable = ['name', 'code', 'description', 'schema', 'status', 'created_by'];

    protected array $casts = ['id' => 'integer', 'schema' => 'array', 'status' => 'integer', 'created_by' => 'integer'];
}
