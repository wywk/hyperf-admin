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
use App\Exception\BusinessException;
use App\Model\User;
use App\Service\AiCodegenService;
use App\Service\AiRagService;
use App\Service\AiService;
use App\Service\ChatSessionService;
use App\Swagger\Attributes\SwBody;
use App\Swagger\Attributes\SwGet;
use App\Swagger\Attributes\SwPost;
use App\Swagger\Attributes\SwProp;
use App\Swagger\Attributes\SwResp;
use Hyperf\Context\Context;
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
        protected AiCodegenService $codegen,
        protected ChatSessionService $sessions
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
            new SwProp('history', desc: '历史消息 [{role, content}]（无 session_id 时使用）'),
            new SwProp('session_id', desc: '会话 id；传入后从服务端读取历史并把本轮消息落库'),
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
            'session_id' => 'nullable|integer|min:1',
        ], [
            'message.required' => '请输入问题',
            'message.max' => '问题内容过长（最多 4000 字符）',
        ])->validate();

        $userId = $this->currentUserId();
        $sessionId = isset($data['session_id']) ? (int) $data['session_id'] : 0;
        $message = (string) $data['message'];

        // 带 session_id：历史以服务端为准（防伪造）；先拿到回复再落库，避免模型失败时留下半条对话
        if ($sessionId > 0) {
            $messages = $this->sessions->historyFor($userId, $sessionId);
            $messages[] = ['role' => 'user', 'content' => $message];
            $result = $this->service->chat($messages);
            $this->sessions->append($userId, $sessionId, 'user', $message);
            $this->sessions->append(
                $userId,
                $sessionId,
                'assistant',
                (string) ($result['content'] ?? ''),
                (array) ($result['tools_used'] ?? []),
                (array) ($result['sources'] ?? [])
            );

            return ApiResponse::success($result);
        }

        // 无 session_id：保持旧行为，历史来自请求体，不落库（向后兼容）
        $messages = [];
        foreach ((array) ($data['history'] ?? []) as $item) {
            if (is_array($item) && isset($item['role'], $item['content'])) {
                $messages[] = ['role' => (string) $item['role'], 'content' => (string) $item['content']];
            }
        }
        $messages[] = ['role' => 'user', 'content' => $message];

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
     * GET /api/ai/rag/doc：读取一份已收录文档原文（引用来源点击查看）.
     */
    #[SwGet(
        path: '/api/ai/rag/doc',
        operationId: 'aiRagDoc',
        summary: '读取已收录文档原文',
        tag: 'AI 助手',
        responses: [new SwResp(desc: '{path, name, content}')]
    )]
    public function ragDoc(): ResponseInterface
    {
        $data = $this->validatorFactory->make($this->request->all(), [
            'path' => 'required|string|max:255',
        ], [
            'path.required' => '请提供文档路径',
        ])->validate();

        return ApiResponse::success($this->rag->readDoc((string) $data['path']));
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

    /* ---------------- 会话记录 ---------------- */

    /**
     * GET /api/ai/sessions：当前用户的会话列表.
     */
    #[SwGet(
        path: '/api/ai/sessions',
        operationId: 'aiSessionList',
        summary: 'AI 会话列表',
        tag: 'AI 助手',
        responses: [new SwResp(desc: '[{id, title, last_active_at, created_at}]')]
    )]
    public function sessionList(): ResponseInterface
    {
        return ApiResponse::success($this->sessions->list($this->currentUserId()));
    }

    /**
     * POST /api/ai/sessions：新建会话.
     */
    #[SwPost(
        path: '/api/ai/sessions',
        operationId: 'aiSessionCreate',
        summary: '新建 AI 会话',
        tag: 'AI 助手',
        body: new SwBody(props: [new SwProp('title', desc: '会话标题，可留空')]),
        responses: [new SwResp(desc: '{id, title, ...}')]
    )]
    public function sessionCreate(): ResponseInterface
    {
        $data = $this->validatorFactory->make($this->request->all(), [
            'title' => 'nullable|string|max:120',
        ])->validate();

        return ApiResponse::success($this->sessions->create(
            $this->currentUserId(),
            (string) ($data['title'] ?? '新对话')
        ));
    }

    /**
     * GET /api/ai/sessions/{id}：会话消息.
     */
    #[SwGet(
        path: '/api/ai/sessions/{id}',
        operationId: 'aiSessionMessages',
        summary: 'AI 会话消息',
        tag: 'AI 助手',
        responses: [new SwResp(desc: '[{id, role, content, tools_used, sources, created_at}]')]
    )]
    public function sessionMessages(int $id): ResponseInterface
    {
        return ApiResponse::success($this->sessions->messages($this->currentUserId(), $id));
    }

    /**
     * PUT /api/ai/sessions/{id}：重命名会话.
     */
    #[SwPost(
        path: '/api/ai/sessions/{id}/rename',
        operationId: 'aiSessionRename',
        summary: '重命名 AI 会话',
        tag: 'AI 助手',
        body: new SwBody(props: [new SwProp('title', desc: '新标题')], requiredProps: ['title']),
        responses: [new SwResp(desc: '{id, title, ...}')]
    )]
    public function sessionRename(int $id): ResponseInterface
    {
        $data = $this->validatorFactory->make($this->request->all(), [
            'title' => 'required|string|max:120',
        ])->validate();

        return ApiResponse::success($this->sessions->rename(
            $this->currentUserId(),
            $id,
            (string) $data['title']
        ));
    }

    /**
     * DELETE /api/ai/sessions/{id}：删除会话.
     */
    #[SwPost(
        path: '/api/ai/sessions/{id}/delete',
        operationId: 'aiSessionDelete',
        summary: '删除 AI 会话',
        tag: 'AI 助手',
        responses: [new SwResp(desc: '{deleted: bool}')]
    )]
    public function sessionDelete(int $id): ResponseInterface
    {
        $ok = $this->sessions->delete($this->currentUserId(), $id);

        return ApiResponse::success(['deleted' => $ok]);
    }

    /** 当前登录用户 id；AI 路由均在需登录组内，理论上不会为空。 */
    private function currentUserId(): int
    {
        $user = Context::get('user');
        if (! $user instanceof User) {
            throw new BusinessException(ApiCode::UNAUTHORIZED, '未登录，请先登录');
        }

        return (int) $user->id;
    }
}
