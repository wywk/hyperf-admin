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

use App\Service\Relay\ModelOverrideProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

/**
 * @internal
 * @coversNothing
 */
class RelayGatewayTest extends TestCase
{
    public function testModelOverrideProviderRewritesModelForFallback(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['content' => '来自备用模型']]],
                'usage' => ['prompt_tokens' => 2, 'completion_tokens' => 3, 'total_tokens' => 5],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $inner = new OpenAICompatibleProvider(
            'fallback',
            'test-key',
            'https://api.example.com/v1',
            new Client(['handler' => $stack]),
        );
        $provider = new ModelOverrideProvider($inner, 'deepseek-chat');

        $relay = new Relay(maxRetries: 0, retryDelayMs: 0);
        $relay->addProvider($provider);
        $response = $relay->chat(
            ['fallback'],
            new ChatRequest('gpt-4o-mini', [Message::user('hi')]),
        );

        self::assertSame('来自备用模型', $response->content);
        self::assertSame('fallback', $response->provider);
        self::assertSame(5, $response->usage?->totalTokens);

        // 关键：请求体里的 model 应为覆写后的备用模型，而非主模型
        $sentBody = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('deepseek-chat', $sentBody['model']);
    }

    public function testFallbackChainSwitchesAfterPrimaryFails(): void
    {
        $primary = new MockHandler([
            new Response(500, [], 'down'),
        ]);
        $backup = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['content' => '降级成功']]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $relay = new Relay(maxRetries: 0, retryDelayMs: 0);
        $relay->addProvider(new OpenAICompatibleProvider('primary', 'k1', 'https://a.example.com', new Client(['handler' => HandlerStack::create($primary)])));
        $relay->addProvider(new ModelOverrideProvider(
            new OpenAICompatibleProvider('fallback', 'k2', 'https://b.example.com', new Client(['handler' => HandlerStack::create($backup)])),
            'deepseek-chat',
        ));

        $response = $relay->chat(['primary', 'fallback'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]));

        self::assertSame('降级成功', $response->content);
        self::assertSame('fallback', $response->provider);
    }
}
