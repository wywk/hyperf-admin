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
use Relay\DTO\AgentResult;
use Relay\DTO\Message;
use Throwable;

/**
 * AI 助手：所有模型请求统一经 RelayGatewayService 发出。
 *
 * 设计要点：
 * - 密钥只在服务端读取配置中心，绝不下发前端
 * - 支持只读内置工具（relay v1.12 AgentRunner）：系统统计 / 配置摘要 / 文档检索，绝不执行写操作
 * - 工具循环交给 AgentRunner：max_turns=3 + max_repeats=2 双护栏，避免模型重复调用烧 token
 * - 未启用或缺少凭据时直接给出明确提示，不发起外部请求
 */
class AiService
{
    /** 对话上下文：只保留最近 N 条，控制 token */
    private const MAX_HISTORY = 12;

    public function __construct(
        protected ConfigService $config,
        protected DashboardService $dashboard,
        protected AiRagService $rag,
        protected RelayGatewayService $gateway,
    ) {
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
            'gateway_fallback' => $gatewayEnabled && $this->gateway->hasBackup(),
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

        // 所有请求统一经 relay 网关（v1.1 起响应保留 tool_calls，内置工具不再走手写 Guzzle）
        $toolsEnabled = $this->config->bool('ai_tools_enabled', true);
        if (! $toolsEnabled) {
            // 纯文本：走网关聊天，享受重试 / 降级链 / 结构化日志 / token 统计
            $result = $this->gateway->chat($payloadMessages);
            return [
                'content' => trim($result['content']),
                'tools_used' => [],
                'model' => $result['model'],
                'sources' => [],
                'provider' => $result['provider'] ?? null,
                'usage' => $result['usage'] ?? null,
            ];
        }

        // relay v1.12 AgentRunner：工具循环交给框架，自带 max_turns + max_repeats
        // 双护栏（重复调用同一工具会被拦下，不再无限烧 token），每轮继承网关的
        // 重试 / 降级 / 熔断 / 钩子。业务工具仍由本服务注册，sources 用闭包收集。
        $toolsUsed = [];
        $sources = [];

        $runner = $this->gateway->agentRunner([
            'system' => $systemPrompt,
            'max_turns' => 3,
            'max_repeats' => 2,
        ]);

        foreach ($this->toolDefinitions() as $definition) {
            $name = (string) $definition['name'];
            $runner->register(
                $this->gateway->makeTool($definition),
                function (array $arguments) use ($name, &$toolsUsed, &$sources): string {
                    $toolsUsed[] = $name;
                    $toolResult = $this->runTool($name, $arguments);
                    if ($name === 'docs_search' && isset($toolResult['sources']) && is_array($toolResult['sources'])) {
                        $sources = $toolResult['sources'];
                    }
                    return mb_substr(
                        (string) json_encode($toolResult['hits'] ?? $toolResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        0,
                        6000
                    );
                }
            );
        }

        // payloadMessages[0] 是 system（已作为 system option 注入），最后一条是当前提问。
        // 中间的 user/assistant 历史转成 Message DTO 传给 run()。
        $history = [];
        $lastIndex = count($payloadMessages) - 1;
        for ($i = 1; $i < $lastIndex; ++$i) {
            $msg = $payloadMessages[$i];
            $history[] = ($msg['role'] ?? '') === 'assistant'
                ? Message::assistant((string) ($msg['content'] ?? ''))
                : Message::user((string) ($msg['content'] ?? ''));
        }
        $prompt = $lastIndex >= 1 ? (string) ($payloadMessages[$lastIndex]['content'] ?? '') : '';

        $agentResult = $runner->run($prompt, $history);

        return $this->formatAgentResult($agentResult, $toolsUsed, $sources);
    }

    /**
     * 把 AgentRunner 结果转成前端既有的返回结构（前端零改动）。
     *
     * @param array<int, string> $toolsUsed
     * @param array<int, array<string, mixed>> $sources
     * @return array<string, mixed>
     */
    private function formatAgentResult(AgentResult $result, array $toolsUsed, array $sources): array
    {
        $content = trim($result->answer);
        if ($content === '') {
            // 护栏停止（loop / max_turns）时 answer 为空，给明确兜底文案
            $content = '抱歉，工具调用次数超出限制或检测到重复调用，请换个问法重试。';
        }

        return [
            'content' => $content,
            'tools_used' => $toolsUsed,
            'model' => $this->config->string('ai_model', ''),
            'sources' => $sources,
            'provider' => 'relay',
            'usage' => $result->usage,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function toolDefinitions(): array
    {
        // 简单格式交给 RelayGatewayService 转成 relay Tool DTO（协议差异由 relay 处理）
        return [
            [
                'name' => 'system_stats',
                'description' => '查询系统当前运行概况：用户数、登录/操作趋势、审批统计、健康指标。无需参数。',
                'parameters' => [],
            ],
            [
                'name' => 'config_summary',
                'description' => '查询系统配置摘要（不含密钥等敏感值）。无需参数。',
                'parameters' => [],
            ],
            [
                'name' => 'docs_search',
                'description' => '在项目文档中检索内容（语义检索优先，返回带来源的片段）。用于回答「怎么用/怎么配置」类问题。',
                'parameters' => [
                    'type' => 'object',
                    'properties' => ['keyword' => ['type' => 'string', 'description' => '检索关键词']],
                    'required' => ['keyword'],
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
