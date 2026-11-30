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
use App\Model\Notification;
use App\Service\NotificationService;
use Hyperf\Di\Annotation\Inject;
use Psr\Http\Message\ResponseInterface;

/**
 * 通知模块（scope: notifications.push）。
 */
class NotificationController extends AbstractOpenApiController
{
    #[Inject]
    protected NotificationService $notification;

    /**
     * POST /open/v1/notifications：向指定用户推送站内通知。
     */
    public function push(): ResponseInterface
    {
        $body = $this->jsonBody();
        $userIds = array_map(intval(...), (array) ($body['user_ids'] ?? []));
        $title = trim((string) ($body['title'] ?? ''));
        $content = trim((string) ($body['content'] ?? ''));
        $level = (string) ($body['level'] ?? Notification::LEVEL_INFO);

        if ($userIds === [] || $title === '') {
            return $this->validationFail('user_ids 与 title 必填');
        }
        if (! in_array($level, [Notification::LEVEL_INFO, Notification::LEVEL_WARNING, Notification::LEVEL_ERROR], true)) {
            return $this->validationFail('level 仅支持 info / warn / error');
        }

        $this->notification->pushMany(
            $userIds,
            mb_substr($title, 0, 128),
            mb_substr($content, 0, 1000),
            Notification::TYPE_SYSTEM,
            $level
        );

        return ApiResponse::success(['pushed' => count(array_unique($userIds))]);
    }
}
