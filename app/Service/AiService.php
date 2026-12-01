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

use App\Common\ApiCode;
use App\Exception\BusinessException;
use GuzzleHttp\Client;
use Hyperf\Guzzle\ClientFactory;
use stdClass;
use Throwable;

/**
 * AI 助手：对接 OpenAI 兼容的 chat/completions 接口。
 *
 * 设计要点：
 * - 密钥只在服务端读取配置中心，绝不下发前端
 * - 支持只读内置工具（function calling）：系统统计 / 配置摘要 / 文档检索，绝不执行写操作
 * - 工具结果回填后让模型再总结一轮，最多两轮，避免无限调用
 * - 未启用或缺少凭据时直接给出明确提示，不发起外部请求
 */
class AiService
{
    /** 对话上下文：只保留最近 N 条，控制 token */
    private const MAX_HISTORY = 12;

    protected Client $http;

    public function __construct(
        protected ConfigService $config,
        protected DashboardService $dashboard,
        protected AiRagService $rag,
        protected RelayGatewayService $gateway,
        ClientFactory $clientFactory
    ) {
        $this->http = $clientFactory->create(['timeout' => 60]);
    }

    public function isEnabled(): bool
    {
        return $this->config->bool('ai_enabled', false)
            && $this->config->string('ai_api_key') !== ''
            && $this->config->string('ai_base_url') !== '';
    }

    /**
     * 前端入口状态（不含任何密钥）。
     *
     * @return array{enabled: bool, model: string, greeting: string, codegen_enabled: bool, rag_enabled: bool, gateway_enabled: bool, gateway_fallback: bool}
     */
    public function bootstrap(): array
    {
        $enabled = $this->isEnabled();
        $gatewayEnabled = $enabled
            && $this->config->bool('ai_gateway_enabled', false)
            && $this->gateway->isConfigured();

        return [
            'enabled' => $enabled,
            'model' => $enabled ? $this->config->string('ai_model', 'gpt-4o-mini') : '',
            'codegen_enabled' => $enabled && $this->config->bool('ai_codegen_enabled', false),
            'rag_enabled' => $this->rag->isEnabled(),
            'gateway_enabled' => $gatewayEnabled,
            'gateway_fallback' => $gatewayEnabled && $this->gateway->hasFallback(),
            'greeting' => $enabled
                ? '你好，我是管理助手。可以问我系统运行状况、用户/审批统计，或查询使用文档。'
                : 'AI 助手未启用，请在「系统配置 → AI 助手」中填写 API Key 并开启。',
        ];
    }

    /**
     * 对话：messages = [{role: user|assistant, content: string}]。
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @return array{content: string, tools_used: array<int, string>, model: string, sources: array<int, array<string, mixed>>}
     */
    public function chat(array $messages): array
    {
        if (! $this->isEnabled()) {
            throw new BusinessException(ApiCode::FAILED, 'AI 助手未启用或缺少 API Key 配置');
        }

        $systemPrompt = $this->config->string('ai_system_prompt', '你是 Hyperf Admin 智能助手。');
        if ($this->config->bool('ai_codegen_enabled', false)) {
            $systemPrompt .= ' 当用户要求创建/生成 CRUD 模块或管理功能时，告诉用户可在 AI 助手的「生成代码」里描述需求，系统会先预览再生成。';
        }
        $payloadMessages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];
        foreach (array_slice($messages, -self::MAX_HISTORY) as $msg) {
            $role = ($msg['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $payloadMessages[] = ['role' => $role, 'content' => mb_substr((string) ($msg['content'] ?? ''), 0, 4000)];
        }

        // 网关模式（ai_gateway_enabled）：纯文本对话走 relay，享受重试 / 降级链 /
        // 结构化日志 / token 统计。工具调用、代码生成、RAG 仍走下方原实现，
        // 因为 relay 的响应只保留 content、不保留 tool_calls。
        if ($this->config->bool('ai_gateway_enabled', false) && $this->gateway->isConfigured()) {
            $result = $this->gateway->chat($payloadMessages);
            return [
                'content' => trim($result['content']),
                'tools_used' => [],
                'model' => $result['model'],
                'sources' => [],
                'provider' => $result['provider'],
                'usage' => $result['usage'],
            ];
        }

        $tools = $this->config->bool('ai_tools_enabled', true) ? $this->toolDefinitions() : [];
        $toolsUsed = [];
        $sources = [];
        $round = 0;

        while ($round++ < 2) {
            $response = $this->request($payloadMessages, $tools);
            $choice = $response['choices'][0]['message'] ?? [];
            $toolCalls = $choice['tool_calls'] ?? [];
            if (! is_array($toolCalls) || $toolCalls === []) {
                return [
                    'content' => trim((string) ($choice['content'] ?? '')),
                    'tools_used' => $toolsUsed,
                    'model' => (string) ($response['model'] ?? $this->config->string('ai_model', '')),
                    'sources' => $sources,
                ];
            }

            // 把 assistant 的工具调用原样加入上下文，再逐条回填工具结果
            $payloadMessages[] = ['role' => 'assistant', 'content' => $choice['content'] ?? '', 'tool_calls' => $toolCalls];
            foreach ($toolCalls as $call) {
                $function = $call['function'] ?? [];
                $name = (string) ($function['name'] ?? '');
                $arguments = $this->decodeArguments((string) ($function['arguments'] ?? '{}'));
                $result = $this->runTool($name, $arguments);
                $toolsUsed[] = $name;
                if ($name === 'docs_search' && isset($result['sources']) && is_array($result['sources'])) {
                    $sources = $result['sources'];
                }
                $payloadMessages[] = [
                    'role' => 'tool',
                    'tool_call_id' => (string) ($call['id'] ?? ''),
                    'content' => mb_substr((string) json_encode($result['hits'] ?? $result, JSON_UNESCAPED_UNICODE), 0, 6000),
                ];
            }
        }

        return ['content' => '抱歉，工具调用次数超出限制，请换个问法重试。', 'tools_used' => $toolsUsed, 'model' => $this->config->string('ai_model', ''), 'sources' => $sources];
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @param array<int, array<string, mixed>> $tools
     * @return array<string, mixed>
     */
    private function request(array $messages, array $tools): array
    {
        $baseUrl = rtrim($this->config->string('ai_base_url'), '/');
        $body = [
            'model' => $this->config->string('ai_model', 'gpt-4o-mini'),
            'messages' => $messages,
            'temperature' => (float) $this->config->string('ai_temperature', '0.3'),
            'max_tokens' => $this->config->int('ai_max_tokens', 1024),
        ];
        if ($tools !== []) {
            $body['tools'] = $tools;
            $body['tool_choice'] = 'auto';
        }
        try {
            $resp = $this->http->post($baseUrl . '/chat/completions', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->config->string('ai_api_key'),
                    'Content-Type' => 'application/json',
                ],
                'json' => $body,
            ]);
            $decoded = json_decode((string) $resp->getBody(), true);
            if (! is_array($decoded) || isset($decoded['error'])) {
                throw new BusinessException(ApiCode::FAILED, '模型服务返回错误：' . (string) ($decoded['error']['message'] ?? '未知错误'));
            }

            return $decoded;
        } catch (BusinessException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BusinessException(ApiCode::FAILED, '调用模型服务失败：' . $e->getMessage());
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function toolDefinitions(): array
    {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'system_stats',
                    'description' => '查询系统当前运行概况：用户数、登录/操作趋势、审批统计、健康指标。无需参数。',
                    'parameters' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'config_summary',
                    'description' => '查询系统配置摘要（不含密钥等敏感值）。无需参数。',
                    'parameters' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'docs_search',
                    'description' => '在项目文档中检索内容（语义检索优先，返回带来源的片段）。用于回答「怎么用/怎么配置」类问题。',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => ['keyword' => ['type' => 'string', 'description' => '检索关键词']],
                        'required' => ['keyword'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function runTool(string $name, array $arguments): array
    {
        return match ($name) {
            'system_stats' => $this->toolSystemStats(),
            'config_summary' => $this->toolConfigSummary(),
            'docs_search' => $this->toolDocsSearch((string) ($arguments['keyword'] ?? '')),
            default => ['error' => '未知工具：' . $name],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function toolSystemStats(): array
    {
        try {
            $overview = $this->dashboard->overview();
            $summary = $overview['summary'] ?? [];
            $health = $overview['health'] ?? [];
            $workflow = $overview['workflow'] ?? [];

            return [
                '用户总数' => $summary['total_users'] ?? ($summary['users'] ?? '未知'),
                '今日登录' => $summary['today_logins'] ?? '未知',
                '待办审批' => $workflow['pending'] ?? '未知',
                '健康总分' => $health['score'] ?? '未知',
            ];
        } catch (Throwable $e) {
            return ['error' => '统计查询失败：' . $e->getMessage()];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toolConfigSummary(): array
    {
        $all = $this->config->all();
        $sensitive = ['ai_api_key', 'mail_password', 'social_github_client_secret', 'social_wecom_secret', 'social_ldap_bind_password'];
        $summary = [];
        foreach ($all as $key => $value) {
            if (in_array($key, $sensitive, true)) {
                $summary[$key] = is_string($value) && $value !== '' ? '已配置' : '未配置';
            } elseif (is_scalar($value)) {
                $summary[$key] = $value;
            }
        }

        return $summary;
    }

    /**
     * 文档检索：RAG 启用时走向量语义检索，否则回退关键词匹配。
     * 返回值同时包含给模型的 hits 与给前端展示来源的 sources。
     *
     * @return array<string, mixed>
     */
    private function toolDocsSearch(string $keyword): array
    {
        if ($keyword === '') {
            return ['error' => '请提供检索关键词'];
        }
        $hits = $this->rag->isEnabled()
            ? $this->rag->search($keyword)
            : $this->rag->keywordSearch($keyword);

        if ($hits === []) {
            return ['hits' => [], 'sources' => [], 'message' => '未找到相关内容'];
        }

        // 给模型精简文本；来源单独回传前端展示
        $modelHits = array_map(static fn (array $h): array => [
            'source' => $h['source'],
            'heading' => $h['heading'],
            'text' => mb_substr((string) $h['content'], 0, 300),
        ], $hits);
        $sources = array_map(static fn (array $h): array => [
            'source' => $h['source'],
            'heading' => $h['heading'],
            'score' => round((float) ($h['score'] ?? 0), 3),
        ], $hits);

        return ['hits' => $modelHits, 'sources' => $sources];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeArguments(string $json): array
    {
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
