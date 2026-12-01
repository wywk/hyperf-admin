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

    public function testChatJsonValidatesAndDecodesStructuredOutput(): void
    {
        $module = json_encode([
            'module' => 'mall_goods',
            'title' => '商品管理',
            'fields' => [['name' => 'name', 'label' => '名称', 'form_type' => 'input']],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'gpt-4o-mini',
                'choices' => [['message' => ['content' => $module]]],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $relay = new Relay(maxRetries: 0, retryDelayMs: 0);
        $relay->addProvider(new OpenAICompatibleProvider('primary', 'k', 'https://a.example.com', new Client(['handler' => $stack])));

        $schema = [
            'type' => 'object',
            'properties' => [
                'module' => ['type' => 'string'],
                'title' => ['type' => 'string'],
                'fields' => ['type' => 'array', 'items' => ['type' => 'object']],
            ],
            'required' => ['module', 'title', 'fields'],
        ];
        $data = $relay->chatJson(['primary'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]), $schema);

        self::assertSame('mall_goods', $data['module']);
        self::assertCount(1, $data['fields']);

        // 关键：请求体应带 response_format: json_schema
        $sentBody = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('json_schema', $sentBody['response_format']['type'] ?? null);
    }

    public function testChatJsonRetriesOnInvalidJson(): void
    {
        $mock = new MockHandler([
            // 第一次：坏 JSON，应触发重试
            new Response(200, [], json_encode([
                'model' => 'gpt-4o-mini',
                'choices' => [['message' => ['content' => '这不是 JSON']]],
            ], JSON_THROW_ON_ERROR)),
            // 第二次：合法 JSON
            new Response(200, [], json_encode([
                'model' => 'gpt-4o-mini',
                'choices' => [['message' => ['content' => '{"ok":true,"n":3}']]],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $relay = new Relay(maxRetries: 1, retryDelayMs: 0);
        $relay->addProvider(new OpenAICompatibleProvider('primary', 'k', 'https://a.example.com', new Client(['handler' => HandlerStack::create($mock)])));

        $schema = [
            'type' => 'object',
            'properties' => ['ok' => ['type' => 'boolean'], 'n' => ['type' => 'integer']],
            'required' => ['ok', 'n'],
        ];
        $data = $relay->chatJson(['primary'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]), $schema);

        self::assertTrue($data['ok']);
        self::assertSame(3, $data['n']);
        self::assertSame(0, $mock->count(), '两次响应都应被消费，证明坏 JSON 触发了重试');
    }
}
