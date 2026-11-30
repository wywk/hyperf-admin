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

namespace App\Service\Social;

/**
 * 第三方登录成功后拿到的标准化用户身份。
 */
class SocialUser
{
    public function __construct(
        public readonly string $provider,
        public readonly string $openid,
        public readonly string $nickname = '',
        public readonly string $email = '',
        public readonly string $avatar = '',
    ) {
    }
}
