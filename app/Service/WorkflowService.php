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
use App\Model\Notification;
use App\Model\User;
use App\Model\Workflow;
use App\Model\WorkflowInstance;
use App\Model\WorkflowTask;
use Hyperf\DbConnection\Db;

class WorkflowService
{
    public function __construct(protected NotificationService $notifications)
    {
    }

    public function workflows(): array
    {
        return Workflow::query()->orderByDesc('id')->get()->all();
    }

    /**
     * 可发起的流程：发起页不需要管理权限，只需拿到启用流程及其表单定义。
     */
    public function available(): array
    {
        return Workflow::query()->where('status', 1)->orderByDesc('id')->get()->all();
    }

    public function saveWorkflow(array $data, int $userId, ?int $id = null): Workflow
    {
        $nodes = $data['schema']['nodes'] ?? null;
        if (! is_array($nodes) || $nodes === []) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '至少配置一个审批节点');
        }
        foreach ($nodes as $i => $node) {
            $approverIds = array_values(array_unique(array_filter(array_map('intval', $node['approver_ids'] ?? []))));
            if ($approverIds === []) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, sprintf('第 %d 个节点需要选择审批人', $i + 1));
            }
            $existing = User::query()->whereIn('id', $approverIds)->where('status', 1)->count();
            if ((int) $existing !== count($approverIds)) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, '审批人必须是有效的启用用户');
            }
            $nodes[$i]['approver_ids'] = $approverIds;
            $nodes[$i]['name'] = trim((string) ($node['name'] ?? '审批')) ?: '审批';
        }
        $data['schema']['nodes'] = $nodes;
        $code = trim((string) $data['code']);
        $duplicate = Workflow::query()->where('code', $code);
        if ($id !== null) {
            $duplicate->where('id', '!=', $id);
        }
        if ($duplicate->exists()) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '流程标识已存在');
        }
        $workflow = $id ? Workflow::query()->find($id) : null;
        if ($id && $workflow === null) {
            throw new BusinessException(ApiCode::NOT_FOUND, '流程不存在');
        }
        $workflow ??= new Workflow();
        $workflow->fill([
            'name' => trim((string) $data['name']), 'code' => $code,
            'description' => (string) ($data['description'] ?? ''), 'schema' => $data['schema'],
            'status' => (int) ($data['status'] ?? 1), 'created_by' => $workflow->created_by ?: $userId,
        ]);
        $workflow->save();
        return $workflow;
    }

    public function deleteWorkflow(int $id): void
    {
        $workflow = Workflow::query()->find($id);
        if ($workflow === null) {
            throw new BusinessException(ApiCode::NOT_FOUND, '流程不存在');
        }
        if (WorkflowInstance::query()->where('workflow_id', $id)->exists()) {
            throw new BusinessException(ApiCode::FAILED, '已有申请记录的流程不能删除，可停用流程');
        }
        $workflow->delete();
    }

    public function users(): array
    {
        return User::query()->where('status', 1)->orderBy('id')->get(['id', 'username', 'nickname'])->all();
    }

    public function start(int $workflowId, User $applicant, array $data): WorkflowInstance
    {
        $workflow = Workflow::query()->where('status', 1)->find($workflowId);
        if ($workflow === null) {
            throw new BusinessException(ApiCode::NOT_FOUND, '流程不存在或已停用');
        }
        $schema = $workflow->schema ?? [];
        $fields = $schema['fields'] ?? [];
        foreach ($fields as $field) {
            if (! empty($field['required']) && (! array_key_exists($field['field'], $data) || $data[$field['field']] === '' || $data[$field['field']] === null)) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, sprintf('%s不能为空', $field['label'] ?? $field['field']));
            }
        }
        $nodes = $schema['nodes'] ?? [];
        if ($nodes === []) {
            throw new BusinessException(ApiCode::FAILED, '流程没有审批节点');
        }
        return Db::transaction(function () use ($workflow, $applicant, $data, $nodes) {
            $instance = WorkflowInstance::query()->create([
                'workflow_id' => (int) $workflow->id, 'workflow_name' => (string) $workflow->name,
                'workflow_code' => (string) $workflow->code, 'applicant_id' => (int) $applicant->id,
                'applicant_name' => (string) ($applicant->nickname ?: $applicant->username), 'data' => $data,
                'status' => WorkflowInstance::STATUS_PENDING, 'current_step' => 0,
            ]);
            $this->createTasks($instance, $nodes[0], 0);
            $this->log($instance, $applicant, 'submit', '提交申请');
            return $instance;
        });
    }

    public function paginateInstances(int $userId, string $bucket, int $page, int $pageSize): array
    {
        $query = WorkflowInstance::query();
        if ($bucket === 'mine') {
            $query->where('applicant_id', $userId);
        } elseif ($bucket === 'todo') {
            $ids = WorkflowTask::query()->where('approver_id', $userId)->where('status', 0)->distinct()->pluck('instance_id')->all();
            $query->whereIn('id', $ids ?: [-1]);
        } elseif ($bucket === 'done') {
            $ids = WorkflowTask::query()->where('approver_id', $userId)->whereIn('status', [1, 2])->distinct()->pluck('instance_id')->all();
            $query->whereIn('id', $ids ?: [-1]);
        } else {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '无效的列表类型');
        }
        $total = (int) (clone $query)->count();
        $items = $query->orderByDesc('id')->forPage($page, $pageSize)->get()->all();
        return ['total' => $total, 'page' => $page, 'page_size' => $pageSize, 'items' => $items];
    }

    public function detail(int $id, int $userId, bool $manage = false): array
    {
        $instance = WorkflowInstance::query()->find($id);
        if ($instance === null) {
            throw new BusinessException(ApiCode::NOT_FOUND, '申请不存在');
        }
        $isApprover = WorkflowTask::query()->where('instance_id', $id)->where('approver_id', $userId)->exists();
        if (! $manage && (int) $instance->applicant_id !== $userId && ! $isApprover) {
            throw new BusinessException(ApiCode::FORBIDDEN, '无权查看该申请');
        }
        $workflow = Workflow::query()->find((int) $instance->workflow_id);
        $schema = is_array($workflow?->schema) ? $workflow->schema : [];
        return [
            'instance' => $instance,
            'tasks' => WorkflowTask::query()->where('instance_id', $id)->orderBy('step')->orderBy('id')->get()->all(),
            'logs' => Db::table('workflow_logs')->where('instance_id', $id)->orderBy('id')->get()->all(),
            'fields' => $schema['fields'] ?? [],
        ];
    }

    public function handle(int $taskId, User $user, string $action, string $comment = ''): void
    {
        if (! in_array($action, ['approve', 'reject'], true)) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '无效审批操作');
        }
        $notifyApplicant = null;
        Db::transaction(function () use ($taskId, $user, $action, $comment, &$notifyApplicant) {
            $task = WorkflowTask::query()->lockForUpdate()->find($taskId);
            if ($task === null || (int) $task->approver_id !== (int) $user->id || (int) $task->status !== 0) {
                throw new BusinessException(ApiCode::FORBIDDEN, '待办不存在、已处理或不属于当前用户');
            }
            $instance = WorkflowInstance::query()->lockForUpdate()->find((int) $task->instance_id);
            if ($instance === null || (int) $instance->status !== WorkflowInstance::STATUS_PENDING || (int) $instance->current_step !== (int) $task->step) {
                throw new BusinessException(ApiCode::FAILED, '该审批已结束或节点已变更');
            }
            $approved = $action === 'approve';
            $task->status = $approved ? 1 : 2;
            $task->comment = mb_substr(trim($comment), 0, 500);
            $task->handled_at = date('Y-m-d H:i:s');
            $task->save();
            $this->log($instance, $user, $action, $task->comment);
            if (! $approved) {
                WorkflowTask::query()->where('instance_id', $instance->id)->where('status', 0)->update(['status' => 3, 'updated_at' => date('Y-m-d H:i:s')]);
                $instance->status = WorkflowInstance::STATUS_REJECTED;
                $instance->finished_at = date('Y-m-d H:i:s');
                $instance->save();
                $notifyApplicant = [(int) $instance->applicant_id, (string) $instance->workflow_name, '已驳回'];
                return;
            }
            $remaining = (int) WorkflowTask::query()->where('instance_id', $instance->id)->where('step', $task->step)->where('status', 0)->count();
            if ($remaining > 0) {
                return;
            }
            $workflow = Workflow::query()->find((int) $instance->workflow_id);
            $nodes = $workflow?->schema['nodes'] ?? [];
            $next = (int) $instance->current_step + 1;
            if (! isset($nodes[$next])) {
                $instance->status = WorkflowInstance::STATUS_APPROVED;
                $instance->finished_at = date('Y-m-d H:i:s');
                $instance->save();
                $notifyApplicant = [(int) $instance->applicant_id, (string) $instance->workflow_name, '已通过'];
                return;
            }
            $instance->current_step = $next;
            $instance->save();
            $this->createTasks($instance, $nodes[$next], $next);
        });
        if ($notifyApplicant !== null) {
            $this->notifications->push($notifyApplicant[0], '审批' . $notifyApplicant[2], $notifyApplicant[1], Notification::TYPE_SYSTEM, Notification::LEVEL_INFO, '/workflow');
        }
    }

    public function withdraw(int $id, User $user): void
    {
        Db::transaction(function () use ($id, $user) {
            $instance = WorkflowInstance::query()->lockForUpdate()->find($id);
            if ($instance === null || (int) $instance->applicant_id !== (int) $user->id || (int) $instance->status !== 0) {
                throw new BusinessException(ApiCode::FAILED, '只有本人未结束的申请可以撤回');
            }
            WorkflowTask::query()->where('instance_id', $id)->where('status', 0)->update(['status' => 3, 'updated_at' => date('Y-m-d H:i:s')]);
            $instance->status = WorkflowInstance::STATUS_WITHDRAWN;
            $instance->finished_at = date('Y-m-d H:i:s');
            $instance->save();
            $this->log($instance, $user, 'withdraw', '申请人撤回');
        });
    }

    private function createTasks(WorkflowInstance $instance, array $node, int $step): void
    {
        $users = User::query()->whereIn('id', $node['approver_ids'] ?? [])->where('status', 1)->get();
        if ($users->isEmpty()) {
            throw new BusinessException(ApiCode::FAILED, '当前审批节点没有有效审批人');
        }
        foreach ($users as $user) {
            WorkflowTask::query()->create(['instance_id' => (int) $instance->id, 'step' => $step, 'approver_id' => (int) $user->id, 'approver_name' => (string) ($user->nickname ?: $user->username), 'status' => 0]);
            $this->notifications->push((int) $user->id, '新的审批待办', (string) $instance->workflow_name, Notification::TYPE_SYSTEM, Notification::LEVEL_INFO, '/workflow');
        }
    }

    private function log(WorkflowInstance $instance, User $user, string $action, string $comment): void
    {
        Db::table('workflow_logs')->insert(['instance_id' => (int) $instance->id, 'user_id' => (int) $user->id, 'user_name' => (string) ($user->nickname ?: $user->username), 'action' => $action, 'comment' => mb_substr($comment, 0, 500), 'created_at' => date('Y-m-d H:i:s')]);
    }
}
