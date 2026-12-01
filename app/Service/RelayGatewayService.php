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
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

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
 * - 降级链：主模型优先，配置备用模型后自动降级；不同厂商 model id 由装饰器转换。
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

        $chain = $this->hasFallback() ? ['primary', 'fallback'] : ['primary'];
        $response = $this->buildRelay()->chat($chain, $request);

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

        $chain = $this->hasFallback() ? ['primary', 'fallback'] : ['primary'];

        return $this->buildRelay()->chatJson($chain, $request, $schema);
    }

    /**
     * 构造 relay 实例：注册主 provider，按需注册备用 provider，按需启用熔断器。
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

        return $relay;
    }
}
