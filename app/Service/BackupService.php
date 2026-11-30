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
use Hyperf\DbConnection\Db;
use PDO;
use Throwable;

/**
 * 数据库备份 / 恢复（纯 PDO 实现，不依赖 mysqldump 二进制）。
 *
 * 备份目录固定在 runtime/backups，文件名由服务端生成或严格校验，杜绝路径穿越。
 * 恢复会先 DROP 再重建表，属于高危操作——权限校验在控制器层完成，此处只做数据逻辑。
 */
class BackupService
{
    private const BACKUP_DIR = BASE_PATH . '/runtime/backups';

    public function __construct()
    {
        if (! is_dir(self::BACKUP_DIR)) {
            mkdir(self::BACKUP_DIR, 0755, true);
        }
    }

    /**
     * @return array<int, array{name: string, size: int, created_at: string}>
     */
    public function index(): array
    {
        $items = [];
        foreach (glob(self::BACKUP_DIR . '/*.sql') ?: [] as $file) {
            $items[] = [
                'name' => basename($file),
                'size' => (int) filesize($file),
                'created_at' => date('Y-m-d H:i:s', (int) filemtime($file)),
            ];
        }
        usort($items, static fn ($a, $b) => $b['name'] <=> $a['name']);

        return $items;
    }

    /**
     * 生成一份完整 SQL 备份，返回文件信息。
     *
     * @return array{name: string, size: int, tables: int}
     */
    public function create(): array
    {
        $pdo = Db::connection()->getPdo();
        $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'')->fetchAll(PDO::FETCH_COLUMN);

        $sql = '-- Hyperf Admin database backup' . PHP_EOL
            . '-- Generated: ' . date('Y-m-d H:i:s') . PHP_EOL
            . 'SET FOREIGN_KEY_CHECKS=0;' . PHP_EOL;

        foreach ($tables as $table) {
            $table = (string) $table;
            $sql .= 'DROP TABLE IF EXISTS `' . $this->quoteIdent($table) . '`;' . PHP_EOL;

            /** @var array{0: string, 1: string}|false $create */
            $create = $pdo->query('SHOW CREATE TABLE `' . $this->quoteIdent($table) . '`')->fetch(PDO::FETCH_NUM);
            if ($create !== false) {
                $sql .= (string) $create[1] . ';' . PHP_EOL;
            }

            $rows = $pdo->query('SELECT * FROM `' . $this->quoteIdent($table) . '`')->fetchAll(PDO::FETCH_ASSOC);
            if ($rows !== []) {
                $sql .= $this->buildInserts($table, $rows);
            }
        }

        $sql .= 'SET FOREIGN_KEY_CHECKS=1;' . PHP_EOL;

        $name = 'backup_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.sql';
        $path = $this->resolve($name);
        if (file_put_contents($path, $sql) === false) {
            throw new BusinessException(ApiCode::FAILED, '备份文件写入失败');
        }

        return [
            'name' => $name,
            'size' => (int) filesize($path),
            'tables' => count($tables),
        ];
    }

    /**
     * 读取备份文件内容（供下载）。
     */
    public function read(string $name): string
    {
        $path = $this->resolve($name);
        $content = @file_get_contents($path);
        if ($content === false) {
            throw new BusinessException(ApiCode::NOT_FOUND, '备份文件不存在');
        }

        return $content;
    }

    /**
     * 从 SQL 备份恢复数据库。
     *
     * @return array{tables: int}
     */
    public function restore(string $name): array
    {
        $content = $this->read($name);
        $statements = $this->splitStatements($content);
        if ($statements === []) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '备份文件为空或格式无效');
        }

        $pdo = Db::connection()->getPdo();
        $tables = 0;
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach ($statements as $statement) {
                $statement = trim($statement);
                if ($statement === '' || str_starts_with($statement, '--')) {
                    continue;
                }
                $pdo->exec($statement);
                if (stripos($statement, 'CREATE TABLE') === 0) {
                    ++$tables;
                }
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (Throwable $e) {
            // 尽量恢复外键检查开关
            try {
                $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            } catch (Throwable) {
            }
            throw new BusinessException(ApiCode::FAILED, '恢复失败：' . $e->getMessage());
        }

        return ['tables' => $tables];
    }

    public function delete(string $name): void
    {
        $path = $this->resolve($name);
        if (! is_file($path) || ! @unlink($path)) {
            throw new BusinessException(ApiCode::NOT_FOUND, '备份文件不存在或删除失败');
        }
    }

    /**
     * 校验文件名并解析为绝对路径（只允许纯文件名 + .sql，防止穿越）。
     */
    private function resolve(string $name): string
    {
        $name = basename(trim($name));
        if ($name === '' || ! str_ends_with($name, '.sql') || preg_match('/[^a-zA-Z0-9_.\-]/', $name)) {
            throw new BusinessException(ApiCode::VALIDATION_FAILED, '备份文件名不合法');
        }
        // create() 传入的是新文件名（文件尚不存在），read/restore/delete 会自行校验 is_file
        return self::BACKUP_DIR . '/' . $name;
    }

    /**
     * 表名转义（只允许字母数字下划线，其余直接拒绝，避免注入）。
     */
    private function quoteIdent(string $name): string
    {
        if (! preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            throw new BusinessException(ApiCode::FAILED, '发现非法表名，已中止备份：' . $name);
        }

        return $name;
    }

    /**
     * 生成批量 INSERT 语句（每 100 行一条，控制单条语句体积）。
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function buildInserts(string $table, array $rows): string
    {
        $sql = '';
        $columns = array_keys($rows[0]);
        $columnList = implode(',', array_map(static fn ($c) => '`' . $c . '`', $columns));
        $chunkSize = 100;

        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                $cells = [];
                foreach ($columns as $column) {
                    $value = $row[$column] ?? null;
                    if ($value === null) {
                        $cells[] = 'NULL';
                    } elseif (is_int($value) || is_float($value)) {
                        $cells[] = (string) $value;
                    } else {
                        $cells[] = "'" . $this->escape((string) $value) . "'";
                    }
                }
                $values[] = '(' . implode(',', $cells) . ')';
            }
            $sql .= 'INSERT INTO `' . $this->quoteIdent($table) . '` (' . $columnList . ') VALUES '
                . implode(',', $values) . ';' . PHP_EOL;
        }

        return $sql;
    }

    /**
     * SQL 字符串字面量转义（不依赖 PDO::quote，纯文本转义）。
     */
    private function escape(string $value): string
    {
        return str_replace(['\\', "'", "\n", "\r"], ['\\\\', "\\'", '\n', '\r'], $value);
    }

    /**
     * 按分号拆分 SQL 语句，跳过注释行与空行。
     *
     * @return array<int, string>
     */
    private function splitStatements(string $sql): array
    {
        $lines = explode("\n", $sql);
        $statements = [];
        $buffer = '';

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($buffer === '' && ($trimmed === '' || str_starts_with($trimmed, '--'))) {
                continue;
            }
            $buffer .= $line . PHP_EOL;

            // 语句以分号结尾（备份中的值已把换行转义，故一条语句不会跨物理行意外截断）
            if (str_ends_with($trimmed, ';')) {
                $statements[] = $buffer;
                $buffer = '';
            }
        }
        if (trim($buffer) !== '') {
            $statements[] = $buffer;
        }

        return $statements;
    }
}
