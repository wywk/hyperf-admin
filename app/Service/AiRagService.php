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
use GuzzleHttp\Client;
use Hyperf\DbConnection\Db;
use Hyperf\Guzzle\ClientFactory;
use Relay\Retrieval\CachedRetriever;
use Throwable;

/**
 * 文档向量检索（RAG）。
 *
 * - 把项目 Markdown 文档切片，调用 OpenAI 兼容 /embeddings 接口向量化后入库
 * - 检索时把问题向量化，在 PHP 内做余弦相似度排序，返回带来源的片段
 * - 未启用或向量化失败时回退到关键词匹配，保证助手始终可用
 * - 密钥只在服务端读取配置中心，绝不下发前端
 */
class AiRagService
{
    /** 单个切片的最大字符数 */
    private const CHUNK_SIZE = 700;

    /** 单次 embedding 请求最多提交的文本数 */
    private const BATCH_SIZE = 16;

    protected Client $http;

    public function __construct(
        protected ConfigService $config,
        protected CachedRetriever $cache,
        ClientFactory $clientFactory
    ) {
        $this->http = $clientFactory->create(['timeout' => 60]);
    }

    /** 是否启用向量检索：需 AI 已启用且显式打开 RAG 开关 */
    public function isEnabled(): bool
    {
        return $this->config->bool('ai_rag_enabled', false)
            && $this->config->bool('ai_enabled', false)
            && $this->config->string('ai_api_key') !== ''
            && $this->config->string('ai_base_url') !== '';
    }

    /**
     * 重建索引：扫描文档 → 切片 → 向量化 → 写库（按 hash 增量，内容未变则跳过）。
     *
     * 向量化失败（渠道不支持 /embeddings 等）时降级为纯文本索引：切片照常入库、留空向量，
     * 检索端会自动回退到关键词匹配，保证助手仍可基于文档回答。
     *
     * @return array{indexed: int, skipped: int, chunks: int, model: string, mode: string, message: string}
     */
    public function reindex(): array
    {
        $model = $this->config->string('ai_embedding_model', 'text-embedding-3-small');
        $docs = $this->collectDocuments();
        $existing = [];
        foreach (Db::select('SELECT source, hash FROM ' . $this->table()) as $row) {
            $existing[$row->source . '|' . $row->hash] = true;
        }

        $pending = [];
        foreach ($docs as $source => $content) {
            foreach ($this->chunk($content) as $chunk) {
                $hash = md5($chunk['heading'] . "\n" . $chunk['content']);
                if (isset($existing[$source . '|' . $hash])) {
                    continue;
                }
                $pending[] = ['source' => $source, 'hash' => $hash] + $chunk;
            }
        }

        $indexed = 0;
        $degraded = false;
        foreach (array_chunk($pending, self::BATCH_SIZE) as $batch) {
            try {
                $vectors = $this->embed(array_column($batch, 'content'));
            } catch (Throwable $e) {
                // 向量服务不可用：本批切片留空向量，仍入库供关键词检索使用
                $vectors = [];
                $degraded = true;
            }
            foreach ($batch as $i => $item) {
                $vector = $vectors[$i] ?? null;
                Db::table('ai_doc_chunks')->insert([
                    'source' => $item['source'],
                    'heading' => $item['heading'],
                    'content' => $item['content'],
                    'embedding' => is_array($vector) ? json_encode(array_values($vector)) : '',
                    'model' => $model,
                    'hash' => $item['hash'],
                    'indexed_at' => date('Y-m-d H:i:s'),
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                ++$indexed;
            }
        }

        // 删除已不存在或被修改的旧切片
        $validKeys = [];
        foreach ($pending as $item) {
            $validKeys[$item['source'] . '|' . $item['hash']] = true;
        }
        foreach ($existing as $key => $_) {
            if (! isset($validKeys[$key])) {
                [$source, $hash] = explode('|', $key, 2);
                Db::table('ai_doc_chunks')->where('source', $source)->where('hash', $hash)->delete();
            }
        }

        // 索引已变更，清掉旧的检索缓存，避免命中过期片段（TTL 兜底跨 worker 失效）
        $this->cache->invalidate('ai-rag');

        return [
            'indexed' => $indexed,
            'skipped' => count($pending) - $indexed,
            'chunks' => (int) Db::table('ai_doc_chunks')->count(),
            'model' => $model,
            'mode' => $degraded ? 'keyword' : 'semantic',
            'message' => $degraded
                ? '向量服务不可用，已降级为关键词索引；文档检索仍可用，但不支持语义相似度匹配。'
                : '',
        ];
    }

    /**
     * 语义检索：经 relay 检索缓存装饰器（归一化 + 缓存）后返回最相关的 N 个片段。
     * 缓存禁用时直接走底层检索。
     *
     * @return array<int, array{source: string, heading: string, content: string, score: float}>
     */
    public function search(string $keyword): array
    {
        if (trim($keyword) === '') {
            return [];
        }
        $topK = max(1, min(10, $this->config->int('ai_rag_top_k', 4)));
        if (! $this->config->bool('ai_rag_cache_enabled', true)) {
            return $this->rawSearch($keyword, $topK);
        }

        return $this->cache->retrieve($keyword, ['top_k' => $topK]);
    }

    /**
     * 底层检索实现（供缓存装饰器回调；不要直接对外调用，避免绕过缓存）。
     *
     * @return array<int, array{source: string, heading: string, content: string, score: float}>
     */
    public function rawSearch(string $keyword, int $topK): array
    {
        try {
            $vectors = $this->embed([$keyword]);
            $queryVector = $vectors[0] ?? null;
            if (! is_array($queryVector)) {
                return $this->keywordSearch($keyword, $topK);
            }
            $rows = Db::select('SELECT source, heading, content, embedding FROM ' . $this->table());
            $scored = [];
            foreach ($rows as $row) {
                $vec = json_decode((string) $row->embedding, true);
                if (! is_array($vec)) {
                    continue;
                }
                $scored[] = [
                    'source' => (string) $row->source,
                    'heading' => (string) $row->heading,
                    'content' => (string) $row->content,
                    'score' => $this->cosine($queryVector, $vec),
                ];
            }
            usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
            $hits = array_slice($scored, 0, $topK);
            // 过滤掉明显不相关的片段（相似度太低时宁可让模型回答"未找到"）
            $hits = array_values(array_filter($hits, static fn (array $h): bool => $h['score'] > 0.25));

            return $hits === [] ? $this->keywordSearch($keyword, $topK) : $hits;
        } catch (Throwable $e) {
            return $this->keywordSearch($keyword, $topK);
        }
    }

    /**
     * 关键词回退检索（无需向量模型）。
     *
     * @return array<int, array{source: string, heading: string, content: string, score: float}>
     */
    public function keywordSearch(string $keyword, int $topK = 4): array
    {
        if (trim($keyword) === '') {
            return [];
        }
        $hits = [];
        foreach ($this->collectDocuments() as $source => $content) {
            $lines = preg_split('/\R/u', $content) ?: [];
            foreach ($lines as $i => $line) {
                if (stripos($line, $keyword) !== false) {
                    $hits[] = [
                        'source' => $source,
                        'heading' => '第 ' . ($i + 1) . ' 行',
                        'content' => mb_substr(trim($line), 0, 300),
                        'score' => 1.0,
                    ];
                    if (count($hits) >= $topK) {
                        return $hits;
                    }
                }
            }
        }

        return $hits;
    }

    /**
     * 读取一份已收录文档的原文（供前端「引用来源」点击查看）。
     * 只允许读 collectDocuments() 白名单内的文件，防止路径穿越。
     *
     * @return array{path: string, name: string, content: string}
     */
    public function readDoc(string $path): array
    {
        $docs = $this->collectDocuments();
        if (! isset($docs[$path])) {
            throw new BusinessException(ApiCode::FAILED, '文档不存在或未被知识库收录');
        }

        return [
            'path' => $path,
            'name' => basename($path),
            'content' => $docs[$path],
        ];
    }

    /** 索引状态（供管理端展示） */
    public function stats(): array
    {
        $chunks = 0;
        $lastAt = '';
        $emptyVec = 0;
        try {
            $row = Db::selectOne('SELECT COUNT(*) AS chunks, MAX(indexed_at) AS last_at, '
                . "SUM(CASE WHEN embedding = '' THEN 1 ELSE 0 END) AS empty_vec FROM " . $this->table());
            $chunks = (int) ($row->chunks ?? 0);
            $lastAt = (string) ($row->last_at ?? '');
            $emptyVec = (int) ($row->empty_vec ?? 0);
        } catch (Throwable $e) {
            // 表尚未迁移时优雅降级，不阻断前端
        }

        $cache = $this->cache->getStats();

        return [
            'enabled' => $this->isEnabled(),
            'chunks' => $chunks,
            'last_indexed_at' => $lastAt,
            'model' => $this->config->string('ai_embedding_model', 'text-embedding-3-small'),
            'mode' => $chunks > 0 && $emptyVec === $chunks ? 'keyword' : 'semantic',
            'cache_enabled' => $this->config->bool('ai_rag_cache_enabled', true),
            'cache_hits' => $cache['hits'],
            'cache_misses' => $cache['misses'],
            'cache_writes' => $cache['writes'],
            'cache_hit_rate' => $cache['hit_rate'],
        ];
    }

    /** 带统一前缀的物理表名（原生 SQL 不会自动加前缀，Db::table 会） */
    private function table(): string
    {
        $prefix = (string) Db::connection()->getConfig('prefix');

        return $prefix . 'ai_doc_chunks';
    }

    /**
     * @param array<int, string> $inputs
     * @return array<int, array<int, float>>
     */
    private function embed(array $inputs): array
    {
        $baseUrl = rtrim($this->config->string('ai_base_url'), '/');
        $resp = $this->http->post($baseUrl . '/embeddings', [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->config->string('ai_api_key'),
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'model' => $this->config->string('ai_embedding_model', 'text-embedding-3-small'),
                'input' => array_values($inputs),
            ],
        ]);
        $decoded = json_decode((string) $resp->getBody(), true);
        if (! is_array($decoded) || isset($decoded['error'])) {
            throw new BusinessException(ApiCode::FAILED, '向量服务返回错误：' . (string) ($decoded['error']['message'] ?? '未知错误'));
        }
        $data = $decoded['data'] ?? [];
        usort($data, static fn (array $a, array $b): int => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));

        return array_map(static function (array $item): array {
            $embedding = $item['embedding'] ?? [];
            return is_array($embedding) ? array_map('floatval', $embedding) : [];
        }, $data);
    }

    /** @param array<int, float> $a @param array<int, float> $b */
    private function cosine(array $a, array $b): float
    {
        $dot = $normA = $normB = 0.0;
        $len = min(count($a), count($b));
        for ($i = 0; $i < $len; ++$i) {
            $x = $a[$i];
            $y = $b[$i];
            $dot += $x * $y;
            $normA += $x * $x;
            $normB += $y * $y;
        }
        if ($normA <= 0.0 || $normB <= 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }

    /** @return array<string, string> 相对路径 => 文档内容 */
    private function collectDocuments(): array
    {
        $files = array_merge(
            glob(BASE_PATH . '/docs/*.md') ?: [],
            array_filter([BASE_PATH . '/README.md', BASE_PATH . '/README_EN.md'], 'is_file')
        );
        $docs = [];
        foreach ($files as $file) {
            $rel = str_replace(BASE_PATH . '/', '', $file);
            $content = (string) file_get_contents($file);
            if (trim($content) !== '') {
                $docs[$rel] = $content;
            }
        }

        return $docs;
    }

    /**
     * 按 Markdown 标题切片，长段落再按字符数切分。
     *
     * @return array<int, array{heading: string, content: string}>
     */
    private function chunk(string $content): array
    {
        $chunks = [];
        $heading = '';
        $buffer = '';
        $flush = static function () use (&$chunks, &$buffer, &$heading): void {
            $text = trim($buffer);
            if ($text !== '') {
                $chunks[] = ['heading' => $heading, 'content' => $text];
            }
            $buffer = '';
        };
        foreach (preg_split('/\R/u', $content) ?: [] as $line) {
            if (preg_match('/^(#{1,6})\s+(.+)$/', trim($line), $m) === 1) {
                $flush();
                $heading = trim($m[2]);
                continue;
            }
            if (trim($line) === '') {
                continue;
            }
            $buffer .= trim($line) . "\n";
            if (mb_strlen($buffer) >= self::CHUNK_SIZE) {
                $flush();
            }
        }
        $flush();

        return $chunks;
    }
}
