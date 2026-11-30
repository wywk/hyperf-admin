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

namespace HyperfTest\Cases;

use App\Exception\BusinessException;
use App\Model\Notification;
use App\Model\User;
use App\Model\Workflow;
use App\Model\WorkflowInstance;
use App\Model\WorkflowTask;
use App\Service\RbacService;
use App\Service\TokenService;
use App\Service\WorkflowService;
use Hyperf\Context\ApplicationContext;
use Hyperf\DbConnection\Db;
use Hyperf\Testing\TestCase;

/**
 * @internal
 * @coversNothing
 */
class WorkflowTest extends TestCase
{
    private const PREFIX = 'test_workflow_';

    private WorkflowService $workflows;

    private RbacService $rbac;

    private User $applicant;

    private User $approver1;

    private User $approver2;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $container = ApplicationContext::getContainer();
        $this->workflows = $container->get(WorkflowService::class);
        $this->rbac = $container->get(RbacService::class);
        $this->cleanup();

        $this->applicant = $this->createUser('applicant');
        $this->approver1 = $this->createUser('approver1');
        $this->approver2 = $this->createUser('approver2');
        $this->outsider = $this->createUser('outsider');
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testSaveWorkflowValidatesNodesAndCodeUniqueness(): void
    {
        try {
            $this->workflows->saveWorkflow([
                'name' => '无效流程', 'code' => 'invalid', 'schema' => ['nodes' => []],
            ], (int) $this->applicant->id);
            $this->fail('没有审批节点的流程应被拒绝');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('审批节点', $e->getMessage());
        }

        $data = $this->definition([[(int) $this->approver1->id]]);
        $workflow = $this->workflows->saveWorkflow($data, (int) $this->applicant->id);
        $this->assertGreaterThan(0, $workflow->id);
        $this->assertSame([(int) $this->approver1->id], $workflow->schema['nodes'][0]['approver_ids']);

        try {
            $this->workflows->saveWorkflow($data, (int) $this->applicant->id);
            $this->fail('重复的流程标识应被拒绝');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('已存在', $e->getMessage());
        }

        // 更新自己不会撞唯一键
        $data['name'] = '改名后的流程';
        $updated = $this->workflows->saveWorkflow($data, (int) $this->applicant->id, (int) $workflow->id);
        $this->assertSame('改名后的流程', $updated->name);
    }

    public function testStartApproveFlowMovesThroughNodesAndNotifies(): void
    {
        $workflow = $this->workflows->saveWorkflow($this->definition([
            [(int) $this->approver1->id],
            [(int) $this->approver2->id],
        ]), (int) $this->applicant->id);

        $instance = $this->workflows->start((int) $workflow->id, $this->applicant, ['title' => '请假三天']);
        $this->assertSame(WorkflowInstance::STATUS_PENDING, (int) $instance->status);
        $this->assertSame(0, (int) $instance->current_step);
        $this->assertSame(1, $this->todoCount($this->approver1));
        $this->assertSame(0, $this->todoCount($this->approver2));

        // 必填字段在服务端也要校验
        try {
            $this->workflows->start((int) $workflow->id, $this->applicant, []);
            $this->fail('缺少必填字段应被拒绝');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('标题', $e->getMessage());
        }

        $task1 = $this->pendingTask((int) $instance->id, (int) $this->approver1->id);
        $this->workflows->handle((int) $task1->id, $this->approver1, 'approve', '同意');
        $instance->refresh();
        $this->assertSame(1, (int) $instance->current_step);
        $this->assertSame(0, $this->todoCount($this->approver1));
        $this->assertSame(1, $this->todoCount($this->approver2));

        $task2 = $this->pendingTask((int) $instance->id, (int) $this->approver2->id);
        $this->workflows->handle((int) $task2->id, $this->approver2, 'approve');
        $instance->refresh();
        $this->assertSame(WorkflowInstance::STATUS_APPROVED, (int) $instance->status);
        $this->assertNotNull($instance->finished_at);

        // 两个审批人的「我已审批」各一条，不因同实例多节点而重复
        $this->assertSame(1, $this->workflows->paginateInstances((int) $this->approver1->id, 'done', 1, 20)['total']);
        $this->assertSame(1, $this->workflows->paginateInstances((int) $this->approver2->id, 'done', 1, 20)['total']);

        // 申请人收到终审通知
        $notified = Notification::query()->where('user_id', $this->applicant->id)
            ->where('title', 'like', '%已通过%')->count();
        $this->assertGreaterThanOrEqual(1, $notified);

        $detail = $this->workflows->detail((int) $instance->id, (int) $this->applicant->id);
        $this->assertCount(3, $detail['logs'], '提交 + 两次同意应有三条流转日志');
        $this->assertSame('提交申请', $detail['logs'][0]->comment);
    }

    public function testOrSignPassesOnFirstApproval(): void
    {
        $definition = $this->definition([[(int) $this->approver1->id, (int) $this->approver2->id]], 'orsign');
        $definition['schema']['nodes'][0]['type'] = 'or';
        $workflow = $this->workflows->saveWorkflow($definition, (int) $this->applicant->id);

        $instance = $this->workflows->start((int) $workflow->id, $this->applicant, ['title' => '或签测试']);
        $this->assertSame(2, (int) WorkflowTask::query()->where('instance_id', $instance->id)->where('status', 0)->count());

        // 或签：一人同意即通过，另一人的待办被取消，流程结束
        $task = $this->pendingTask((int) $instance->id, (int) $this->approver1->id);
        $this->workflows->handle((int) $task->id, $this->approver1, 'approve');
        $instance->refresh();
        $this->assertSame(WorkflowInstance::STATUS_APPROVED, (int) $instance->status);
        $this->assertSame(0, (int) WorkflowTask::query()->where('instance_id', $instance->id)->where('status', 0)->count());
    }

    public function testCcAndConditionNodesAutoAdvance(): void
    {
        // 节点0：抄送（无需审批）→ 节点1：条件（amount>100 跳到节点3）→ 节点2：被跳过 → 节点3：审批
        $definition = $this->definition([[], [], [], [(int) $this->approver2->id]], 'visual');
        $definition['schema']['fields'][] = ['field' => 'amount', 'label' => '金额', 'type' => 'number', 'required' => false];
        $definition['schema']['nodes'][0] = ['name' => '抄送', 'type' => 'cc', 'approver_ids' => [(int) $this->approver1->id]];
        $definition['schema']['nodes'][1] = [
            'name' => '金额条件', 'type' => 'condition', 'approver_ids' => [],
            'condition' => ['field' => 'amount', 'operator' => 'gt', 'value' => '100', 'target' => 3],
        ];
        $definition['schema']['nodes'][2] = ['name' => '普通审批（应跳过）', 'type' => 'approval', 'approver_ids' => [(int) $this->approver1->id]];
        $definition['schema']['nodes'][3] = ['name' => '高额审批', 'type' => 'approval', 'approver_ids' => [(int) $this->approver2->id]];
        $workflow = $this->workflows->saveWorkflow($definition, (int) $this->applicant->id);

        $instance = $this->workflows->start((int) $workflow->id, $this->applicant, ['title' => '条件测试', 'amount' => 500]);
        // 应直接落到节点3（approver2），approver1 只有抄送通知、无待办
        $this->assertSame(3, (int) $instance->current_step);
        $this->assertSame(0, $this->todoCount($this->approver1));
        $this->assertSame(1, $this->todoCount($this->approver2));
    }

    public function testRejectCancelsPendingTasksAndWithdrawEndsInstance(): void
    {
        // 同一节点两个审批人（会签）：任一人驳回，整单结束
        $workflow = $this->workflows->saveWorkflow($this->definition([
            [(int) $this->approver1->id, (int) $this->approver2->id],
        ]), (int) $this->applicant->id);
        $instance = $this->workflows->start((int) $workflow->id, $this->applicant, ['title' => '驳回测试']);
        $this->assertSame(2, (int) WorkflowTask::query()->where('instance_id', $instance->id)->where('status', 0)->count());

        $task = $this->pendingTask((int) $instance->id, (int) $this->approver1->id);
        $this->workflows->handle((int) $task->id, $this->approver1, 'reject', '不批准');
        $instance->refresh();
        $this->assertSame(WorkflowInstance::STATUS_REJECTED, (int) $instance->status);
        $this->assertSame(0, (int) WorkflowTask::query()->where('instance_id', $instance->id)->where('status', 0)->count());
        $this->assertGreaterThanOrEqual(1, Notification::query()->where('user_id', $this->applicant->id)
            ->where('title', 'like', '%已驳回%')->count());

        // 撤回
        $instance2 = $this->workflows->start((int) $workflow->id, $this->applicant, ['title' => '撤回测试']);
        $this->workflows->withdraw((int) $instance2->id, $this->applicant);
        $instance2->refresh();
        $this->assertSame(WorkflowInstance::STATUS_WITHDRAWN, (int) $instance2->status);
        $this->assertSame(0, (int) WorkflowTask::query()->where('instance_id', $instance2->id)->where('status', 0)->count());

        try {
            $this->workflows->withdraw((int) $instance2->id, $this->outsider);
            $this->fail('非申请人不能撤回');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('本人', $e->getMessage());
        }
    }

    public function testDetailIsolationAndAvailableExcludesDisabled(): void
    {
        $workflow = $this->workflows->saveWorkflow($this->definition([[(int) $this->approver1->id]]), (int) $this->applicant->id);
        $instance = $this->workflows->start((int) $workflow->id, $this->applicant, ['title' => '隐私申请']);

        try {
            $this->workflows->detail((int) $instance->id, (int) $this->outsider->id);
            $this->fail('无关用户不能查看申请详情');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('无权', $e->getMessage());
        }

        $asManager = $this->workflows->detail((int) $instance->id, (int) $this->outsider->id, true);
        $this->assertSame((int) $instance->id, (int) $asManager['instance']->id);

        $this->assertCount(1, $this->workflows->available());
        $workflow->status = 0;
        $workflow->save();
        $this->assertCount(0, $this->workflows->available());
    }

    public function testHttpUsePermissionAllowsLaunchForRegularUser(): void
    {
        // 默认 user 角色没有 workflow.use，接口应拒绝
        $token = $this->login(self::PREFIX . 'applicant');
        $denied = $this->get('/api/workflow/available', [], ['Authorization' => 'Bearer ' . $token]);
        $this->assertNotSame(0, $denied['code'], '没有 workflow.use 不能拉取可发起流程');

        // 临时授予 workflow.use，验证普通用户也能发起（修复「入口只在管理区」）
        $roleId = $this->roleId('user');
        $original = $this->rbac->rolePermissionIds($roleId);
        $usePermissionId = $this->permissionId('workflow.use');
        $this->assertNotNull($usePermissionId, '权限树里应有 workflow.use');
        $this->rbac->syncRolePermissions($roleId, array_merge($original, [$usePermissionId]));

        try {
            $workflow = $this->workflows->saveWorkflow($this->definition([[(int) $this->approver1->id]]), (int) $this->applicant->id);
            $token = $this->login(self::PREFIX . 'applicant');
            $headers = ['Authorization' => 'Bearer ' . $token];

            $available = $this->get('/api/workflow/available', [], $headers);
            $this->assertSame(0, $available['code']);
            $this->assertGreaterThanOrEqual(1, count($available['data']));

            $started = $this->json('/api/workflow/instances/' . $workflow->id, [
                'data' => ['title' => 'HTTP 发起'],
            ], $headers);
            $this->assertSame(0, $started['code'], '有 workflow.use 的普通用户应能发起');
            $this->assertSame('HTTP 发起', $started['data']['data']['title']);
        } finally {
            $this->rbac->syncRolePermissions($roleId, $original);
        }
    }

    /**
     * @param array<int, array<int, int>> $nodeApprovers
     * @return array<string, mixed>
     */
    private function definition(array $nodeApprovers, string $code = 'leave'): array
    {
        $nodes = [];
        foreach ($nodeApprovers as $approvers) {
            $nodes[] = [
                'name' => '审批节点',
                'approver_ids' => array_values(array_map('intval', $approvers)),
            ];
        }

        return [
            'name' => '请假审批',
            'code' => $code,
            'description' => '测试流程',
            'status' => 1,
            'schema' => [
                'fields' => [['field' => 'title', 'label' => '标题', 'type' => 'input', 'required' => true]],
                'nodes' => $nodes,
            ],
        ];
    }

    private function createUser(string $suffix): User
    {
        return User::query()->create([
            'username' => self::PREFIX . $suffix,
            'password' => password_hash('pass123456', PASSWORD_BCRYPT),
            'nickname' => 'wf-' . $suffix,
            'email' => '',
            'role' => 'user',
            'status' => 1,
        ]);
    }

    private function todoCount(User $user): int
    {
        return (int) $this->workflows->paginateInstances((int) $user->id, 'todo', 1, 20)['total'];
    }

    private function pendingTask(int $instanceId, int $approverId): WorkflowTask
    {
        /** @var null|WorkflowTask $task */
        $task = WorkflowTask::query()->where('instance_id', $instanceId)
            ->where('approver_id', $approverId)->where('status', 0)->first();
        $this->assertNotNull($task);

        return $task;
    }

    private function login(string $username): string
    {
        $resp = $this->json('/api/auth/login', ['username' => $username, 'password' => 'pass123456']);
        $this->assertSame(0, $resp['code'], '登录应成功：' . ($resp['message'] ?? ''));

        return (string) $resp['data']['access_token'];
    }

    private function roleId(string $code): int
    {
        foreach ($this->rbac->listRoles()['items'] as $role) {
            if (($role['code'] ?? null) === $code) {
                return (int) $role['id'];
            }
        }
        $this->fail('找不到角色：' . $code);
    }

    private function permissionId(string $code): ?int
    {
        $walk = static function (array $nodes, string $code) use (&$walk): ?int {
            foreach ($nodes as $node) {
                if (($node['code'] ?? null) === $code) {
                    return (int) $node['id'];
                }
                $found = $walk($node['children'] ?? [], $code);
                if ($found !== null) {
                    return $found;
                }
            }

            return null;
        };

        return $walk($this->rbac->permissionTree()['items'], $code);
    }

    private function cleanup(): void
    {
        /** @var array<int, int> $userIds */
        $userIds = User::query()->where('username', 'like', self::PREFIX . '%')->pluck('id')->all();
        if ($userIds !== []) {
            $instanceIds = WorkflowInstance::query()->whereIn('applicant_id', $userIds)->pluck('id')->all();
            Db::table('workflow_logs')->whereIn('instance_id', $instanceIds)->delete();
            WorkflowTask::query()->whereIn('instance_id', $instanceIds)->delete();
            WorkflowInstance::query()->whereIn('id', $instanceIds)->delete();
            Workflow::query()->whereIn('created_by', $userIds)->delete();
            Notification::query()->whereIn('user_id', $userIds)->delete();

            $tokens = ApplicationContext::getContainer()->get(TokenService::class);
            foreach ($userIds as $userId) {
                $tokens->revokeAllForUser($userId);
            }
            User::query()->whereIn('id', $userIds)->delete();
        }
    }
}
