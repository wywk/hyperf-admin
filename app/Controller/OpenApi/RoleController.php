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
use App\Model\Role;
use Psr\Http\Message\ResponseInterface;

/**
 * 角色模块（scope: roles.read）。
 *
 * 只返回角色基础信息，不下发权限点与数据范围，避免对外泄露授权细节。
 */
class RoleController extends AbstractOpenApiController
{
    private const FIELDS = ['id', 'code', 'name', 'description', 'sort'];

    /**
     * GET /open/v1/roles：角色列表。
     */
    public function index(): ResponseInterface
    {
        $rows = Role::query()
            ->orderBy('sort')
            ->orderBy('id')
            ->get(self::FIELDS);

        return ApiResponse::success(['items' => $rows]);
    }
}
