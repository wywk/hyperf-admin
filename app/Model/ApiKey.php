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
 * 开放平台 API Key：secret 以 AES-256-GCM 密文落库，签发时明文仅展示一次。
 *
 * @property int $id
 * @property string $name
 * @property string $key_id
 * @property string $secret_cipher
 * @property array $scopes
 * @property int $status
 * @property null|string $expires_at
 * @property null|string $last_used_at
 * @property string $last_ip
 * @property int $creator_id
 * @property string $created_at
 * @property string $updated_at
 */
class ApiKey extends Model
{
    public const STATUS_ENABLED = 1;

    public const STATUS_DISABLED = 0;

    public const SCOPE_USERS_READ = 'users.read';

    public const SCOPE_DEPARTMENTS_READ = 'departments.read';

    public const SCOPE_ROLES_READ = 'roles.read';

    public const SCOPE_DICTS_READ = 'dicts.read';

    public const SCOPE_NOTIFICATIONS_PUSH = 'notifications.push';

    protected ?string $table = 'api_keys';

    protected array $fillable = [
        'name',
        'key_id',
        'secret_cipher',
        'scopes',
        'status',
        'expires_at',
        'creator_id',
    ];

    protected array $casts = [
        'id' => 'integer',
        'scopes' => 'json',
        'status' => 'integer',
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
        'creator_id' => 'integer',
    ];
}
