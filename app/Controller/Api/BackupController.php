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
use App\Service\BackupService;
use Psr\Http\Message\ResponseInterface;

/**
 * 数据库备份 / 恢复（权限：backup.view / backup.create / backup.restore / backup.delete）。
 */
class BackupController extends AbstractController
{
    use AuthorizesRequests;

    public function __construct(protected BackupService $service)
    {
    }

    /**
     * GET /api/backups：备份文件列表。
     */
    public function index(): ResponseInterface
    {
        $this->authorize('backup.view');

        return ApiResponse::success(['items' => $this->service->index()]);
    }

    /**
     * POST /api/backups：立即创建备份。
     */
    public function create(): ResponseInterface
    {
        $this->authorize('backup.create');

        return ApiResponse::success($this->service->create(), '备份创建成功');
    }

    /**
     * POST /api/backups/{name}/restore：从指定备份恢复（高危操作）。
     */
    public function restore(string $name): ResponseInterface
    {
        $this->authorize('backup.restore');

        return ApiResponse::success($this->service->restore($name), '恢复完成');
    }

    /**
     * GET /api/backups/{name}/download：下载备份文件。
     */
    public function download(string $name): ResponseInterface
    {
        $this->authorize('backup.view');

        $content = $this->service->read($name);

        return $this->response->raw($content)
            ->withHeader('Content-Type', 'application/sql; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . rawurlencode($name) . '"');
    }

    /**
     * DELETE /api/backups/{name}：删除备份文件。
     */
    public function destroy(string $name): ResponseInterface
    {
        $this->authorize('backup.delete');
        $this->service->delete($name);

        return ApiResponse::success(null, '备份已删除');
    }
}
