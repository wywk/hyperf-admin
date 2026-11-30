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

namespace App\Service;

use App\Common\ApiCode;
use App\Exception\BusinessException;
use App\Model\ApiKey;
use App\Model\OpenApiLog;
use App\Support\SecretCipher;
use Closure;
use Hyperf\DbConnection\Db;
use Throwable;

/**
 * 开放平台 API Key 管理：签发（secret 仅展示一次）、轮换、启停、调用日志。
 */
class ApiKeyService
{
    public function __construct(protected SecretCipher $cipher)
    {
    }

    /**
     * 支持的授权范围 => 说明（管理界面与文档共用）。
     *
     * @return array<string, string>
     */
    public function availableScopes(): array
    {
        return [
            ApiKey::SCOPE_USERS_READ => '读取用户列表与详情',
            ApiKey::SCOPE_DEPARTMENTS_READ => '读取部门列表',
            ApiKey::SCOPE_ROLES_READ => '读取角色列表',
            ApiKey::SCOPE_DICTS_READ => '读取数据字典',
            ApiKey::SCOPE_NOTIFICATIONS_PUSH => '推送站内通知',
        ];
    }

    /**
     * 签发新 Key，返回明文 secret（仅此一次，之后只存哈希）。
     *
     * @param array<int, string> $scopes
     * @return array<string, mixed>
     */
    public function create(string $name, array $scopes, ?string $expiresAt, int $creatorId): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 64) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '名称必填且不超过 64 字');
        }
        $scopes = $this->normalizeScopes($scopes);
        if ($scopes === []) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '至少选择一个授权范围');
        }
        $expiresAt = $this->normalizeExpires($expiresAt);

        return $this->issueNewSecret(function (string $keyId, string $secretHash) use ($name, $scopes, $expiresAt, $creatorId) {
            return ApiKey::query()->create([
                'name' => $name,
                'key_id' => $keyId,
                'secret_cipher' => $secretHash,
                'scopes' => $scopes,
                'status' => ApiKey::STATUS_ENABLED,
                'expires_at' => $expiresAt,
                'creator_id' => $creatorId,
            ]);
        });
    }

    /**
     * 轮换 Secret：旧 Secret 立即失效，返回新明文（仅此一次）。
     *
     * @return array<string, mixed>
     */
    public function rotate(int $id): array
    {
        $key = $this->find($id);

        return $this->issueNewSecret(function (string $keyId, string $secretHash) use ($key) {
            $key->key_id = $keyId;
            $key->secret_cipher = $secretHash;
            $key->save();

            return $key;
        });
    }

    public function setStatus(int $id, int $status): void
    {
        $key = $this->find($id);
        $key->status = $status === ApiKey::STATUS_ENABLED ? ApiKey::STATUS_ENABLED : ApiKey::STATUS_DISABLED;
        $key->save();
    }

    public function delete(int $id): void
    {
        $key = $this->find($id);
        try {
            $key->delete();
            OpenApiLog::query()->where('api_key_id', $id)->delete();
        } catch (Throwable $e) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '删除失败：' . $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function paginate(array $filters = [], int $page = 1, int $pageSize = 15): array
    {
        $query = ApiKey::query();
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")->orWhere('key_id', 'like', "%{$keyword}%");
            });
        }
        $status = $filters['status'] ?? null;
        if ($status !== null && $status !== '') {
            $query->where('status', (int) $status);
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')
            ->forPage($page, $pageSize)
            ->get()
            ->each(function (ApiKey $key) {
                $key->expired = $key->expires_at !== null && $key->expires_at->isPast();
            });

        return [
            'items' => $rows,
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * 调用审计日志分页。
     *
     * @return array<string, mixed>
     */
    public function logs(int $keyId, int $page = 1, int $pageSize = 15): array
    {
        $query = OpenApiLog::query()->where('api_key_id', $keyId);
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->forPage($page, $pageSize)->get();

        return [
            'items' => $rows,
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
        ];
    }

    private function find(int $id): ApiKey
    {
        /** @var null|ApiKey $key */
        $key = ApiKey::query()->find($id);
        if ($key === null) {
            throw new BusinessException(ApiCode::NOT_FOUND, 'API Key 不存在');
        }

        return $key;
    }

    /**
     * 生成 key_id + secret，落库后返回明文对。
     *
     * @return array<string, mixed>
     */
    private function issueNewSecret(Closure $persister): array
    {
        return Db::transaction(function () use ($persister) {
            $keyId = 'ak_' . bin2hex(random_bytes(12));
            $secret = 'sk_' . bin2hex(random_bytes(24));

            /** @var ApiKey $key */
            $key = $persister($keyId, $this->cipher->encrypt($secret));
            if ($key === null) {
                throw new BusinessException(ApiCode::VALIDATION_FAILED, 'API Key 签发失败');
            }

            return [
                'id' => (int) $key->id,
                'name' => (string) $key->name,
                'key_id' => $keyId,
                'secret' => $secret,
                'scopes' => $key->scopes,
                'expires_at' => $key->expires_at?->toDateTimeString(),
            ];
        });
    }

    /**
     * @param array<int, string> $scopes
     * @return array<int, string>
     */
    private function normalizeScopes(array $scopes): array
    {
        $valid = array_keys($this->availableScopes());

        return array_values(array_unique(array_filter($scopes, fn ($s) => in_array((string) $s, $valid, true))));
    }

    private function normalizeExpires(?string $expiresAt): ?string
    {
        if ($expiresAt === null || trim($expiresAt) === '') {
            return null;
        }
        $ts = strtotime($expiresAt);
        if ($ts === false || $ts < time()) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '过期时间无效或已过去');
        }

        return date('Y-m-d H:i:s', $ts);
    }
}
