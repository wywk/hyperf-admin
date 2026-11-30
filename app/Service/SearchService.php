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

use App\Model\File;
use App\Model\LoginLog;
use App\Model\OperationLog;
use App\Model\Permission;
use App\Model\User;

/**
 * 全局搜索：用户 / 菜单 / 操作日志 / 登录日志 / 文件，按类型分组返回结果。
 *
 * 只返回摘要字段（不含密码、密钥、完整 IP 轨迹等敏感信息）；
 * 每类最多 LIMIT 条，避免大结果集拖垮前端与数据库。
 */
class SearchService
{
    private const PER_TYPE = 8;

    /**
     * @return array<int, array{type: string, label: string, items: array<int, array<string, mixed>>}>
     */
    public function search(string $keyword): array
    {
        $keyword = trim($keyword);
        if (mb_strlen($keyword) < 1) {
            return [];
        }
        $like = '%' . $this->escapeLike($keyword) . '%';

        return [
            $this->group('user', '用户', $this->users($like)),
            $this->group('menu', '菜单', $this->menus($like)),
            $this->group('oplog', '操作日志', $this->operationLogs($like)),
            $this->group('loginlog', '登录日志', $this->loginLogs($like)),
            $this->group('file', '文件', $this->files($like)),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array{type: string, label: string, items: array<int, array<string, mixed>>}
     */
    private function group(string $type, string $label, array $items): array
    {
        return ['type' => $type, 'label' => $label, 'items' => $items];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function users(string $like): array
    {
        return User::query()
            ->where(function ($q) use ($like) {
                $q->where('username', 'like', $like)
                    ->orWhere('nickname', 'like', $like)
                    ->orWhere('email', 'like', $like);
            })
            ->orderBy('id')
            ->limit(self::PER_TYPE)
            ->get(['id', 'username', 'nickname', 'email', 'status'])
            ->map(static fn ($u) => [
                'id' => (int) $u->id,
                'title' => (string) ($u->nickname ?: $u->username),
                'subtitle' => (string) $u->username . ' · ' . (string) $u->email,
                'route' => ['name' => 'users'],
            ])->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function menus(string $like): array
    {
        return Permission::query()
            ->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like)
                    ->orWhere('path', 'like', $like);
            })
            ->where('type', Permission::TYPE_MENU)
            ->orderBy('id')
            ->limit(self::PER_TYPE)
            ->get(['id', 'name', 'code', 'path'])
            ->map(static fn ($p) => [
                'id' => (int) $p->id,
                'title' => (string) $p->name,
                'subtitle' => (string) $p->code . ' · ' . (string) $p->path,
                'route' => ['path' => '/' . ltrim((string) $p->path, '/')],
            ])->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function operationLogs(string $like): array
    {
        return OperationLog::query()
            ->where(function ($q) use ($like) {
                $q->where('path', 'like', $like)
                    ->orWhere('method', 'like', $like)
                    ->orWhere('username', 'like', $like);
            })
            ->orderByDesc('id')
            ->limit(self::PER_TYPE)
            ->get(['id', 'path', 'method', 'username', 'status_code', 'created_at'])
            ->map(static fn ($log) => [
                'id' => (int) $log->id,
                'title' => (string) $log->method . ' ' . (string) $log->path,
                'subtitle' => (string) $log->username . ' · ' . (string) $log->created_at,
                'route' => ['name' => 'oplogs'],
            ])->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loginLogs(string $like): array
    {
        return LoginLog::query()
            ->where(function ($q) use ($like) {
                $q->where('username', 'like', $like)->orWhere('ip', 'like', $like);
            })
            ->orderByDesc('id')
            ->limit(self::PER_TYPE)
            ->get(['id', 'username', 'event', 'ip', 'created_at'])
            ->map(static fn ($log) => [
                'id' => (int) $log->id,
                'title' => (string) $log->username . ' · ' . $log->eventText(),
                'subtitle' => (string) $log->ip . ' · ' . (string) $log->created_at,
                'route' => ['name' => 'audit'],
            ])->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function files(string $like): array
    {
        return File::query()
            ->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)->orWhere('ext', 'like', $like);
            })
            ->orderByDesc('id')
            ->limit(self::PER_TYPE)
            ->get(['id', 'name', 'ext', 'size'])
            ->map(static fn ($f) => [
                'id' => (int) $f->id,
                'title' => (string) $f->name,
                'subtitle' => strtoupper((string) $f->ext) . ' · ' . round((int) $f->size / 1024, 1) . ' KB',
                'route' => ['name' => 'files'],
            ])->all();
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
