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

namespace App\Controller\Api;

use App\Common\ApiCode;
use App\Common\ApiResponse;
use App\Controller\AbstractController;
use App\Controller\Concerns\AuthorizesRequests;
use App\Service\AiCodegenService;
use App\Service\AiRagService;
use App\Service\AiService;
use App\Swagger\Attributes\SwBody;
use App\Swagger\Attributes\SwGet;
use App\Swagger\Attributes\SwPost;
use App\Swagger\Attributes\SwProp;
use App\Swagger\Attributes\SwResp;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Validation\Contract\ValidatorFactoryInterface;
use Psr\Http\Message\ResponseInterface;

class AiController extends AbstractController
{
    use AuthorizesRequests;

    #[Inject]
    protected ValidatorFactoryInterface $validatorFactory;

    public function __construct(
        protected AiService $service,
        protected AiRagService $rag,
        protected AiCodegenService $codegen
    ) {
    }

    /**
     * GET /api/ai/bootstrap：入口状态（是否启用、模型、欢迎语），不含密钥.
     */
    #[SwGet(
        path: '/api/ai/bootstrap',
        operationId: 'aiBootstrap',
        summary: 'AI 助手入口状态',
        tag: 'AI 助手',
        responses: [new SwResp(desc: '{enabled, model, greeting}')]
    )]
    public function bootstrap(): ResponseInterface
    {
        return ApiResponse::success($this->service->bootstrap());
    }

    /**
     * POST /api/ai/chat：对话.
     */
    #[SwPost(
        path: '/api/ai/chat',
        operationId: 'aiChat',
        summary: 'AI 助手对话',
        tag: 'AI 助手',
        errors: [422, 500],
        body: new SwBody(props: [
            new SwProp('message', desc: '本轮用户消息'),
            new SwProp('history', desc: '历史消息 [{role, content}]'),
        ], requiredProps: ['message']),
        responses: [new SwResp(desc: '{content, tools_used, model}')]
    )]
    public function chat(): ResponseInterface
    {
        $data = $this->validatorFactory->make($this->request->all(), [
            'message' => 'required|string|max:4000',
            'history' => 'nullable|array|max:20',
            'history.*.role' => 'required_with:history|string|in:user,assistant',
            'history.*.content' => 'required_with:history|string|max:4000',
        ], [
            'message.required' => '请输入问题',
            'message.max' => '问题内容过长（最多 4000 字符）',
        ])->validate();

        $messages = [];
        foreach ((array) ($data['history'] ?? []) as $item) {
            if (is_array($item) && isset($item['role'], $item['content'])) {
                $messages[] = ['role' => (string) $item['role'], 'content' => (string) $item['content']];
            }
        }
        $messages[] = ['role' => 'user', 'content' => (string) $data['message']];

        return ApiResponse::success($this->service->chat($messages));
    }

    /**
     * GET /api/ai/rag/stats：文档向量索引状态.
     */
    #[SwGet(
        path: '/api/ai/rag/stats',
        operationId: 'aiRagStats',
        summary: '文档向量索引状态',
        tag: 'AI 助手',
        responses: [new SwResp(desc: '{enabled, chunks, last_indexed_at, model}')]
    )]
    public function ragStats(): ResponseInterface
    {
        $this->authorize('ai.manage');

        return ApiResponse::success($this->rag->stats());
    }

    /**
     * POST /api/ai/rag/reindex：重建文档向量索引.
     */
    #[SwPost(
        path: '/api/ai/rag/reindex',
        operationId: 'aiRagReindex',
        summary: '重建文档向量索引',
        tag: 'AI 助手',
        desc: '扫描项目 Markdown 文档，切片后调用 /embeddings 向量化入库；按内容 hash 增量更新。需要 ai.manage 权限。',
        responses: [new SwResp(desc: '{indexed, skipped, chunks, model}')]
    )]
    public function ragReindex(): ResponseInterface
    {
        $this->authorize('ai.manage');
        if (! $this->rag->isEnabled()) {
            return ApiResponse::fail(ApiCode::FAILED, '请先开启 AI 助手并启用「文档向量检索」');
        }

        return ApiResponse::success($this->rag->reindex());
    }

    /**
     * POST /api/ai/codegen/parse：把自然语言需求解析成结构化模块定义（不落盘）.
     */
    #[SwPost(
        path: '/api/ai/codegen/parse',
        operationId: 'aiCodegenParse',
        summary: '解析代码生成需求',
        tag: 'AI 助手',
        desc: '用大模型把需求描述转成字段元数据（只填字段，不产出代码）。需要 gen.view 权限。',
        body: new SwBody(props: [new SwProp('requirement', desc: '自然语言需求')], requiredProps: ['requirement']),
        responses: [new SwResp(desc: '{module, title, description, fields}')]
    )]
    public function codegenParse(): ResponseInterface
    {
        $this->authorize('gen.view');
        $data = $this->validatorFactory->make($this->request->all(), [
            'requirement' => 'required|string|min:4|max:2000',
        ], [
            'requirement.required' => '请描述要生成的模块需求',
            'requirement.min' => '需求描述过短，请说清楚模块与字段',
        ])->validate();

        return ApiResponse::success($this->codegen->parse((string) $data['requirement']));
    }

    /**
     * POST /api/ai/codegen/preview：预览将生成的文件与建表 SQL（不写文件）.
     */
    #[SwPost(
        path: '/api/ai/codegen/preview',
        operationId: 'aiCodegenPreview',
        summary: '预览 AI 生成结果',
        tag: 'AI 助手',
        desc: '返回建表 SQL 与将生成的文件内容映射，不建表、不写文件、不注册权限。需要 gen.create 权限。',
        body: new SwBody(props: [new SwProp('spec', desc: '模块定义（parse 的返回或手工修改）')], requiredProps: ['spec']),
        responses: [new SwResp(desc: '{spec, migration_sql, files}')]
    )]
    public function codegenPreview(): ResponseInterface
    {
        $this->authorize('gen.create');
        $data = $this->validatorFactory->make($this->request->all(), [
            'spec' => 'required|array',
        ])->validate();

        return ApiResponse::success($this->codegen->preview((array) $data['spec']));
    }

    /**
     * POST /api/ai/codegen/apply：确认后建表并生成全套代码.
     */
    #[SwPost(
        path: '/api/ai/codegen/apply',
        operationId: 'aiCodegenApply',
        summary: '执行 AI 代码生成',
        tag: 'AI 助手',
        desc: '建表 + 写 Model/Service/Controller/前端页面 + 补丁路由 + 注册菜单权限（幂等）。需要 gen.create 权限。',
        body: new SwBody(props: [new SwProp('spec', desc: '模块定义')], requiredProps: ['spec']),
        responses: [new SwResp(desc: '{module, table, files, permissions}')]
    )]
    public function codegenApply(): ResponseInterface
    {
        $this->authorize('gen.create');
        $data = $this->validatorFactory->make($this->request->all(), [
            'spec' => 'required|array',
        ])->validate();

        return ApiResponse::success($this->codegen->apply((array) $data['spec']));
    }
}
