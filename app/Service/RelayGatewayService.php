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
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Throwable;

/**
 * LLM 网关：基于 relay-php/relay，为「纯文本对话」与「结构化输出」提供统一入口。
 *
 * 设计要点：
 * - 纯文本 chat（system/user/assistant 文本消息）：享受 relay 的重试、降级链、
 *   结构化日志（relay.chat.ok / relay.chat.retry）、可选熔断与 token 统计。
 * - 结构化输出 chatJson：通过 response_format: json_schema 约束模型按 schema 输出，
 *   客户端校验，坏 JSON / 校验失败会重试降级。供 AiCodegenService 的字段规划使用。
 * - 带 function calling 的场景仍走各自现有的 Guzzle 实现（AiService 的内置工具），
 *   因为 relay 的 ChatResponse 只保留 content、会丢弃 tool_calls；
 *   /embeddings 由 AiRagService 独立处理，relay 不支持该接口。
 * - API Key 只在服务端从配置中心读取，绝不下发前端。
 * - 降级链（relay v1.0 起支持跨协议混排）：primary(OpenAI 兼容) → fallback(OpenAI 兼容)
 *   → anthropic(Claude Messages 协议)，各通道按需启用；不同厂商 model id 由装饰器转换。
 * - 可观测性：注册 onRetry/onFallback 钩子，把重试与降级事件写入 StdoutLogger。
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
        $dtoMessages = [];
        foreach ($messages as $msg) {
            $role = (string) ($msg['role'] ?? 'user');
            $dtoMessages[] = new Message($role, (string) ($msg['content'] ?? ''));
        }

        $request = new ChatRequest(
            model: $this->config->string('ai_model', 'gpt-4o-mini'),
            messages: $dtoMessages,
            temperature: (float) $this->config->string('ai_temperature', '0.3'),
            maxTokens: $this->config->int('ai_max_tokens', 1024),
        );

        $response = $this->buildRelay()->chat($this->chain(), $request);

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
     * 结构化输出：用 JSON Schema 约束模型输出，relay 负责解码校验与失败重试降级。
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<string, mixed> $schema raw JSON Schema（object 形式）
     * @return array<string, mixed>
     */
    public function chatJson(array $messages, array $schema): array
    {
        $dtoMessages = [];
        foreach ($messages as $msg) {
            $dtoMessages[] = new Message(
                (string) ($msg['role'] ?? 'user'),
                (string) ($msg['content'] ?? '')
            );
        }

        $request = new ChatRequest(
            model: $this->config->string('ai_model', 'gpt-4o-mini'),
            messages: $dtoMessages,
            temperature: (float) $this->config->string('ai_temperature', '0.3'),
            maxTokens: $this->config->int('ai_max_tokens', 1024),
        );

        return $this->buildRelay()->chatJson($this->chain(), $request, $schema);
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
     * 构造 relay 实例：注册主/备用 provider（含跨协议 Claude），按需启用熔断器与事件钩子。
     */
    protected function buildRelay(): Relay
    {
        $relay = new Relay(
            maxRetries: 2,
            retryDelayMs: 300,
            logger: $this->logger,
            failureThreshold: $this->config->int('ai_circuit_threshold', 0),
            resetTimeoutMs: $this->config->int('ai_circuit_reset_ms', 30000),
        );

        $this->registerHooks($relay);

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
}
