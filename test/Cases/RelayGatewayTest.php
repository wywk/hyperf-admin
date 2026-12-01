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
use Relay\DTO\JsonSchema;
use Relay\DTO\Message;
use Relay\Providers\AnthropicProvider;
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

    public function testAnthropicProviderMapsMessagesProtocolAndOverridesModel(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'msg_123',
                'model' => 'claude-3-5-sonnet-20241022',
                'content' => [['type' => 'text', 'text' => '来自 Claude']],
                'usage' => ['input_tokens' => 4, 'output_tokens' => 6],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $anthropic = new AnthropicProvider(
            'anthropic',
            'sk-ant-key',
            'https://api.anthropic.com/v1',
            new Client(['handler' => $stack]),
        );
        // 用装饰器覆写 model id（Claude 与 OpenAI 的 model id 不同）
        $provider = new ModelOverrideProvider($anthropic, 'claude-3-5-sonnet-20241022');

        $relay = new Relay(maxRetries: 0, retryDelayMs: 0);
        $relay->addProvider($provider);
        $response = $relay->chat(
            ['anthropic'],
            new ChatRequest('gpt-4o-mini', [
                Message::system('你是助手'),
                Message::user('hi'),
            ]),
        );

        self::assertSame('来自 Claude', $response->content);
        self::assertSame('anthropic', $response->provider);
        self::assertSame(10, $response->usage?->totalTokens);

        $sentRequest = $history[0]['request'];
        // Anthropic 协议：x-api-key 认证 + /messages 端点
        self::assertSame('sk-ant-key', $sentRequest->getHeaderLine('x-api-key'));
        self::assertSame('2023-06-01', $sentRequest->getHeaderLine('anthropic-version'));
        self::assertStringEndsWith('/messages', (string) $sentRequest->getUri());
        // system 提示词提到顶层，model 被覆写为 Claude 的值
        $sentBody = json_decode((string) $sentRequest->getBody(), true);
        self::assertSame('claude-3-5-sonnet-20241022', $sentBody['model']);
        self::assertSame('你是助手', $sentBody['system']);
        self::assertSame('user', $sentBody['messages'][0]['role']);
    }

    public function testRetryAndFallbackHooksAreFired(): void
    {
        $events = [];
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
        $relay->addProvider(new OpenAICompatibleProvider('fallback', 'k2', 'https://b.example.com', new Client(['handler' => HandlerStack::create($backup)])));

        $relay->onFallback(function (string $from, ?string $to, $error) use (&$events): void {
            $events[] = ['fallback', $from, $to];
        });

        $response = $relay->chat(['primary', 'fallback'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]));

        self::assertSame('降级成功', $response->content);
        self::assertSame([['fallback', 'primary', 'fallback']], $events, 'primary 失败后应触发一次降级钩子，from=primary/to=fallback');
    }

    public function testModelOverrideProviderPreservesJsonSchema(): void
    {
        // v1.0 的 ChatRequest 新增 jsonSchema；装饰器必须透传，否则结构化输出降级会丢 schema
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['content' => '{"ok":true}']]],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $inner = new OpenAICompatibleProvider('fallback', 'k', 'https://b.example.com', new Client(['handler' => $stack]));
        $provider = new ModelOverrideProvider($inner, 'deepseek-chat');

        $schema = ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']], 'required' => ['ok']];
        $request = new ChatRequest('gpt-4o-mini', [Message::user('hi')], null, null, null, new JsonSchema('resp', $schema));

        $relay = new Relay(maxRetries: 0, retryDelayMs: 0);
        $relay->addProvider($provider);
        $data = $relay->chatJson(['fallback'], $request, $schema);

        self::assertTrue($data['ok']);
        $sentBody = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('json_schema', $sentBody['response_format']['type'] ?? null, '降级到备用模型时仍应携带 json_schema');
        self::assertSame('deepseek-chat', $sentBody['model']);
    }
}
