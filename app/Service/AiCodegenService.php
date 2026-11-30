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
use Hyperf\DbConnection\Db;
use Hyperf\Guzzle\ClientFactory;
use Throwable;

/**
 * AI 代码生成：自然语言 → 结构化模块定义 → 预览 → 确认后落盘。
 *
 * 安全边界：
 * - 大模型只负责「填字段」（function calling 强制结构化输出），不直接产出可执行代码
 * - 所有标识（模块名/字段名/控件类型）服务端白名单校验，防止路径穿越与代码注入
 * - 生成走「预览 + 确认」两步，写入复用既有 CodeGeneratorService 的成熟模板
 * - 需显式开启 ai_codegen_enabled，且接口层校验 gen.create 权限
 */
class AiCodegenService
{
    /** 业务字段上限，避免一次生成过多文件 */
    private const MAX_FIELDS = 30;

    private const FORM_TYPES = ['input', 'textarea', 'number', 'select', 'radio', 'checkbox', 'switch', 'date'];

    private const RESERVED_FIELDS = ['id', 'created_at', 'updated_at', 'deleted_at'];

    protected Client $http;

    public function __construct(
        protected ConfigService $config,
        protected CodeGeneratorService $generator,
        ClientFactory $clientFactory
    ) {
        $this->http = $clientFactory->create(['timeout' => 60]);
    }

    public function isEnabled(): bool
    {
        return $this->config->bool('ai_codegen_enabled', false)
            && $this->config->bool('ai_enabled', false)
            && $this->config->string('ai_api_key') !== ''
            && $this->config->string('ai_base_url') !== '';
    }

    /**
     * 第一步：用大模型把自然语言需求解析成结构化模块定义。
     * 强制 function calling，模型只能按 schema 填字段，无法输出任意代码。
     *
     * @return array<string, mixed>
     */
    public function parse(string $requirement): array
    {
        if (! $this->isEnabled()) {
            throw new BusinessException(ApiCode::FAILED, 'AI 生成代码未启用，请在「系统配置 → AI 助手」中开启并填写 API Key');
        }

        $tools = [[
            'type' => 'function',
            'function' => [
                'name' => 'propose_module',
                'description' => '根据用户描述，规划一个后台 CRUD 管理模块。只填写字段元数据，不要生成任何代码。',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'module' => ['type' => 'string', 'description' => '小写字母开头的模块标识，如 mall_goods'],
                        'title' => ['type' => 'string', 'description' => '菜单/页面中文名称，如 商品管理'],
                        'description' => ['type' => 'string', 'description' => '模块用途说明'],
                        'fields' => [
                            'type' => 'array',
                            'description' => '业务字段列表（不含 id/时间字段）',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string', 'description' => '数据库列名，小写字母/数字/下划线'],
                                    'label' => ['type' => 'string', 'description' => '中文标题'],
                                    'form_type' => ['type' => 'string', 'enum' => self::FORM_TYPES, 'description' => '表单控件类型'],
                                    'required' => ['type' => 'boolean'],
                                    'list' => ['type' => 'boolean', 'description' => '是否在列表展示'],
                                    'search' => ['type' => 'boolean', 'description' => '是否作为搜索条件'],
                                    'options' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'select/radio/checkbox 的选项，支持「值=标签」'],
                                ],
                                'required' => ['name', 'label', 'form_type'],
                            ],
                        ],
                    ],
                    'required' => ['module', 'title', 'fields'],
                ],
            ],
        ]];

        $baseUrl = rtrim($this->config->string('ai_base_url'), '/');
        try {
            $resp = $this->http->post($baseUrl . '/chat/completions', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->config->string('ai_api_key'),
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'model' => $this->config->string('ai_model', 'gpt-4o-mini'),
                    'messages' => [
                        ['role' => 'system', 'content' => '你是后台管理系统的代码规划助手。根据用户描述规划一个 CRUD 模块，通过 propose_module 工具返回字段元数据。字段命名用英文下划线风格，标题用中文，控件类型要贴合字段语义（价格/数量用 number，状态用 select，备注用 textarea，布尔开关用 switch，日期用 date）。不要编造与需求无关的字段。'],
                        ['role' => 'user', 'content' => $requirement],
                    ],
                    'tools' => $tools,
                    'tool_choice' => ['type' => 'function', 'function' => ['name' => 'propose_module']],
                    'temperature' => 0.2,
                ],
            ]);
            $decoded = json_decode((string) $resp->getBody(), true);
            if (! is_array($decoded) || isset($decoded['error'])) {
                throw new BusinessException(ApiCode::FAILED, '模型服务返回错误：' . (string) ($decoded['error']['message'] ?? '未知错误'));
            }
            $call = $decoded['choices'][0]['message']['tool_calls'][0] ?? null;
            $arguments = is_array($call) ? json_decode((string) ($call['function']['arguments'] ?? '{}'), true) : [];
            if (! is_array($arguments)) {
                throw new BusinessException(ApiCode::FAILED, '模型未能生成有效的模块定义，请换一种描述重试');
            }

            return $this->normalize($arguments);
        } catch (BusinessException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BusinessException(ApiCode::FAILED, '解析需求失败：' . $e->getMessage());
        }
    }

    /**
     * 第二步：预览。返回建表 SQL 与将生成的文件内容（不写文件、不建表、不注册权限）。
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function preview(array $spec): array
    {
        $spec = $this->normalize($spec);
        $this->assertModuleAvailable((string) $spec['module']);
        $config = $this->toGeneratorConfig($spec);
        $meta = $this->generator->columnMetaFromFields($config['fields']);
        $generated = $this->generator->generate($config, dryRun: true, columnMetaOverride: $meta);

        return [
            'spec' => $spec,
            'migration_sql' => $this->ddl($spec),
            'files' => $generated['files'],
        ];
    }

    /**
     * 第三步：确认后落盘。建表 + 写文件 + 注册权限 + 补丁路由（幂等）。
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function apply(array $spec): array
    {
        $spec = $this->normalize($spec);
        $module = (string) $spec['module'];
        $this->assertModuleAvailable($module);

        $table = $this->physicalTable($module);
        Db::statement($this->ddl($spec));

        $config = $this->toGeneratorConfig($spec);
        $result = $this->generator->generate($config);

        return [
            'module' => $module,
            'table' => $table,
            'files' => $result['files'],
            'permissions' => $result['permissions'],
        ];
    }

    /**
     * 严格校验并规范化模型输出 / 前端回传的 spec。
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public function normalize(array $raw): array
    {
        $module = strtolower(trim((string) ($raw['module'] ?? '')));
        $module = str_replace('-', '_', $module);
        if (! preg_match('/^[a-z][a-z0-9_]{0,31}$/', $module)) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '模块标识不合法（小写字母开头，字母/数字/下划线，最长 32 位）');
        }

        $title = trim((string) ($raw['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 32) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '菜单名称不能为空且不超过 32 字');
        }

        $rawFields = $raw['fields'] ?? [];
        if (! is_array($rawFields) || $rawFields === []) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '至少需要一个业务字段');
        }
        if (count($rawFields) > self::MAX_FIELDS) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '字段数量不能超过 ' . self::MAX_FIELDS . ' 个');
        }

        $fields = [];
        $seen = [];
        foreach ($rawFields as $item) {
            if (! is_array($item)) {
                continue;
            }
            $name = strtolower(trim((string) ($item['name'] ?? '')));
            if (! preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name)) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, "字段名不合法：{$name}");
            }
            if (in_array($name, self::RESERVED_FIELDS, true) || isset($seen[$name])) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, "字段名重复或为系统保留字段：{$name}");
            }
            $seen[$name] = true;

            $formType = (string) ($item['form_type'] ?? 'input');
            if (! in_array($formType, self::FORM_TYPES, true)) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, "控件类型不合法：{$formType}");
            }
            $label = trim((string) ($item['label'] ?? $name));
            $options = [];
            foreach ((array) ($item['options'] ?? []) as $opt) {
                $opt = mb_substr(trim((string) $opt), 0, 64);
                if ($opt !== '') {
                    $options[] = $opt;
                }
            }
            $fields[] = [
                'name' => $name,
                'label' => $label === '' ? $name : mb_substr($label, 0, 32),
                'form_type' => $formType,
                'required' => ! empty($item['required']),
                'list' => ! empty($item['list']),
                'search' => ! empty($item['search']),
                'options' => array_slice($options, 0, 20),
            ];
        }
        if ($fields === []) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '至少需要一个有效字段');
        }

        return [
            'module' => $module,
            'title' => $title,
            'description' => mb_substr(trim((string) ($raw['description'] ?? '')), 0, 200),
            'fields' => $fields,
        ];
    }

    /** @param array<string, mixed> $spec @return array<string, mixed> */
    private function toGeneratorConfig(array $spec): array
    {
        $module = (string) $spec['module'];

        return [
            'table' => $this->physicalTable($module),
            'module' => $module,
            'controller' => CodeGeneratorService::studly($module),
            'menu' => [
                'parent_id' => 0,
                'name' => (string) $spec['title'],
                'path' => $module,
                'icon' => 'Document',
                'sort' => 90,
            ],
            'fields' => array_map(static fn (array $f): array => $f + ['form' => true], $spec['fields']),
        ];
    }

    /** 生成建表 SQL（列名/类型全部来自白名单映射，不拼接模型原始输入） */
    private function ddl(array $spec): string
    {
        $table = $this->physicalTable((string) $spec['module']);
        $lines = [];
        foreach ($spec['fields'] as $field) {
            $type = match ($field['form_type']) {
                'textarea' => 'text',
                'number' => 'decimal(12,2)',
                'switch' => 'tinyint(1)',
                'checkbox' => 'varchar(255)',
                'select', 'radio' => 'varchar(64)',
                'date' => 'date',
                default => 'varchar(191)',
            };
            $null = $field['required'] ? 'NOT NULL' : 'NULL DEFAULT NULL';
            $comment = str_replace("'", "''", (string) $field['label']);
            $lines[] = "  `{$field['name']}` {$type} {$null} COMMENT '{$comment}'";
        }
        $cols = implode(",\n", $lines);

        return "CREATE TABLE IF NOT EXISTS `{$table}` (\n"
            . "  `id` bigint unsigned NOT NULL AUTO_INCREMENT,\n"
            . $cols . ",\n"
            . "  `created_at` datetime NULL DEFAULT NULL,\n"
            . "  `updated_at` datetime NULL DEFAULT NULL,\n"
            . "  PRIMARY KEY (`id`)\n"
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }

    private function physicalTable(string $module): string
    {
        $prefix = (string) Db::connection()->getConfig('prefix');

        return $prefix . 'ai_' . $module;
    }

    private function assertModuleAvailable(string $module): void
    {
        $table = $this->physicalTable($module);
        $exists = Db::selectOne(
            'SELECT 1 AS ok FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
        if ($exists !== null) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, "模块 {$module} 已存在（表 {$table}），请换一个名称");
        }
    }
}
