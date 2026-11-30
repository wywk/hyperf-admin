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

use App\Service\ConfigService;
use Hyperf\Contract\StdoutLoggerInterface;
use Throwable;

/**
 * 外部通知渠道分发器。
 *
 * 只负责「是否转发 + 转发到哪些渠道」，具体发送由各渠道实现。
 * 所有渠道失败都只记日志，绝不抛异常影响业务主流程。
 */
class NotificationDispatcher
{
    /** @var array<string, NotificationChannelInterface> */
    private array $channels = [];

    public function __construct(
        protected ConfigService $config,
        protected StdoutLoggerInterface $logger,
    ) {
    }

    public function addChannel(NotificationChannelInterface $channel): void
    {
        $this->channels[$channel->name()] = $channel;
    }

    /** 该类型是否允许转发到外部渠道 */
    public function shouldDispatch(string $type): bool
    {
        /** @var array<int, string> $types */
        $types = $this->config->get('external_types', ['crontab', 'security']);
        if (! is_array($types)) {
            return false;
        }

        return in_array($type, $types, true);
    }

    /**
     * 发送给单个用户（邮件渠道用得到收件人邮箱）。
     */
    public function dispatchToUser(NotificationMessage $message): void
    {
        if (! $this->shouldDispatch($message->type)) {
            return;
        }
        foreach ($this->channels as $channel) {
            if (! $channel->enabled()) {
                continue;
            }
            // 群机器人不需要按用户重复发送，交给 dispatchGroup
            if ($channel->name() === 'wecom') {
                continue;
            }
            $this->safeSend($channel, $message);
        }
    }

    /**
     * 群发一次（企业微信机器人等群渠道），按通知内容发一条即可。
     */
    public function dispatchGroup(NotificationMessage $message): void
    {
        if (! $this->shouldDispatch($message->type)) {
            return;
        }
        foreach ($this->channels as $channel) {
            if ($channel->name() !== 'wecom' || ! $channel->enabled()) {
                continue;
            }
            $this->safeSend($channel, $message);
        }
    }

    private function safeSend(NotificationChannelInterface $channel, NotificationMessage $message): void
    {
        try {
            $channel->send($message);
        } catch (Throwable $e) {
            $this->logger->warning(sprintf('[通知] 渠道 %s 发送异常：%s', $channel->name(), $e->getMessage()));
        }
    }
}
