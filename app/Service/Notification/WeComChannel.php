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
use Hyperf\Guzzle\ClientFactory;
use Throwable;

/**
 * 企业微信群机器人渠道：向 Webhook POST markdown 消息。
 * 失败只记日志，不影响业务（与站内信、邮件渠道一致）。
 */
class WeComChannel implements NotificationChannelInterface
{
    public function __construct(
        protected ConfigService $config,
        protected ClientFactory $clientFactory,
        protected StdoutLoggerInterface $logger,
    ) {
    }

    public function name(): string
    {
        return 'wecom';
    }

    public function enabled(): bool
    {
        return $this->config->bool('wecom_enabled', false)
            && $this->config->string('wecom_webhook') !== '';
    }

    public function send(NotificationMessage $message): bool
    {
        $webhook = $this->config->string('wecom_webhook');
        if ($webhook === '') {
            return false;
        }

        try {
            $client = $this->clientFactory->create(['timeout' => 5]);
            $response = $client->post($webhook, [
                'json' => [
                    'msgtype' => 'markdown',
                    'markdown' => ['content' => $this->buildMarkdown($message)],
                ],
            ]);

            $body = (string) $response->getBody();
            $decoded = json_decode($body, true);

            return is_array($decoded) && (int) ($decoded['errcode'] ?? -1) === 0;
        } catch (Throwable $e) {
            $this->logger->warning('[通知] 企业微信推送失败：' . $e->getMessage());

            return false;
        }
    }

    private function buildMarkdown(NotificationMessage $message): string
    {
        $content = $message->content !== '' ? $message->content : '（无内容）';
        $text = sprintf(
            "### %s\n> 级别：%s\n> 类型：%s\n\n%s",
            $message->title,
            $message->level,
            $message->type,
            $content,
        );
        if ($message->link !== '') {
            $text .= "\n\n[查看详情](" . $message->link . ')';
        }

        return mb_substr($text, 0, 4096);
    }
}
