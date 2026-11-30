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
use App\Controller\Concerns\AuthorizesRequests;
use App\Exception\BusinessException;
use App\Service\ApiKeyService;
use App\Swagger\Attributes\SwBody;
use App\Swagger\Attributes\SwGet;
use App\Swagger\Attributes\SwPost;
use App\Swagger\Attributes\SwProp;
use App\Swagger\Attributes\SwResp;
use Hyperf\Context\Context;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Validation\Contract\ValidatorFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 开放平台 API Key 管理（权限：openapi.manage）。
 */
class ApiKeyController extends AbstractController
{
    use AuthorizesRequests;

    #[Inject]
    protected ValidatorFactoryInterface $validatorFactory;

    public function __construct(
        protected ApiKeyService $service,
    ) {
    }

    /**
     * GET /api/open-keys/scopes：可用的授权范围清单。
     */
    public function scopes(): ResponseInterface
    {
        $this->authorize('openapi.manage');

        return ApiResponse::success(['scopes' => $this->service->availableScopes()]);
    }

    /**
     * GET /api/open-keys：Key 列表。
     */
    #[SwGet(
        path: '/api/open-keys',
        operationId: 'openKeyList',
        summary: 'API Key 列表',
        tag: '开放平台',
        page: true,
        responses: [new SwResp(desc: 'Key 分页列表')],
    )]
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $this->authorize('openapi.manage');
        $params = $request->getQueryParams();

        return ApiResponse::success($this->service->paginate(
            $params,
            max(1, (int) ($params['page'] ?? 1)),
            min(100, max(1, (int) ($params['page_size'] ?? 15)))
        ));
    }

    /**
     * POST /api/open-keys：签发 Key（secret 仅返回一次）。
     */
    #[SwPost(
        path: '/api/open-keys',
        operationId: 'openKeyCreate',
        summary: '签发 API Key',
        tag: '开放平台',
        errors: [422],
        body: new SwBody(
            props: [
                new SwProp('name', desc: '用途名称', example: '数据同步'),
                new SwProp('scopes', desc: '授权范围数组', example: ['users.read']),
                new SwProp('expires_at', desc: '过期时间，空为永不过期'),
            ],
            requiredProps: ['name', 'scopes'],
        ),
        responses: [new SwResp(desc: 'key_id 与 secret（secret 仅此一次展示）')],
    )]
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $this->authorize('openapi.manage');
        $payload = $this->currentPayload();
        $body = (array) json_decode((string) $request->getBody(), true);

        $validator = $this->validatorFactory->make($body, [
            'name' => 'required|string|max:64',
            'scopes' => 'required|array|min:1',
            'expires_at' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, $validator->errors()->first());
        }

        $result = $this->service->create(
            (string) $body['name'],
            array_map(strval(...), (array) $body['scopes']),
            isset($body['expires_at']) && $body['expires_at'] !== '' ? (string) $body['expires_at'] : null,
            (int) ($payload['sub'] ?? 0)
        );

        return ApiResponse::success($result, '签发成功，secret 仅展示一次，请妥善保存');
    }

    /**
     * POST /api/open-keys/{id}/rotate：轮换 Secret。
     */
    public function rotate(int $id): ResponseInterface
    {
        $this->authorize('openapi.manage');

        return ApiResponse::success($this->service->rotate($id), '轮换成功，旧 secret 已失效，新 secret 仅展示一次');
    }

    /**
     * POST /api/open-keys/{id}/status：启用/停用。
     */
    public function status(int $id, ServerRequestInterface $request): ResponseInterface
    {
        $this->authorize('openapi.manage');
        $body = (array) json_decode((string) $request->getBody(), true);
        $status = (int) ($body['status'] ?? -1);
        if (! in_array($status, [0, 1], true)) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, 'status 仅支持 0 或 1');
        }
        $this->service->setStatus($id, $status);

        return ApiResponse::success(['status' => $status]);
    }

    /**
     * DELETE /api/open-keys/{id}：删除 Key 及其调用日志。
     */
    public function destroy(int $id): ResponseInterface
    {
        $this->authorize('openapi.manage');
        $this->service->delete($id);

        return ApiResponse::success(null, '删除成功');
    }

    /**
     * GET /api/open-keys/{id}/logs：调用审计日志。
     */
    public function logs(int $id, ServerRequestInterface $request): ResponseInterface
    {
        $this->authorize('openapi.manage');
        $params = $request->getQueryParams();

        return ApiResponse::success($this->service->logs(
            $id,
            max(1, (int) ($params['page'] ?? 1)),
            min(100, max(1, (int) ($params['page_size'] ?? 15)))
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function currentPayload(): array
    {
        $payload = Context::get('token_payload', []);

        return is_array($payload) ? $payload : [];
    }
}
