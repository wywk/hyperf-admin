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
     * @return array{enabled: bool, model: string, greeting: string}
     */
    public function bootstrap(): array
    {
        $enabled = $this->isEnabled();

        return [
            'enabled' => $enabled,
            'model' => $enabled ? $this->config->string('ai_model', 'gpt-4o-mini') : '',
            'greeting' => $enabled
                ? '你好，我是管理助手。可以问我系统运行状况、用户/审批统计，或查询使用文档。'
                : 'AI 助手未启用，请在「系统配置 → AI 助手」中填写 API Key 并开启。',
        ];
    }

    /**
     * 对话：messages = [{role: user|assistant, content: string}]。
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @return array{content: string, tools_used: array<int, string>, model: string}
     */
    public function chat(array $messages): array
    {
        if (! $this->isEnabled()) {
            throw new BusinessException(ApiCode::FAILED, 'AI 助手未启用或缺少 API Key 配置');
        }

        $payloadMessages = [
            ['role' => 'system', 'content' => $this->config->string('ai_system_prompt', '你是 Hyperf Admin 智能助手。')],
        ];
        foreach (array_slice($messages, -self::MAX_HISTORY) as $msg) {
            $role = ($msg['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $payloadMessages[] = ['role' => $role, 'content' => mb_substr((string) ($msg['content'] ?? ''), 0, 4000)];
        }

        $tools = $this->config->bool('ai_tools_enabled', true) ? $this->toolDefinitions() : [];
        $toolsUsed = [];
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
                $payloadMessages[] = [
                    'role' => 'tool',
                    'tool_call_id' => (string) ($call['id'] ?? ''),
                    'content' => mb_substr((string) json_encode($result, JSON_UNESCAPED_UNICODE), 0, 6000),
                ];
            }
        }

        return ['content' => '抱歉，工具调用次数超出限制，请换个问法重试。', 'tools_used' => $toolsUsed, 'model' => $this->config->string('ai_model', '')];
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
                    'description' => '在项目文档中检索关键词，返回相关片段。用于回答「怎么用/怎么配置」类问题。',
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
     * @return array<string, mixed>
     */
    private function toolDocsSearch(string $keyword): array
    {
        if ($keyword === '') {
            return ['error' => '请提供检索关键词'];
        }
        $docsDir = BASE_PATH . '/docs';
        $hits = [];
        foreach (glob($docsDir . '/*.md') ?: [] as $file) {
            $content = (string) file_get_contents($file);
            $lines = preg_split('/\R/', $content) ?: [];
            foreach ($lines as $i => $line) {
                if (stripos($line, $keyword) !== false) {
                    $hits[] = [
                        'file' => basename($file),
                        'line' => $i + 1,
                        'text' => mb_substr(trim($line), 0, 200),
                    ];
                    if (count($hits) >= 8) {
                        break 2;
                    }
                }
            }
        }

        return $hits === [] ? ['message' => '未找到相关内容'] : $hits;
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
