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

namespace App\Service;

use App\Service\Relay\ModelOverrideProvider;
use GuzzleHttp\Client;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Guzzle\ClientFactory;
use Relay\Agent\AgentRunner;
use Relay\Context\MessageWindow;
use Relay\Contracts\RetryStrategy;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\Middleware\RedactionMiddleware;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\Retry\ExponentialRetryStrategy;
use stdClass;
use Throwable;

/**
 * LLM 网关：基于 relay-php/relay v1.5，为「纯文本 / 工具调用 / 结构化输出」提供统一入口。
 *
 * 设计要点：
 * - 纯文本 chat + 工具调用 chatWithTools：都经 relay 重试、降级链、结构化日志、
 *   可选熔断与 token 统计；relay v1.1 起 ChatResponse 保留 tool_calls，内置工具不再走手写 Guzzle。
 * - 结构化输出 chatJson：通过 response_format: json_schema 约束模型按 schema 输出，
 *   客户端校验，坏 JSON / 校验失败会重试降级。供 AiCodegenService 的字段规划使用。
 * - /embeddings 由 AiRagService 独立处理，relay 不支持该接口。
 * - API Key 只在服务端从配置中心读取，绝不下发前端。
 * - 降级链（relay v1.0 起支持跨协议混排）：primary(OpenAI 兼容) → fallback(OpenAI 兼容)
 *   → anthropic(Claude Messages 协议)，各通道按需启用；不同厂商 model id 由装饰器转换。
 * - 可观测性：注册 onRetry/onFallback 钩子，把重试与降级事件写入 StdoutLogger。
 * - 可靠性：可选指数退避重试策略、RedactionMiddleware 脱敏、MessageWindow 上下文裁剪。
 */
class RelayGatewayService
{
    protected Client $http;

    public function __construct(
        protected ConfigService $config,
        protected StdoutLoggerInterface $logger,
        ClientFactory $clientFactory,
    ) {
        $this->http = $clientFactory->create(['timeout' => 60]);
    }

    /**
     * 网关模式是否可用：AI 助手已启用且主模型 key/base_url 齐全。
     */
    public function isConfigured(): bool
    {
        return $this->config->bool('ai_enabled', false)
            && $this->config->string('ai_api_key') !== ''
            && $this->config->string('ai_base_url') !== '';
    }

    /**
     * 主模型 + 备用模型是否都已配置（供降级链使用）。
     */
    public function hasFallback(): bool
    {
        return $this->config->string('ai_fallback_api_key') !== ''
            && $this->config->string('ai_fallback_base_url') !== ''
            && $this->config->string('ai_fallback_model') !== '';
    }

    /**
     * Anthropic（Claude）通道是否已配置（第三备用，跨协议降级）。
     */
    public function hasAnthropic(): bool
    {
        return $this->config->string('ai_anthropic_api_key') !== ''
            && $this->config->string('ai_anthropic_base_url') !== ''
            && $this->config->string('ai_anthropic_model') !== '';
    }

    /**
     * 降级链是否包含除主模型以外的通道（供前端展示「降级就绪」标记）。
     */
    public function hasBackup(): bool
    {
        return $this->hasFallback() || $this->hasAnthropic();
    }

    /**
     * @param array<int, array{role: string, content: string}> $messages
     * @return array{content: string, model: string, provider: string, usage: null|array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     */
    public function chat(array $messages): array
    {
        $request = $this->makeRequest($messages);
        $response = $this->buildRelay()->chat($this->chain(), $request);

        return $this->formatResponse($response);
    }

    /**
     * 工具调用（relay v1.1 function calling）：把工具定义交给 relay 序列化，
     * 返回模型给出的 ToolCall 意图列表，由调用方执行工具并回灌结果。
     *
     * @param array<int, array{role: string, content: string, tool_call_id?: string, tool_calls?: array}> $messages
     * @param array<int, array{name: string, description: string, parameters: array}> $tools 简单工具定义（name/description/parameters）
     * @return array{content: string, model: string, provider: string, usage: null|array, tool_calls: array<int, array{id: string, name: string, arguments: string}>}
     */
    public function chatWithTools(array $messages, array $tools): array
    {
        $request = $this->makeRequest($messages);

        // 把简单工具定义转成 relay 的 Tool DTO（协议差异由 relay 处理）
        $toolDtos = [];
        foreach ($tools as $tool) {
            if (! is_array($tool) || ($tool['name'] ?? '') === '') {
                continue;
            }
            $toolDtos[] = new Tool(
                (string) $tool['name'],
                (string) ($tool['description'] ?? ''),
                $this->normalizeParameters($tool['parameters'] ?? null),
            );
        }

        // 基于已裁剪的 messages 构造带工具的 request（makeRequest 已做 toDtoMessages + trimContext）
        // tools 为空时传 null（不携带 tools/toolChoice 字段），等价于纯文本对话
        $request = new ChatRequest(
            model: $request->model,
            messages: $request->messages,
            temperature: $request->temperature,
            maxTokens: $request->maxTokens,
            extra: $request->extra,
            jsonSchema: $request->jsonSchema,
            tools: $toolDtos === [] ? null : $toolDtos,
            toolChoice: $toolDtos === [] ? null : 'auto',
        );

        $response = $this->buildRelay()->chat($this->chain(), $request);

        $result = $this->formatResponse($response);
        $result['tool_calls'] = [];
        foreach ($response->toolCalls as $call) {
            $result['tool_calls'][] = [
                'id' => $call->id,
                'name' => $call->name,
                'arguments' => $call->arguments,
            ];
        }
        return $result;
    }

    /**
     * 构造 AgentRunner（relay v1.12 工具循环）：复用网关的 Relay 实例与降级链，
     * 由调用方注册工具后 run()。每轮 relay->chat 自动继承重试/降级/熔断/钩子。
     *
     * @param array<string, mixed> $options max_turns / max_repeats / throw_on_stop / system / temperature / on_turn
     */
    public function agentRunner(array $options = []): AgentRunner
    {
        return new AgentRunner(
            $this->buildRelay(),
            $this->chain(),
            $this->config->string('ai_model', 'gpt-4o-mini'),
            null,
            $options
        );
    }

    /**
     * 把简单工具定义（name/description/parameters）转成 relay Tool DTO，
     * 供 AgentRunner::register() 使用。协议差异（空参数 schema）由网关处理。
     *
     * @param array{name: string, description?: string, parameters?: mixed} $definition
     */
    public function makeTool(array $definition): Tool
    {
        return new Tool(
            (string) $definition['name'],
            (string) ($definition['description'] ?? ''),
            $this->normalizeParameters($definition['parameters'] ?? null),
        );
    }

    /**
     * 结构化输出：用 JSON Schema 约束模型输出，relay 负责解码校验与失败重试降级。
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<string, mixed> $schema raw JSON Schema（object 形式）
     * @return array<string, mixed>
     */
    public function chatJson(array $messages, array $schema): array
    {
        $request = $this->makeRequest($messages);
        return $this->buildRelay()->chatJson($this->chain(), $request, $schema);
    }

    /**
     * 把外部传入的消息数组转成 relay Message DTO，保留 tool_call_id / tool_calls 字段。
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, Message>
     */
    protected function toDtoMessages(array $messages): array
    {
        $dtoMessages = [];
        foreach ($messages as $msg) {
            if (! is_array($msg)) {
                continue;
            }
            $role = (string) ($msg['role'] ?? 'user');
            $content = (string) ($msg['content'] ?? '');
            $toolCallId = isset($msg['tool_call_id']) ? (string) $msg['tool_call_id'] : null;

            $toolCalls = null;
            if ($role === 'assistant' && ! empty($msg['tool_calls']) && is_array($msg['tool_calls'])) {
                $toolCalls = [];
                foreach ($msg['tool_calls'] as $call) {
                    $fn = is_array($call) && isset($call['function']) && is_array($call['function']) ? $call['function'] : [];
                    $toolCalls[] = new ToolCall(
                        (string) ($call['id'] ?? ''),
                        (string) ($fn['name'] ?? ''),
                        (string) ($fn['arguments'] ?? '{}'),
                    );
                }
            }

            $dtoMessages[] = new Message($role, $content, $toolCallId, $toolCalls);
        }
        return $dtoMessages;
    }

    /**
     * 上下文裁剪：配置 ai_context_max_tokens > 0 时按 token 预算裁剪历史，
     * relay 的 MessageWindow 会保留所有 system 消息且不会拆散 tool call/result 对。
     *
     * @param array<int, Message> $messages
     * @return array<int, Message>
     */
    protected function trimContext(array $messages): array
    {
        $maxTokens = $this->config->int('ai_context_max_tokens', 0);
        if ($maxTokens <= 0) {
            return $messages;
        }
        return MessageWindow::fitTokens($messages, $maxTokens);
    }

    /**
     * @param array<int, array{role: string, content: string}> $messages
     */
    protected function makeRequest(array $messages): ChatRequest
    {
        return new ChatRequest(
            model: $this->config->string('ai_model', 'gpt-4o-mini'),
            messages: $this->trimContext($this->toDtoMessages($messages)),
            temperature: (float) $this->config->string('ai_temperature', '0.3'),
            maxTokens: $this->config->int('ai_max_tokens', 1024),
        );
    }

    /**
     * 规范化工具参数 schema：空参数时给出合法的 object schema（PHP 空数组会序列化成 []，
     * 部分厂商要求 object），避免模型侧报错。
     *
     * @param mixed $parameters
     * @return array<string, mixed>
     */
    protected function normalizeParameters($parameters): array
    {
        if (! is_array($parameters) || $parameters === []) {
            return ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false];
        }
        return $parameters;
    }

    /**
     * @return array{content: string, model: string, provider: string, usage: null|array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     */
    protected function formatResponse(ChatResponse $response): array
    {
        return [
            'content' => $response->content,
            'model' => $response->model,
            'provider' => (string) $response->provider,
            'usage' => $response->usage === null ? null : [
                'prompt_tokens' => $response->usage->promptTokens,
                'completion_tokens' => $response->usage->completionTokens,
                'total_tokens' => $response->usage->totalTokens,
            ],
        ];
    }

    /**
     * 按优先级组装 provider 降级链：主模型 → OpenAI 备用 → Claude 备用。
     *
     * @return list<string>
     */
    protected function chain(): array
    {
        $chain = ['primary'];
        if ($this->hasFallback()) {
            $chain[] = 'fallback';
        }
        if ($this->hasAnthropic()) {
            $chain[] = 'anthropic';
        }
        return $chain;
    }

    /**
     * 构造 relay 实例：注册主/备用 provider（含跨协议 Claude），按需启用熔断器、
     * 重试策略、脱敏中间件与事件钩子。
     */
    protected function buildRelay(): Relay
    {
        $relay = new Relay(
            maxRetries: 2,
            retryDelayMs: 300,
            logger: $this->logger,
            failureThreshold: $this->config->int('ai_circuit_threshold', 0),
            resetTimeoutMs: $this->config->int('ai_circuit_reset_ms', 30000),
            retryStrategy: $this->makeRetryStrategy(),
        );

        $this->registerHooks($relay);

        // 脱敏中间件：出站前擦除手机号/邮箱/身份证，避免敏感数据进入第三方模型
        if ($this->config->bool('ai_redaction_enabled', false)) {
            $relay->addMiddleware(new RedactionMiddleware(RedactionMiddleware::commonRules(), false));
        }

        $relay->addProvider(new OpenAICompatibleProvider(
            'primary',
            $this->config->string('ai_api_key'),
            $this->config->string('ai_base_url'),
            $this->http,
        ));

        if ($this->hasFallback()) {
            $fallback = new OpenAICompatibleProvider(
                'fallback',
                $this->config->string('ai_fallback_api_key'),
                $this->config->string('ai_fallback_base_url'),
                $this->http,
            );
            // 备用模型可能用不同的 model id，用装饰器覆写
            $relay->addProvider(new ModelOverrideProvider(
                $fallback,
                $this->config->string('ai_fallback_model'),
            ));
        }

        if ($this->hasAnthropic()) {
            // Claude 走 Anthropic Messages 协议，model id 也用装饰器覆写
            $anthropic = new AnthropicProvider(
                'anthropic',
                $this->config->string('ai_anthropic_api_key'),
                $this->config->string('ai_anthropic_base_url'),
                $this->http,
            );
            $relay->addProvider(new ModelOverrideProvider(
                $anthropic,
                $this->config->string('ai_anthropic_model'),
            ));
        }

        return $relay;
    }

    /**
     * 注册 relay v1.0 事件钩子：把重试与降级事件旁路写入日志，便于监控告警。
     * 钩子内异常由 relay 吞掉并记录 relay.hook.error，不会影响请求主流程。
     */
    protected function registerHooks(Relay $relay): void
    {
        $relay->onRetry(function (string $provider, int $attempt, Throwable $error, int $delayMs): void {
            $this->logger->warning('relay.hook.retry', [
                'provider' => $provider,
                'attempt' => $attempt,
                'delay_ms' => $delayMs,
                'error' => $error->getMessage(),
            ]);
        });

        $relay->onFallback(function (string $from, ?string $to, ?Throwable $error): void {
            $this->logger->warning('relay.hook.fallback', [
                'from' => $from,
                'to' => $to ?? '(chain exhausted)',
                'error' => $error?->getMessage(),
            ]);
        });
    }

    /**
     * 重试策略：ai_retry_strategy=exponential 时启用指数退避（带 jitter），
     * 否则传 null 让 relay 使用默认的固定延迟（线性），保持历史行为。
     */
    protected function makeRetryStrategy(): ?RetryStrategy
    {
        if ($this->config->string('ai_retry_strategy', 'linear') !== 'exponential') {
            return null;
        }
        return new ExponentialRetryStrategy(
            baseDelayMs: $this->config->int('ai_retry_base_ms', 300),
            multiplier: (float) $this->config->string('ai_retry_multiplier', '2.0'),
            maxDelayMs: $this->config->int('ai_retry_max_ms', 30000),
            jitterRatio: (float) $this->config->string('ai_retry_jitter', '0.2'),
        );
    }
}
