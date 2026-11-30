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
use App\Model\DictItem;
use App\Model\DictType;
use Psr\Http\Message\ResponseInterface;

/**
 * 数据字典模块（scope: dicts.read）。
 *
 * 按编码下发启用字典项，供外部系统下拉框 / 状态映射使用。
 */
class DictController extends AbstractOpenApiController
{
    /**
     * GET /open/v1/dicts/{code}：按编码取字典。
     */
    public function data(string $code): ResponseInterface
    {
        /** @var null|DictType $type */
        $type = DictType::query()
            ->where('code', $code)
            ->where('status', 1)
            ->first(['id', 'name', 'code', 'description']);

        if ($type === null) {
            return $this->notFound('字典不存在或已停用');
        }

        /** @var array<int, DictItem> $items */
        $items = DictItem::query()
            ->where('type_id', $type->id)
            ->where('status', 1)
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['label', 'value', 'remark']);

        return ApiResponse::success([
            'code' => $type->code,
            'name' => $type->name,
            'description' => $type->description,
            'items' => $items,
        ]);
    }
}
