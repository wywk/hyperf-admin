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

use App\Common\ApiResponse;
use App\Controller\AbstractController;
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
    #[Inject]
    protected ValidatorFactoryInterface $validatorFactory;

    public function __construct(protected AiService $service)
    {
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
}
