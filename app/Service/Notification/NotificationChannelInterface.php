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
 * 通知渠道契约：每个渠道自行判断是否启用，发送失败返回 false（由分发器记日志）。
 */
interface NotificationChannelInterface
{
    public function name(): string;

    public function enabled(): bool;

    public function send(NotificationMessage $message): bool;
}
