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
use App\Controller\Concerns\AuthorizesRequests;
use App\Service\WorkflowService;
use Hyperf\Context\Context;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Validation\Contract\ValidatorFactoryInterface;
use Psr\Http\Message\ResponseInterface;

class WorkflowController extends AbstractController
{
    use AuthorizesRequests;

    #[Inject]
    protected ValidatorFactoryInterface $validatorFactory;

    public function __construct(protected WorkflowService $service)
    {
    }

    public function workflows(): ResponseInterface
    {
        $this->authorize('workflow.manage');
        return ApiResponse::success($this->service->workflows());
    }

    public function users(): ResponseInterface
    {
        $this->authorize('workflow.manage');
        return ApiResponse::success($this->service->users());
    }

    public function available(): ResponseInterface
    {
        $this->authorize('workflow.use');
        return ApiResponse::success($this->service->available());
    }

    public function store(): ResponseInterface
    {
        $this->authorize('workflow.manage');
        $data = $this->validatorFactory->make($this->request->all(), [
            'name' => 'required|string|max:100', 'code' => 'required|string|alpha_dash|max:64',
            'description' => 'nullable|string|max:255', 'schema' => 'required|array',
            'status' => 'nullable|integer|in:0,1',
        ])->validate();
        return ApiResponse::success($this->service->saveWorkflow($data, $this->uid()), '流程已保存');
    }

    public function update(int $id): ResponseInterface
    {
        $this->authorize('workflow.manage');
        $data = $this->validatorFactory->make($this->request->all(), [
            'name' => 'required|string|max:100', 'code' => 'required|string|alpha_dash|max:64',
            'description' => 'nullable|string|max:255', 'schema' => 'required|array',
            'status' => 'required|integer|in:0,1',
        ])->validate();
        return ApiResponse::success($this->service->saveWorkflow($data, $this->uid(), $id), '流程已更新');
    }

    public function destroy(int $id): ResponseInterface
    {
        $this->authorize('workflow.manage');
        $this->service->deleteWorkflow($id);
        return ApiResponse::success(null, '流程已删除');
    }

    public function index(): ResponseInterface
    {
        $data = $this->validatorFactory->make($this->request->all(), [
            'bucket' => 'required|string|in:mine,todo,done', 'page' => 'nullable|integer|min:1',
            'page_size' => 'nullable|integer|between:1,100',
        ])->validate();
        return ApiResponse::success($this->service->paginateInstances($this->uid(), $data['bucket'], (int) ($data['page'] ?? 1), (int) ($data['page_size'] ?? 20)));
    }

    public function start(int $id): ResponseInterface
    {
        $this->authorize('workflow.use');
        $data = $this->validatorFactory->make($this->request->all(), ['data' => 'required|array'])->validate();
        $user = Context::get('user');
        return ApiResponse::success($this->service->start($id, $user, $data['data']), '申请已提交');
    }

    public function detail(int $id): ResponseInterface
    {
        $isManager = $this->can('workflow.manage');
        return ApiResponse::success($this->service->detail($id, $this->uid(), $isManager));
    }

    public function handle(int $id): ResponseInterface
    {
        $this->authorize('workflow.use');
        $data = $this->validatorFactory->make($this->request->all(), [
            'action' => 'required|string|in:approve,reject', 'comment' => 'nullable|string|max:500',
        ])->validate();
        $this->service->handle($id, Context::get('user'), $data['action'], (string) ($data['comment'] ?? ''));
        return ApiResponse::success(null, $data['action'] === 'approve' ? '审批已通过' : '已驳回申请');
    }

    public function withdraw(int $id): ResponseInterface
    {
        $this->authorize('workflow.use');
        $this->service->withdraw($id, Context::get('user'));
        return ApiResponse::success(null, '申请已撤回');
    }

    private function uid(): int
    {
        return (int) Context::get('user_id');
    }
}
