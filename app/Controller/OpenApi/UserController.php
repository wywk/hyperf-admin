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
use App\Model\User;
use Psr\Http\Message\ResponseInterface;

/**
 * 用户模块（scope: users.read）。
 *
 * 仅暴露字段白名单，绝不返回密码、TOTP 密钥、登录风控字段等敏感数据。
 */
class UserController extends AbstractOpenApiController
{
    private const FIELDS = ['id', 'username', 'nickname', 'email', 'dept_id', 'status', 'created_at'];

    /**
     * GET /open/v1/users：启用用户分页列表。
     */
    public function index(): ResponseInterface
    {
        [$page, $pageSize] = $this->pagination();

        $query = User::query()->where('status', 1);
        $total = (clone $query)->count();
        $rows = $query->orderBy('id', 'asc')
            ->forPage($page, $pageSize)
            ->get(self::FIELDS);

        return ApiResponse::success([
            'items' => $rows,
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
        ]);
    }

    /**
     * GET /open/v1/users/{id}：启用用户详情。
     */
    public function show(int $id): ResponseInterface
    {
        $user = User::query()->where('status', 1)->find($id, self::FIELDS);
        if ($user === null) {
            return $this->notFound('用户不存在或已停用');
        }

        return ApiResponse::success($user);
    }
}
