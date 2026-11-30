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

use Hyperf\DbConnection\Model\Model;

/**
 * 开放接口调用审计日志。
 *
 * @property int $id
 * @property int $api_key_id
 * @property string $key_name
 * @property string $method
 * @property string $path
 * @property string $ip
 * @property int $status_code
 * @property int $duration_ms
 * @property string $error
 * @property string $created_at
 */
class OpenApiLog extends Model
{
    // 审计表只有 created_at，不维护 updated_at
    public bool $timestamps = false;

    protected ?string $table = 'open_api_logs';

    protected array $fillable = [
        'api_key_id',
        'key_name',
        'method',
        'path',
        'ip',
        'status_code',
        'duration_ms',
        'error',
        'created_at',
    ];

    protected array $casts = [
        'id' => 'integer',
        'api_key_id' => 'integer',
        'status_code' => 'integer',
        'duration_ms' => 'integer',
    ];
}
