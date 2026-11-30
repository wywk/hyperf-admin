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

use App\Common\ApiCode;
use App\Common\ApiResponse;
use App\Controller\AbstractController;
use App\Exception\BusinessException;
use App\Service\SearchService;
use Psr\Http\Message\ResponseInterface;

/**
 * 全局搜索（仅需登录）：结果均为脱敏摘要，每类限量。
 */
class SearchController extends AbstractController
{
    public function __construct(protected SearchService $service)
    {
    }

    /**
     * GET /api/search?q=关键字：按类型分组返回命中项。
     */
    public function search(): ResponseInterface
    {
        $keyword = trim((string) ($this->request->getQueryParams()['q'] ?? ''));
        if (mb_strlen($keyword) < 1 || mb_strlen($keyword) > 64) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '搜索关键字长度需在 1-64 字之间');
        }

        return ApiResponse::success([
            'keyword' => $keyword,
            'groups' => $this->service->search($keyword),
        ]);
    }
}
