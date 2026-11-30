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

/**
 * WebAuthn 通行密钥凭证。
 *
 * @property int $id
 * @property int $user_id
 * @property string $credential_id
 * @property string $public_key
 * @property int $sign_count
 * @property string $device_name
 */
class WebAuthnCredential extends Model
{
    protected ?string $table = 'webauthn_credentials';

    protected array $fillable = ['user_id', 'credential_id', 'public_key', 'sign_count', 'device_name', 'transport', 'last_used_at'];

    protected array $casts = [
        'id' => 'integer',
        'user_id' => 'integer',
        'sign_count' => 'integer',
    ];
}
