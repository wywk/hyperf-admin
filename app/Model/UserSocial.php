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
 * 第三方登录绑定关系：provider + openid 唯一对应一个本地账号。
 *
 * @property int $id
 * @property int $user_id
 * @property string $provider
 * @property string $openid
 * @property string $nickname
 * @property string $email
 * @property string $avatar
 * @property string $created_at
 * @property string $updated_at
 */
class UserSocial extends Model
{
    public const PROVIDER_GITHUB = 'github';

    public const PROVIDER_WECOM = 'wecom';

    public const PROVIDER_LDAP = 'ldap';

    protected ?string $table = 'user_socials';

    protected array $fillable = [
        'user_id',
        'provider',
        'openid',
        'nickname',
        'email',
        'avatar',
    ];

    protected array $casts = [
        'id' => 'integer',
        'user_id' => 'integer',
    ];
}
