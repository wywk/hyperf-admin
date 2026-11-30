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
use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;
use Throwable;

/**
 * SMTP 邮件渠道：配置全部来自系统配置中心，收件地址由分发器从用户表带入。
 */
class MailChannel implements NotificationChannelInterface
{
    public function __construct(
        protected ConfigService $config,
        protected StdoutLoggerInterface $logger,
    ) {
    }

    public function name(): string
    {
        return 'mail';
    }

    public function enabled(): bool
    {
        if (! $this->config->bool('mail_enabled', false)) {
            return false;
        }

        return $this->config->string('mail_host') !== ''
            && $this->config->string('mail_from') !== '';
    }

    public function send(NotificationMessage $message): bool
    {
        if ($message->email === '' || filter_var($message->email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $mail = new PHPMailer(true);
        try {
            $mail->CharSet = 'UTF-8';
            $mail->isSMTP();
            $mail->Host = $this->config->string('mail_host');
            $mail->Port = $this->config->int('mail_port', 465);
            $secure = $this->config->string('mail_secure', 'ssl');
            $mail->SMTPSecure = match ($secure) {
                'ssl' => PHPMailer::ENCRYPTION_SMTPS,
                'tls' => PHPMailer::ENCRYPTION_STARTTLS,
                default => '',
            };

            $username = $this->config->string('mail_username');
            if ($username !== '') {
                $mail->SMTPAuth = true;
                $mail->Username = $username;
                $mail->Password = $this->config->string('mail_password');
            }

            $mail->setFrom(
                $this->config->string('mail_from'),
                $this->config->string('mail_from_name', 'Hyperf Admin'),
            );
            $mail->addAddress($message->email);
            $mail->isHTML(true);
            $mail->Subject = $message->title;
            $mail->Body = $this->buildBody($message);

            $mail->send();

            return true;
        } catch (MailException|Throwable $e) {
            $this->logger->warning('[通知] 邮件发送失败：' . $e->getMessage());

            return false;
        }
    }

    private function buildBody(NotificationMessage $message): string
    {
        $level = htmlspecialchars($message->level, ENT_QUOTES, 'UTF-8');
        $title = htmlspecialchars($message->title, ENT_QUOTES, 'UTF-8');
        $content = nl2br(htmlspecialchars($message->content, ENT_QUOTES, 'UTF-8'));
        $link = $message->link !== ''
            ? '<p><a href="' . htmlspecialchars($message->link, ENT_QUOTES, 'UTF-8') . '">查看详情</a></p>'
            : '';

        return sprintf(
            '<div style="font-family:sans-serif;line-height:1.6"><p>级别：%s</p><h3>%s</h3><div>%s</div>%s<hr><p style="color:#999;font-size:12px">此邮件由 Hyperf Admin 自动发送，请勿直接回复。</p></div>',
            $level,
            $title,
            $content,
            $link,
        );
    }
}
