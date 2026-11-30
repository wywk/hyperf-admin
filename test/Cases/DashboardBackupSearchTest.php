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
use App\Model\User;
use App\Service\BackupService;
use App\Service\DashboardService;
use App\Service\SearchService;
use Hyperf\Context\ApplicationContext;
use Hyperf\Testing\TestCase;

/**
 * @internal
 * @coversNothing
 */
class DashboardBackupSearchTest extends TestCase
{
    public function testDashboardOverviewHasAllSections(): void
    {
        /** @var DashboardService $service */
        $service = ApplicationContext::getContainer()->get(DashboardService::class);
        $data = $service->overview();

        foreach (['summary', 'business_trend', 'login_activity', 'workflow', 'health', 'role_distribution', 'collected_at'] as $key) {
            $this->assertArrayHasKey($key, $data, "大屏缺少 {$key} 分区");
        }

        $this->assertCount(14, $data['business_trend'], '业务趋势应为近 14 日');
        $this->assertCount(24, $data['login_activity']['hours'], '登录时段应为 24 小时');
        $this->assertCount(4, $data['login_activity']['risk'], '风险等级应为 4 档');
        $this->assertCount(4, $data['workflow']['statuses'], '审批状态应为 4 类');
        $this->assertArrayHasKey('p95_ms', $data['health']['api']);
        $this->assertArrayHasKey('users_total', $data['summary']);
    }

    public function testBackupCreateListReadAndDelete(): void
    {
        /** @var BackupService $service */
        $service = ApplicationContext::getContainer()->get(BackupService::class);

        $created = $service->create();
        $this->assertStringEndsWith('.sql', $created['name']);
        $this->assertGreaterThan(0, $created['tables'], '备份应包含数据表');
        $this->assertGreaterThan(0, $created['size']);

        $content = $service->read($created['name']);
        $this->assertStringContainsString('CREATE TABLE', $content, '备份应含建表语句');
        $this->assertStringContainsString('INSERT INTO', $content, '备份应含数据插入语句');

        $names = array_column($service->index(), 'name');
        $this->assertContains($created['name'], $names, '新备份应出现在列表');

        $service->delete($created['name']);
        $names = array_column($service->index(), 'name');
        $this->assertNotContains($created['name'], $names, '删除后不应再出现');
    }

    public function testBackupRejectsPathTraversal(): void
    {
        /** @var BackupService $service */
        $service = ApplicationContext::getContainer()->get(BackupService::class);

        $this->expectException(BusinessException::class);
        $service->read('../../etc/passwd');
    }

    public function testBackupRestoreRoundTrip(): void
    {
        /** @var BackupService $service */
        $service = ApplicationContext::getContainer()->get(BackupService::class);

        // 用刚生成的快照恢复，数据一致，安全
        $created = $service->create();
        try {
            $result = $service->restore($created['name']);
            $this->assertGreaterThan(0, $result['tables'], '恢复应重建数据表');
        } finally {
            $service->delete($created['name']);
        }

        // 恢复后用户表仍可正常查询，证明链路未破坏
        $this->assertGreaterThan(0, User::query()->count());
    }

    public function testGlobalSearchReturnsGroupedResults(): void
    {
        /** @var SearchService $service */
        $service = ApplicationContext::getContainer()->get(SearchService::class);
        $groups = $service->search('admin');

        $types = array_column($groups, 'type');
        foreach (['user', 'menu', 'oplog', 'loginlog', 'file'] as $type) {
            $this->assertContains($type, $types, "搜索结果应包含 {$type} 分组");
        }

        // 命中用户分组里应能看到 admin
        $userGroup = null;
        foreach ($groups as $group) {
            if ($group['type'] === 'user') {
                $userGroup = $group;
                break;
            }
        }
        $this->assertNotNull($userGroup);
        $this->assertNotEmpty($userGroup['items'], '应能搜到 admin 相关用户');
        $texts = array_map(
            static fn ($item) => $item['title'] . ' ' . $item['subtitle'],
            $userGroup['items']
        );
        $this->assertTrue(
            (bool) array_filter($texts, static fn ($t) => str_contains($t, 'admin')),
            '用户结果中应包含 admin'
        );
    }
}
