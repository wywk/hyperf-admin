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

namespace App\Service\Notification;

/**
 * 通知消息的统一值对象，供各渠道消费。
 */
final class NotificationMessage
{
    public function __construct(
        public readonly int $userId,
        public readonly string $title,
        public readonly string $content,
        public readonly string $type,
        public readonly string $level,
        public readonly string $link,
        public readonly string $email = '',
    ) {
    }
}
