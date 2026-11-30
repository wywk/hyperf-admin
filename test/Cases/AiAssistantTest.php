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

use App\Exception\BusinessException;
use App\Service\AiService;
use Hyperf\Context\ApplicationContext;
use Hyperf\Testing\TestCase;

/**
 * @internal
 * @coversNothing
 */
class AiAssistantTest extends TestCase
{
    private AiService $ai;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ai = ApplicationContext::getContainer()->get(AiService::class);
    }

    public function testBootstrapNeverExposesApiKey(): void
    {
        $boot = $this->ai->bootstrap();
        $this->assertArrayHasKey('enabled', $boot);
        $this->assertArrayHasKey('model', $boot);
        $this->assertArrayHasKey('greeting', $boot);
        $json = (string) json_encode($boot);
        $this->assertStringNotContainsString('api_key', $json);
        $this->assertStringNotContainsString('sk-', $json);
    }

    public function testChatRejectedWhenNotConfigured(): void
    {
        // 测试环境默认未配置 API Key，应给出明确提示且不发起外部请求
        if ($this->ai->isEnabled()) {
            $this->markTestSkipped('测试环境已配置 AI，跳过未启用分支');
        }
        try {
            $this->ai->chat([['role' => 'user', 'content' => '你好']]);
            $this->fail('未启用时应拒绝对话');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('未启用', $e->getMessage());
        }
    }
}
