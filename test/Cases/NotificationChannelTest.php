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

namespace HyperfTest\Cases;

use App\Model\Config;
use App\Service\ConfigService;
use App\Service\Notification\MailChannel;
use App\Service\Notification\NotificationChannelInterface;
use App\Service\Notification\NotificationDispatcher;
use App\Service\Notification\NotificationMessage;
use App\Service\Notification\WeComChannel;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Testing\TestCase;

/**
 * @internal
 * @coversNothing
 */
class NotificationChannelTest extends TestCase
{
    private ConfigService $config;

    private NotificationDispatcher $dispatcher;

    private array $original = [];

    protected function setUp(): void
    {
        parent::setUp();
        $container = ApplicationContext::getContainer();
        $this->config = $container->get(ConfigService::class);
        $this->dispatcher = $container->get(NotificationDispatcher::class);

        // 备份将修改的配置，tearDown 还原，避免污染其它测试
        foreach (['external_types', 'mail_enabled', 'wecom_enabled'] as $key) {
            $this->original[$key] = $this->config->get($key);
        }
    }

    protected function tearDown(): void
    {
        $items = [];
        foreach ($this->original as $key => $value) {
            /** @var null|Config $row */
            $row = Config::query()->where('key', $key)->first();
            if ($row !== null) {
                $items[$key] = is_array($value) ? $value : (string) ($value ?? '');
            }
        }
        if ($items !== []) {
            $this->config->setMany($items);
        }
        parent::tearDown();
    }

    public function testShouldDispatchRespectsExternalTypes(): void
    {
        $this->config->setMany(['external_types' => ['crontab', 'security']]);

        $this->assertTrue($this->dispatcher->shouldDispatch('crontab'));
        $this->assertTrue($this->dispatcher->shouldDispatch('security'));
        $this->assertFalse($this->dispatcher->shouldDispatch('system'));
        $this->assertFalse($this->dispatcher->shouldDispatch('account'));
    }

    public function testChannelEnabledRequiresConfig(): void
    {
        $container = ApplicationContext::getContainer();
        /** @var MailChannel $mail */
        $mail = $container->get(MailChannel::class);
        /** @var WeComChannel $wecom */
        $wecom = $container->get(WeComChannel::class);

        $this->config->setMany([
            'mail_enabled' => false,
            'wecom_enabled' => false,
        ]);
        $this->assertFalse($mail->enabled());
        $this->assertFalse($wecom->enabled());

        $this->config->setMany([
            'mail_enabled' => true,
            'mail_host' => 'smtp.example.com',
            'mail_from' => 'noreply@example.com',
            'wecom_enabled' => true,
            'wecom_webhook' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=test',
        ]);
        $this->assertTrue($mail->enabled());
        $this->assertTrue($wecom->enabled());
    }

    public function testDispatcherRoutesOnlyToMatchingChannels(): void
    {
        $this->config->setMany(['external_types' => ['crontab']]);

        $mailSpy = $this->channelSpy('mail', true);
        $wecomSpy = $this->channelSpy('wecom', true);
        $dispatcher = new NotificationDispatcher($this->config, ApplicationContext::getContainer()->get(StdoutLoggerInterface::class));
        $dispatcher->addChannel($mailSpy);
        $dispatcher->addChannel($wecomSpy);

        $message = $this->message('crontab');

        // 按用户分发只走非群渠道（mail），群渠道（wecom）交给 dispatchGroup
        $dispatcher->dispatchToUser($message);
        $this->assertSame(1, $mailSpy->calls);
        $this->assertSame(0, $wecomSpy->calls);

        // 群分发只走 wecom
        $dispatcher->dispatchGroup($message);
        $this->assertSame(1, $wecomSpy->calls);

        // 不在 external_types 的类型完全不分发
        $dispatcher->dispatchToUser($this->message('system'));
        $dispatcher->dispatchGroup($this->message('system'));
        $this->assertSame(1, $mailSpy->calls, 'system 类型不应触发邮件');
        $this->assertSame(1, $wecomSpy->calls, 'system 类型不应触发企微');
    }

    public function testDisabledChannelIsSkipped(): void
    {
        $this->config->setMany(['external_types' => ['crontab']]);

        $mailSpy = $this->channelSpy('mail', false);
        $dispatcher = new NotificationDispatcher($this->config, ApplicationContext::getContainer()->get(StdoutLoggerInterface::class));
        $dispatcher->addChannel($mailSpy);

        $dispatcher->dispatchToUser($this->message('crontab'));
        $this->assertSame(0, $mailSpy->calls, '关闭的渠道不应发送');
    }

    private function message(string $type): NotificationMessage
    {
        return new NotificationMessage(1, '测试标题', '测试内容', $type, 'warning', '/workflow', 'user@example.com');
    }

    private function channelSpy(string $name, bool $enabled): NotificationChannelInterface
    {
        return new class($name, $enabled) implements NotificationChannelInterface {
            public int $calls = 0;

            public function __construct(private string $name, private bool $enabled)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function enabled(): bool
            {
                return $this->enabled;
            }

            public function send(NotificationMessage $message): bool
            {
                ++$this->calls;

                return true;
            }
        };
    }
}
