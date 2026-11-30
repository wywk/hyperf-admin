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
use App\Service\ConfigService;
use App\Service\Social\SocialAuthService;
use App\Support\ClientIp;
use App\Swagger\Attributes\SwBody;
use App\Swagger\Attributes\SwGet;
use App\Swagger\Attributes\SwPost;
use App\Swagger\Attributes\SwProp;
use App\Swagger\Attributes\SwQuery;
use App\Swagger\Attributes\SwResp;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Validation\Contract\ValidatorFactoryInterface;
use OpenApi\Attributes\Property;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 第三方登录：GitHub / 企业微信 OAuth + LDAP 表单直连。
 */
class SocialAuthController extends AbstractController
{
    #[Inject]
    protected ValidatorFactoryInterface $validatorFactory;

    public function __construct(
        protected SocialAuthService $social,
        protected ConfigService $config,
    ) {
    }

    /**
     * GET /api/auth/social/providers：已启用的第三方渠道（登录页渲染按钮）。
     */
    #[SwGet(
        path: '/api/auth/social/providers',
        operationId: 'socialProviders',
        summary: '已启用的第三方登录渠道',
        tag: '认证',
        auth: false,
        responses: [new SwResp(desc: '渠道列表', props: [
            new Property(property: 'data', type: 'object'),
        ])],
    )]
    public function providers(): ResponseInterface
    {
        return ApiResponse::success(['providers' => $this->social->publicProviders()]);
    }

    /**
     * GET /api/auth/social/{provider}/redirect：生成授权跳转地址。
     */
    #[SwGet(
        path: '/api/auth/social/{provider}/redirect',
        operationId: 'socialRedirect',
        summary: '第三方登录授权跳转地址',
        tag: '认证',
        auth: false,
        params: [new SwQuery('redirect_uri', desc: '授权后回跳地址（后端 callback 完整 URL）')],
    )]
    public function redirect(string $provider, ServerRequestInterface $request): ResponseInterface
    {
        $redirectUri = trim((string) ($request->getQueryParams()['redirect_uri'] ?? ''));
        if ($redirectUri === '') {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '缺少 redirect_uri');
        }

        return ApiResponse::success(['url' => $this->social->redirect($provider, $redirectUri)]);
    }

    /**
     * GET /api/auth/social/{provider}/callback：OAuth 回调，签发一次性 ticket 后 302 回前端。
     */
    public function callback(string $provider, ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();
        $code = (string) ($params['code'] ?? '');
        $state = (string) ($params['state'] ?? '');
        if ($code === '' || $state === '') {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '回调缺少 code 或 state');
        }

        $frontendUrl = rtrim($this->frontendUrl(), '/');
        try {
            $result = $this->social->handleCallback($provider, $code, $state, ClientIp::fromRequest($request), '');
            $target = $frontendUrl . '/login?social_ticket=' . urlencode($result['ticket']);
        } catch (BusinessException $e) {
            // 失败也回前端，带错误信息展示
            $target = $frontendUrl . '/login?social_error=' . urlencode($e->getMessage());
        }

        return $this->response->redirect($target, 302);
    }

    /**
     * POST /api/auth/social/ticket：用一次性 ticket 换正式 token 对。
     */
    #[SwPost(
        path: '/api/auth/social/ticket',
        operationId: 'socialTicket',
        summary: '第三方登录 ticket 换 token',
        tag: '认证',
        auth: false,
        body: new SwBody(props: [new SwProp('ticket', desc: '回调签发的一次性凭证')], requiredProps: ['ticket']),
    )]
    public function ticket(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array) json_decode((string) $request->getBody(), true);
        $ticket = trim((string) ($body['ticket'] ?? ''));
        if ($ticket === '') {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '缺少 ticket');
        }

        return ApiResponse::success($this->social->consumeTicket($ticket, ClientIp::fromRequest($request), ''));
    }

    /**
     * POST /api/auth/ldap-login：LDAP 账号密码直连登录。
     */
    #[SwPost(
        path: '/api/auth/ldap-login',
        operationId: 'ldapLogin',
        summary: 'LDAP 登录',
        tag: '认证',
        auth: false,
        errors: [401, 422],
        body: new SwBody(
            props: [
                new SwProp('username', desc: 'LDAP 账号', example: 'zhang.san'),
                new SwProp('password', desc: 'LDAP 密码'),
            ],
            requiredProps: ['username', 'password'],
        ),
    )]
    public function ldapLogin(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array) json_decode((string) $request->getBody(), true);
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        return ApiResponse::success($this->social->ldapLogin($username, $password, ClientIp::fromRequest($request), ''));
    }

    /**
     * 前端站点地址：回调后 302 回登录页用（配置中心 frontend_url）。
     */
    private function frontendUrl(): string
    {
        return $this->config->string('frontend_url', 'http://localhost:5173');
    }
}
