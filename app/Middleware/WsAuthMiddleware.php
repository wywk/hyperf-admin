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

namespace App\Middleware;

use App\Common\ApiCode;
use App\Exception\BusinessException;
use App\Model\User;
use App\Service\TokenService;
use App\Support\Jwt;
use Hyperf\WebSocketServer\Context as WsContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * WebSocket 握手鉴权：浏览器原生 WebSocket 无法自定义 Authorization 头，
 * 因此 token 通过查询参数 ?token=<access_token> 传递。
 *
 * 校验逻辑与 AuthMiddleware 保持一致（access token + 两级吊销 + 用户启用状态），
 * 通过后把 user / user_id 写入 WsContext，控制器在 onOpen 里读取。
 */
class WsAuthMiddleware implements MiddlewareInterface
{
    public function __construct(protected TokenService $tokenService)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $query = $request->getQueryParams();
        $token = trim((string) ($query['token'] ?? ''));
        if ($token === '') {
            throw new BusinessException(ApiCode::UNAUTHORIZED, '未登录，请先登录');
        }

        try {
            $payload = Jwt::parse($token, Jwt::TYPE_ACCESS);
        } catch (Throwable) {
            throw new BusinessException(ApiCode::UNAUTHORIZED, '登录状态无效或已过期');
        }

        if ($this->tokenService->isRevoked((string) ($payload['jti'] ?? ''))
            || $this->tokenService->isFamilyRevoked((string) ($payload['fid'] ?? ''))) {
            throw new BusinessException(ApiCode::UNAUTHORIZED, '登录状态已失效，请重新登录');
        }

        $userId = (int) ($payload['sub'] ?? 0);
        /** @var null|User $user */
        $user = $userId > 0 ? User::query()->find($userId) : null;
        if ($user === null || ! $user->isEnabled()) {
            throw new BusinessException(ApiCode::UNAUTHORIZED, '用户不存在或已被禁用');
        }

        WsContext::set('user_id', $userId);
        WsContext::set('user', $user);
        WsContext::set('token_payload', $payload);

        return $handler->handle(
            $request->withAttribute('user_id', $userId)
                ->withAttribute('user', $user)
        );
    }
}
