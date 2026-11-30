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

namespace App\Controller\OpenApi;

use App\Common\ApiResponse;
use App\Model\Department;
use Psr\Http\Message\ResponseInterface;

/**
 * 部门模块（scope: departments.read）。
 *
 * 返回启用部门的平铺列表（含 parent_id），调用方据此自行组织树结构。
 */
class DepartmentController extends AbstractOpenApiController
{
    private const FIELDS = ['id', 'parent_id', 'name', 'code', 'leader', 'sort'];

    /**
     * GET /open/v1/departments：启用部门列表。
     */
    public function index(): ResponseInterface
    {
        $rows = Department::query()
            ->where('status', Department::STATUS_ENABLED)
            ->orderBy('sort')
            ->orderBy('id')
            ->get(self::FIELDS);

        return ApiResponse::success(['items' => $rows]);
    }
}
