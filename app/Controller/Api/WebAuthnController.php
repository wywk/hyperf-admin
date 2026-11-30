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
use App\Model\User;
use App\Service\WebAuthnService;
use App\Support\ClientIp;
use App\Swagger\Attributes\SwBody;
use App\Swagger\Attributes\SwGet;
use App\Swagger\Attributes\SwPost;
use App\Swagger\Attributes\SwProp;
use App\Swagger\Attributes\SwQuery;
use App\Swagger\Attributes\SwResp;
use Hyperf\Context\Context;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Validation\Contract\ValidatorFactoryInterface;
use Psr\Http\Message\ResponseInterface;

class WebAuthnController extends AbstractController
{
    #[Inject]
    protected ValidatorFactoryInterface $validatorFactory;

    public function __construct(protected WebAuthnService $service)
    {
    }

    /**
     * GET /api/auth/webauthn/options：登录页取认证选项（无需登录）.
     */
    #[SwGet(
        path: '/api/auth/webauthn/options',
        operationId: 'webauthnOptions',
        summary: '获取通行密钥认证选项',
        tag: '认证',
        auth: false,
        params: [new SwQuery('username', desc: '用户名，用于缩小凭据范围')],
        responses: [new SwResp(desc: '{enabled, challenge, rpId, allowCredentials}')]
    )]
    public function options(): ResponseInterface
    {
        $this->injectOrigin();
        $data = $this->validatorFactory->make($this->request->all(), [
            'username' => 'nullable|string|max:64',
        ])->validate();
        $base = $this->service->loginOptions();
        if (! $base['enabled']) {
            return ApiResponse::success($base);
        }

        return ApiResponse::success(array_merge($base, $this->service->authenticationOptions((string) ($data['username'] ?? ''))));
    }

    /**
     * POST /api/auth/webauthn/verify：认证登录（无需登录）.
     */
    #[SwPost(
        path: '/api/auth/webauthn/verify',
        operationId: 'webauthnVerify',
        summary: '通行密钥登录',
        tag: '认证',
        auth: false,
        errors: [401, 403, 422],
        body: new SwBody(props: [
            new SwProp('username', desc: '用户名'),
            new SwProp('id', desc: '凭证 ID（base64url）'),
            new SwProp('clientDataJSON', desc: '客户端数据（base64url）'),
            new SwProp('authenticatorData', desc: '认证器数据（base64url）'),
            new SwProp('signature', desc: '签名（base64url）'),
        ], requiredProps: ['username', 'id', 'clientDataJSON', 'authenticatorData', 'signature']),
        responses: [new SwResp(desc: '登录成功，返回 token 对')]
    )]
    public function verify(): ResponseInterface
    {
        $this->injectOrigin();
        $data = $this->validatorFactory->make($this->request->all(), [
            'username' => 'required|string|max:64',
            'id' => 'required|string',
            'clientDataJSON' => 'required|string',
            'authenticatorData' => 'required|string',
            'signature' => 'required|string',
        ])->validate();

        $result = $this->service->authenticate($data, $this->clientIp(), $this->userAgent());

        return ApiResponse::success($result, '登录成功');
    }

    /**
     * POST /api/auth/webauthn/register/options：生成注册挑战（需登录）.
     */
    #[SwPost(
        path: '/api/auth/webauthn/register/options',
        operationId: 'webauthnRegisterOptions',
        summary: '获取通行密钥注册选项',
        tag: '认证',
        errors: [403],
        responses: [new SwResp(desc: 'PublicKeyCredentialCreationOptions')]
    )]
    public function registerOptions(): ResponseInterface
    {
        $this->injectOrigin();

        return ApiResponse::success($this->service->registrationOptions($this->currentUser()));
    }

    /**
     * POST /api/auth/webauthn/register：确认注册（需登录）.
     */
    #[SwPost(
        path: '/api/auth/webauthn/register',
        operationId: 'webauthnRegister',
        summary: '绑定通行密钥',
        tag: '认证',
        errors: [403, 422],
        body: new SwBody(props: [
            new SwProp('clientDataJSON', desc: '客户端数据（base64url）'),
            new SwProp('attestationObject', desc: '认证断言（base64url）'),
            new SwProp('device_name', desc: '设备名'),
            new SwProp('transports', desc: '传输方式数组'),
        ], requiredProps: ['clientDataJSON', 'attestationObject']),
        responses: [new SwResp(desc: '已绑定的凭证摘要')]
    )]
    public function register(): ResponseInterface
    {
        $this->injectOrigin();
        $data = $this->validatorFactory->make($this->request->all(), [
            'clientDataJSON' => 'required|string',
            'attestationObject' => 'required|string',
            'device_name' => 'nullable|string|max:64',
            'transports' => 'nullable|array',
        ])->validate();
        $cred = $this->service->register($this->currentUser(), $data);

        return ApiResponse::success(['id' => (int) $cred->id, 'device_name' => (string) $cred->device_name], '通行密钥已绑定');
    }

    /**
     * GET /api/auth/webauthn/credentials：我的通行密钥列表（需登录）.
     */
    #[SwGet(
        path: '/api/auth/webauthn/credentials',
        operationId: 'webauthnCredentials',
        summary: '我的通行密钥',
        tag: '认证',
        responses: [new SwResp(desc: '凭证列表（不含公钥）')]
    )]
    public function credentials(): ResponseInterface
    {
        return ApiResponse::success($this->service->credentials($this->currentUser()));
    }

    /**
     * DELETE /api/auth/webauthn/credentials/{id}：解绑通行密钥（需登录）.
     */
    public function remove(int $id): ResponseInterface
    {
        $this->service->remove($this->currentUser(), $id);

        return ApiResponse::success(null, '通行密钥已解绑');
    }

    private function currentUser(): User
    {
        $user = Context::get('user');
        if (! $user instanceof User) {
            throw new BusinessException(ApiCode::UNAUTHORIZED);
        }

        return $user;
    }

    /**
     * 把当前请求的 origin / host 注入上下文，供服务层构造可信 origin 与 rpId。
     */
    private function injectOrigin(): void
    {
        $scheme = $this->request->getHeaderLine('X-Forwarded-Proto') ?: ($this->request->getUri()->getScheme() ?: 'http');
        $host = $this->request->getHeaderLine('Host') ?: $this->request->getUri()->getHost();
        Context::set('webauthn_host', $host);
        Context::set('webauthn_origin', $scheme . '://' . $host);
    }

    private function clientIp(): string
    {
        return ClientIp::fromRequest($this->request);
    }

    private function userAgent(): string
    {
        return mb_substr($this->request->getHeaderLine('User-Agent'), 0, 255);
    }
}
