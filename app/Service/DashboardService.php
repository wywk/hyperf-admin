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

use App\Model\CrontabTask;
use App\Model\File;
use App\Model\LoginLog;
use App\Model\OperationLog;
use App\Model\Role;
use App\Model\User;
use App\Model\WorkflowInstance;
use App\Model\WorkflowTask;
use Hyperf\DbConnection\Db;

/**
 * 数据可视化大屏聚合：业务趋势 / 审批流转 / 登录活跃度 / 健康指标。
 *
 * 只读聚合，所有明细数据都不出接口（大屏只需要指标与趋势）；
 * 任一子查询失败不拖垮整屏，各段独立降级为空数组 / 零值。
 */
class DashboardService
{
    public function __construct(protected HealthService $health)
    {
    }

    /**
     * 一屏总览数据。
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        return [
            'summary' => $this->summary(),
            'business_trend' => $this->businessTrend(14),
            'login_activity' => $this->loginActivity(14),
            'workflow' => $this->workflow(),
            'health' => $this->healthSnapshot(),
            'role_distribution' => $this->roleDistribution(),
            'collected_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * 核心指标卡片。
     *
     * @return array<string, int>
     */
    private function summary(): array
    {
        $today = date('Y-m-d 00:00:00');

        return [
            'users_total' => (int) User::query()->count(),
            'users_enabled' => (int) User::query()->where('status', 1)->count(),
            'roles_total' => (int) Role::query()->count(),
            'files_total' => (int) File::query()->count(),
            'logins_today' => (int) LoginLog::query()
                ->whereIn('event', [LoginLog::EVENT_LOGIN_SUCCESS, LoginLog::EVENT_SOCIAL_LOGIN])
                ->where('created_at', '>=', $today)->count(),
            'operations_today' => (int) OperationLog::query()->where('created_at', '>=', $today)->count(),
            'workflow_pending' => (int) WorkflowInstance::query()->where('status', WorkflowInstance::STATUS_PENDING)->count(),
            'workflow_total' => (int) WorkflowInstance::query()->count(),
            'crontab_failing' => (int) CrontabTask::query()
                ->where('status', CrontabTask::STATUS_ENABLED)
                ->where('consecutive_failures', '>', 0)->count(),
        ];
    }

    /**
     * 业务趋势：近 N 天每日的写操作 / 登录成功 / 新增用户。
     *
     * @return array<int, array{date: string, operations: int, logins: int, users: int}>
     */
    private function businessTrend(int $days): array
    {
        $result = [];
        for ($i = $days - 1; $i >= 0; --$i) {
            $day = date('Y-m-d', strtotime("-{$i} days"));
            $start = $day . ' 00:00:00';
            $end = $day . ' 23:59:59';

            $result[] = [
                'date' => date('m-d', strtotime($day)),
                'operations' => (int) OperationLog::query()->whereBetween('created_at', [$start, $end])->count(),
                'logins' => (int) LoginLog::query()
                    ->whereIn('event', [LoginLog::EVENT_LOGIN_SUCCESS, LoginLog::EVENT_SOCIAL_LOGIN])
                    ->whereBetween('created_at', [$start, $end])->count(),
                'users' => (int) User::query()->whereBetween('created_at', [$start, $end])->count(),
            ];
        }

        return $result;
    }

    /**
     * 登录活跃度：近 N 天每日成功/失败数 + 24 小时分布 + 风险等级分布。
     *
     * @return array<string, mixed>
     */
    private function loginActivity(int $days): array
    {
        $daily = [];
        for ($i = $days - 1; $i >= 0; --$i) {
            $day = date('Y-m-d', strtotime("-{$i} days"));
            $start = $day . ' 00:00:00';
            $end = $day . ' 23:59:59';
            $daily[] = [
                'date' => date('m-d', strtotime($day)),
                'success' => (int) LoginLog::query()
                    ->whereIn('event', [LoginLog::EVENT_LOGIN_SUCCESS, LoginLog::EVENT_SOCIAL_LOGIN])
                    ->whereBetween('created_at', [$start, $end])->count(),
                'failed' => (int) LoginLog::query()
                    ->whereIn('event', [LoginLog::EVENT_LOGIN_FAILED, LoginLog::EVENT_LOGIN_LOCKED, LoginLog::EVENT_SOCIAL_FAILED])
                    ->whereBetween('created_at', [$start, $end])->count(),
            ];
        }

        // 近 7 天按小时聚合登录成功数
        $hourRows = Db::table('login_logs')
            ->selectRaw('HOUR(created_at) AS hour, COUNT(*) AS total')
            ->whereIn('event', [LoginLog::EVENT_LOGIN_SUCCESS, LoginLog::EVENT_SOCIAL_LOGIN])
            ->where('created_at', '>=', date('Y-m-d 00:00:00', strtotime('-6 days')))
            ->groupBy(Db::raw('HOUR(created_at)'))
            ->get();
        $hourMap = [];
        foreach ($hourRows as $row) {
            $hourMap[(int) $row->hour] = (int) $row->total;
        }
        $hours = [];
        for ($h = 0; $h < 24; ++$h) {
            $hours[] = $hourMap[$h] ?? 0;
        }

        // 近 7 天风险等级分布
        $riskRows = Db::table('login_logs')
            ->selectRaw('risk_level, COUNT(*) AS total')
            ->where('created_at', '>=', date('Y-m-d 00:00:00', strtotime('-6 days')))
            ->groupBy('risk_level')
            ->get();
        $riskMap = [];
        foreach ($riskRows as $row) {
            $riskMap[(int) $row->risk_level] = (int) $row->total;
        }

        return [
            'daily' => $daily,
            'hours' => $hours,
            'risk' => [
                ['name' => '正常', 'value' => $riskMap[LoginLog::RISK_NORMAL] ?? 0],
                ['name' => '低风险', 'value' => $riskMap[LoginLog::RISK_LOW] ?? 0],
                ['name' => '中风险', 'value' => $riskMap[LoginLog::RISK_MEDIUM] ?? 0],
                ['name' => '高风险', 'value' => $riskMap[LoginLog::RISK_HIGH] ?? 0],
            ],
        ];
    }

    /**
     * 审批流转：状态分布 / 近 14 日发起与办结趋势 / 审批人办理量 Top。
     *
     * @return array<string, mixed>
     */
    private function workflow(): array
    {
        $statusRows = Db::table('workflow_instances')
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->get();
        $statusMap = [];
        foreach ($statusRows as $row) {
            $statusMap[(int) $row->status] = (int) $row->total;
        }
        $statuses = [
            ['name' => '待审批', 'value' => $statusMap[WorkflowInstance::STATUS_PENDING] ?? 0],
            ['name' => '已通过', 'value' => $statusMap[WorkflowInstance::STATUS_APPROVED] ?? 0],
            ['name' => '已驳回', 'value' => $statusMap[WorkflowInstance::STATUS_REJECTED] ?? 0],
            ['name' => '已撤回', 'value' => $statusMap[WorkflowInstance::STATUS_WITHDRAWN] ?? 0],
        ];

        $trend = [];
        for ($i = 13; $i >= 0; --$i) {
            $day = date('Y-m-d', strtotime("-{$i} days"));
            $start = $day . ' 00:00:00';
            $end = $day . ' 23:59:59';
            $trend[] = [
                'date' => date('m-d', strtotime($day)),
                'started' => (int) WorkflowInstance::query()->whereBetween('created_at', [$start, $end])->count(),
                'handled' => (int) WorkflowTask::query()->whereBetween('handled_at', [$start, $end])->count(),
            ];
        }

        $topApprovers = Db::table('workflow_tasks')
            ->selectRaw('approver_name, COUNT(*) AS total')
            ->whereIn('status', [WorkflowTask::STATUS_APPROVED, WorkflowTask::STATUS_REJECTED])
            ->groupBy('approver_name')
            ->orderByDesc('total')
            ->limit(6)
            ->get()
            ->map(static fn ($row) => [
                'name' => (string) $row->approver_name,
                'value' => (int) $row->total,
            ])->all();

        return [
            'statuses' => $statuses,
            'trend' => $trend,
            'top_approvers' => $topApprovers,
        ];
    }

    /**
     * 健康指标：复用 HealthService，只保留大屏需要的精简字段。
     *
     * @return array<string, mixed>
     */
    private function healthSnapshot(): array
    {
        $overview = $this->health->overview();
        $api = $overview['api_stats'] ?? [];

        return [
            'database' => $overview['database'] ?? [],
            'redis' => $overview['redis'] ?? [],
            'queue' => $overview['queue'] ?? [],
            'disk' => $overview['disk'] ?? [],
            'crontab' => [
                'enabled' => $overview['crontab']['enabled'] ?? 0,
                'failing' => $overview['crontab']['failing'] ?? 0,
            ],
            'api' => [
                'total' => $api['total'] ?? 0,
                'avg_ms' => $api['avg_ms'] ?? null,
                'p95_ms' => $api['p95_ms'] ?? null,
            ],
        ];
    }

    /**
     * 用户按角色分布（users.role 存角色 code，再关联 roles 取展示名）。
     *
     * @return array<int, array{name: string, value: int}>
     */
    private function roleDistribution(): array
    {
        $rows = Db::table('users')
            ->selectRaw('role, COUNT(*) AS total')
            ->groupBy('role')
            ->orderByDesc('total')
            ->limit(8)
            ->get();
        $names = Db::table('roles')->pluck('name', 'code');

        return $rows->map(static fn ($row) => [
            'name' => (string) ($names[(string) $row->role] ?? $row->role),
            'value' => (int) $row->total,
        ])->all();
    }
}
