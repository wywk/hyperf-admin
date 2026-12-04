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
use App\Service\Rag\RetrievalCacheStack;
use GuzzleHttp\Client;
use Hyperf\DbConnection\Db;
use Hyperf\Guzzle\ClientFactory;
use Hyperf\Redis\Redis;
use Relay\RelayFactory;
use Relay\Retrieval\MilvusVectorStore;
use Throwable;

/**
 * 文档向量检索（RAG）。
 *
 * - 把项目 Markdown 文档按标题切片，向量化后写入 Milvus（主存储）并同步 MySQL（兜底）
 * - 检索时把问题向量化，优先查 Milvus（HNSW 近似检索）；Milvus 不可用时回退 MySQL 余弦，
 *   未启用或向量化失败时再回退关键词匹配，保证助手始终可用
 * - 密钥只在服务端读取配置中心，绝不下发前端
 */
class AiRagService
{
    /** 单个切片的最大字符数 */
    private const CHUNK_SIZE = 700;

    /** 单次 embedding 请求最多提交的文本数 */
    private const BATCH_SIZE = 16;

    /** 向量检索的最低相似度，低于该值的片段视为不相关 */
    private const MIN_SCORE = 0.25;

    /** 常见 embedding 模型的默认输出维度（维度必须与 Milvus collection 一致） */
    private const MODEL_DIMENSIONS = [
        'text-embedding-3-small' => 1536,
        'text-embedding-3-large' => 3072,
        'bge-m3' => 1024,
        'text-embedding-v3' => 1024,
        'embedding-3' => 2048,
    ];

    protected Client $http;

    /** 懒加载的 Milvus 向量库客户端；null 表示不可用（构建失败后不再重试） */
    protected ?MilvusVectorStore $milvus = null;

    private bool $milvusResolved = false;

    public function __construct(
        protected ConfigService $config,
        protected RetrievalCacheStack $cache,
        protected Redis $redis,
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
        // 并发锁：重建涉及"读存量 → 插入 → 清理失效"多步写操作，
        // 并发执行（用户重复点击 / CLI 同时跑）会互相踩踏导致切片重复或被清空
        if (! $this->redis->set('rag:reindex:lock', 1, ['nx', 'ex' => 120])) {
            throw new BusinessException(ApiCode::FAILED, '重建索引正在进行中，请等待当前任务完成后再试');
        }
        try {
            return $this->doReindex();
        } finally {
            $this->redis->del('rag:reindex:lock');
        }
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
        // 向量渠道短熔断：渠道不可用时每次检索都要白等一次失败的 /embeddings 请求，
        // 失败后置 30s 熔断标记，期间直接走关键词检索（重建索引不受熔断影响，强制重试）
        $queryVector = null;
        if (! $this->redis->get('rag:embed:down')) {
            try {
                $vectors = $this->embed([$keyword]);
                $queryVector = $vectors[0] ?? null;
            } catch (Throwable) {
                $this->redis->set('rag:embed:down', 1, ['ex' => 30]);
            }
        }
        if (! is_array($queryVector)) {
            return $this->keywordSearch($keyword, $topK);
        }

        try {
            // 主路径：Milvus HNSW 近似检索
            $milvus = $this->milvusStore();
            if ($milvus !== null) {
                $hits = [];
                foreach ($milvus->search($queryVector, $topK, self::MIN_SCORE) as $hit) {
                    $payload = $hit['payload'] ?? [];
                    $hits[] = [
                        'source' => (string) ($payload['source'] ?? ''),
                        'heading' => (string) ($payload['heading'] ?? ''),
                        'content' => (string) ($payload['content'] ?? ''),
                        'score' => (float) ($hit['score'] ?? 0.0),
                    ];
                }
                if ($hits !== []) {
                    return $hits;
                }

                return $this->keywordSearch($keyword, $topK);
            }

            // 兜底：Milvus 不可用时在 MySQL 存量向量上做余弦检索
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
            $hits = array_values(array_filter($hits, static fn (array $h): bool => $h['score'] > self::MIN_SCORE));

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

        $cacheStats = $this->cache->getStats();
        $exact = $cacheStats['exact'];
        $semantic = $cacheStats['semantic'];

        return [
            'enabled' => $this->isEnabled(),
            'chunks' => $chunks,
            'last_indexed_at' => $lastAt,
            'model' => $this->config->string('ai_embedding_model', 'text-embedding-3-small'),
            // 检索模式：优先取上次重建索引的实测结果（Redis 持久化，见 doReindex），
            // 避免页面刷新时在"推断值"之间跳变（如空索引时凭空显示"语义向量"）。
            // 没有实测记录时按向量留存推断；索引为空时向量检索必然不可用，按 keyword 展示。
            'mode' => $this->resolveStatsMode($chunks, $emptyVec),
            'milvus_enabled' => $this->milvusStore() !== null,
            'milvus_collection' => $this->config->string('ai_rag_milvus_index_collection', 'hyperf_rag_chunks'),
            'cache_enabled' => $this->config->bool('ai_rag_cache_enabled', true),
            'cache_hits' => $exact['hits'],
            'cache_misses' => $exact['misses'],
            'cache_writes' => $exact['writes'],
            'cache_hit_rate' => $exact['hit_rate'],
            'semantic_enabled' => $this->cache->hasSemantic(),
            'semantic_hits' => $semantic['hits'] ?? 0,
            'semantic_misses' => $semantic['misses'] ?? 0,
            'semantic_errors' => $semantic['errors'] ?? 0,
            'semantic_hit_rate' => $semantic['hit_rate'] ?? 0.0,
            // relay v1.15 重排序状态（RagRetrieverFactory 构建失败时自动关闭）。
            // 渠道可用性：rerank key 留空时回落向量渠道/主渠道（base_url 同样逐级回落，
            // 主渠道 base_url 是 AI 启用的必要条件，所以只需校验 key 链有值即可）
            'rerank_enabled' => $this->config->bool('ai_rag_rerank_enabled', false)
                && ($this->config->string('ai_rag_rerank_api_key', '') !== ''
                    || $this->config->string('ai_embedding_api_key', '') !== ''
                    || $this->config->string('ai_api_key', '') !== ''),
            'rerank_model' => $this->config->string('ai_rag_rerank_model', 'BAAI/bge-reranker-v2-m3'),
        ];
    }

    /**
     * stats() 展示用的检索模式判定：
     * 1. 优先读上次重建索引的实测结果（rag:index:status）——只有索引非空时才可信；
     *    milvus 模式还要求 Milvus 配置仍然存在，否则退回推断。
     * 2. 无实测记录时按向量留存推断；索引为空（chunks=0）时向量检索必然不可用，
     *    归入 keyword，而不是凭空显示"语义向量"。
     */
    private function resolveStatsMode(int $chunks, int $emptyVec): string
    {
        $statusRaw = null;
        try {
            $statusRaw = $this->redis->get('rag:index:status');
        } catch (Throwable) {
            // Redis 不可用时退回推断逻辑
        }
        if (is_string($statusRaw) && $statusRaw !== '' && $chunks > 0) {
            $status = json_decode($statusRaw, true);
            $mode = is_array($status) ? (string) ($status['mode'] ?? '') : '';
            if ($mode === 'milvus' && $this->milvusStore() === null) {
                $mode = '';
            }
            if (in_array($mode, ['milvus', 'semantic', 'keyword'], true)) {
                return $mode;
            }
        }

        return $chunks > 0 && $emptyVec < $chunks ? 'semantic' : 'keyword';
    }

    /** @return array{indexed: int, skipped: int, chunks: int, model: string, mode: string, message: string} */
    private function doReindex(): array
    {
        $model = $this->config->string('ai_embedding_model', 'text-embedding-3-small');
        $docs = $this->collectDocuments();
        // 防护：文档扫描失败（如挂载文件系统瞬时异常）时立即中止，
        // 否则 pending 为空会把现有索引全部当作"已失效"删光
        if ($docs === []) {
            throw new BusinessException(ApiCode::FAILED, '未扫描到任何文档，已中止重建索引（现有索引未被改动，请重试）');
        }
        // existing 键 => 向量是否为空（渠道故障期间入库的切片没有向量）
        $existing = [];
        foreach (Db::select("SELECT source, hash, embedding = '' AS empty_vec FROM " . $this->table()) as $row) {
            $existing[$row->source . '|' . $row->hash] = (int) $row->empty_vec === 1;
        }

        $pending = [];
        // 需要向量回填的存量切片（内容没变但向量是空的）：先删旧行再重插，避免重复
        $resync = [];
        // 有效切片键必须覆盖当前全量切片（含未变化的存量切片），
        // 而不是仅本轮新增：否则内容无变化时 pending 为空 → validKeys 为空
        // → 存量切片全部被下面的清理步骤当作"已失效"删光（切片数反复变 0 的根因）
        $validKeys = [];
        foreach ($docs as $source => $content) {
            foreach ($this->chunk($content) as $chunk) {
                $hash = md5($chunk['heading'] . "\n" . $chunk['content']);
                $key = $source . '|' . $hash;
                $validKeys[$key] = true;
                $emptyVec = $existing[$key] ?? null;
                if ($emptyVec === false) {
                    // 已存在且向量完好：跳过
                    continue;
                }
                if ($emptyVec === true) {
                    // 已存在但向量缺失：重新向量化回填
                    $resync[] = $key;
                }
                $pending[] = ['source' => $source, 'hash' => $hash] + $chunk;
            }
        }
        foreach ($resync as $key) {
            [$source, $hash] = explode('|', $key, 2);
            Db::table('ai_doc_chunks')->where('source', $source)->where('hash', $hash)->delete();
        }

        $indexed = 0;
        foreach (array_chunk($pending, self::BATCH_SIZE) as $batch) {
            try {
                $vectors = $this->embed(array_column($batch, 'content'));
            } catch (Throwable) {
                // 向量服务不可用：本批切片留空向量，仍入库供关键词检索使用
                $vectors = [];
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

        // 删除已不存在或被修改的旧切片（validKeys 已含全量切片键，见上文）
        foreach ($existing as $key => $_) {
            if (! isset($validKeys[$key])) {
                [$source, $hash] = explode('|', $key, 2);
                Db::table('ai_doc_chunks')->where('source', $source)->where('hash', $hash)->delete();
            }
        }

        // 同步全量切片到 Milvus（主检索存储）：全量向量化 → 清空集合 → 逐条 upsert
        $milvusSynced = false;
        $milvus = $this->milvusStore();
        if ($milvus !== null) {
            try {
                $rows = Db::select('SELECT source, hash, heading, content FROM ' . $this->table());
                $pairs = [];
                foreach (array_chunk($rows, self::BATCH_SIZE) as $batch) {
                    $vectors = $this->embed(array_column($batch, 'content'));
                    foreach ($batch as $i => $row) {
                        if (isset($vectors[$i])) {
                            $pairs[] = ['row' => $row, 'vector' => $vectors[$i]];
                        }
                    }
                }
                $milvus->clear();
                foreach ($pairs as $pair) {
                    $milvus->upsert(md5($pair['row']->source . '|' . $pair['row']->hash), $pair['vector'], [
                        'source' => (string) $pair['row']->source,
                        'heading' => (string) $pair['row']->heading,
                        'content' => (string) $pair['row']->content,
                    ]);
                }
                $milvusSynced = true;
            } catch (Throwable $e) {
                // Milvus 不可用：保留 MySQL 向量兜底，检索端自动回退
                $milvusSynced = false;
            }
        }

        // 索引已变更，清掉两层检索缓存（精确层 + 可选语义层），避免命中过期片段
        $this->cache->invalidate();

        // 模式判定基于向量真实留存，而非本轮是否发生 embed 失败：
        // Milvus 同步成功 → milvus；否则库里有可用向量 → semantic（MySQL 余弦）；
        // 一个可用向量都没有（渠道不支持向量模型）→ keyword 降级。
        // 这样"无新增切片"的重复重建也不会把降级状态误报成 semantic。
        $usableVectors = (int) (Db::selectOne(
            'SELECT COUNT(*) AS c FROM ' . $this->table() . " WHERE embedding != ''"
        )->c ?? 0);
        $mode = $milvusSynced ? 'milvus' : ($usableVectors > 0 ? 'semantic' : 'keyword');
        $message = $milvusSynced
            ? '切片已向量化并写入 Milvus，检索走 Milvus 近似检索。'
            : ($usableVectors > 0
                ? 'Milvus 不可用，检索回退到 MySQL 余弦相似度。'
                : '向量服务不可用，已降级为关键词索引；文档检索仍可用，但不支持语义相似度匹配。');

        // 持久化本次重建的实测结果，供 stats() 展示真实检索模式（无 TTL，下次重建时覆盖）
        try {
            $this->redis->set('rag:index:status', json_encode([
                'mode' => $mode,
                'message' => $message,
                'at' => date('Y-m-d H:i:s'),
            ], JSON_UNESCAPED_UNICODE));
        } catch (Throwable) {
            // Redis 不可用时不阻断重建，stats 退回推断逻辑
        }

        return [
            'indexed' => $indexed,
            'skipped' => count($pending) - $indexed,
            'chunks' => (int) Db::table('ai_doc_chunks')->count(),
            'model' => $model,
            'mode' => $mode,
            'message' => $message,
        ];
    }

    /** 带统一前缀的物理表名（原生 SQL 不会自动加前缀，Db::table 会） */
    private function table(): string
    {
        $prefix = (string) Db::connection()->getConfig('prefix');

        return $prefix . 'ai_doc_chunks';
    }

    /**
     * 懒加载 Milvus 向量库客户端（文档切片主存储）。
     * 构建失败（Milvus 未启动、维度未知等）返回 null 并缓存结果，后续调用不再重试。
     */
    private function milvusStore(): ?MilvusVectorStore
    {
        if ($this->milvusResolved) {
            return $this->milvus;
        }
        $this->milvusResolved = true;
        try {
            $dimension = $this->resolveDimension();
            if ($dimension === null) {
                return null;
            }
            $this->milvus = new MilvusVectorStore([
                'base_uri' => $this->config->string('ai_rag_milvus_base_uri', 'http://milvus:19530'),
                // relay 要求 token 非空；Milvus 未开启鉴权时服务端忽略该头，回退默认凭据占位
                'token' => $this->config->string('ai_rag_milvus_token', '') ?: 'root:Milvus',
                'collection' => $this->config->string('ai_rag_milvus_index_collection', 'hyperf_rag_chunks'),
                'dimension' => $dimension,
                // Milvus v2.6 REST v2 的 COSINE distance 直接返回相似度（相同向量=1），
                // 必须用 identity 原样取分；默认 cosine 按 1-distance 换算会得 0 分
                'score_mode' => 'identity',
                // 其余键与 relay v1.10.1 默认值一致：metric_type=COSINE、auto_create=true、timeout=30
            ]);
        } catch (Throwable $e) {
            $this->milvus = null;
        }

        return $this->milvus;
    }

    /** 维度解析：显式配置优先，否则按模型名推断；无法推断返回 null（Milvus 检索不启用） */
    private function resolveDimension(): ?int
    {
        $configured = $this->config->int('ai_rag_milvus_dimension', 0);
        if ($configured > 0) {
            return $configured;
        }
        $model = $this->config->string('ai_embedding_model', 'text-embedding-3-small');
        foreach (self::MODEL_DIMENSIONS as $needle => $dimension) {
            if (str_contains($model, $needle)) {
                return $dimension;
            }
        }

        return null;
    }

    /**
     * 调用 OpenAI 兼容 /embeddings 接口向量化（relay v1.8 OpenAICompatibleEmbedder）。
     * 错误映射为 relay typed 异常（401/429/5xx 等），与 chat 渠道行为一致；
     * 返回值已按上游 index 重排，与输入一一对应。
     *
     * @param array<int, string> $inputs
     * @return array<int, array<int, float>>
     */
    private function embed(array $inputs): array
    {
        if ($inputs === []) {
            return [];
        }
        $embedder = RelayFactory::embedder([
            'name' => 'hyperf-admin-rag',
            // 向量化专用渠道优先，未配置则回落主渠道
            'api_key' => $this->config->string('ai_embedding_api_key', '') ?: $this->config->string('ai_api_key'),
            'base_uri' => rtrim($this->config->string('ai_embedding_base_url', '') ?: $this->config->string('ai_base_url'), '/'),
            'model' => $this->config->string('ai_embedding_model', 'text-embedding-3-small'),
            // 复用连接池客户端（timeout 60s）
            'client' => $this->http,
            // 部分模型支持输出降维（text-embedding-3、bge-m3）；0 表示不指定
            'dimensions' => $this->config->int('ai_embedding_dimensions', 0) ?: null,
        ]);

        return $embedder->embed(array_values($inputs))->vectors;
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
            if (trim($content) === '') {
                continue;
            }
            // 文件读取损坏（挂载文件系统偶发截断/乱码）时中止重建，保护现有索引不被误清
            if (! mb_check_encoding($content, 'UTF-8')) {
                throw new BusinessException(ApiCode::FAILED, sprintf('文档 %s 读取异常（UTF-8 校验失败），已中止重建索引，请重试', $rel));
            }
            $docs[$rel] = $content;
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
        $lines = preg_split('/\R/u', $content);
        // 非法 UTF-8（如挂载文件系统返回截断字节）时 preg_split 返回 false：
        // 必须中止而不是当空文档处理，否则陈旧清理会误删整个索引
        if ($lines === false) {
            throw new BusinessException(ApiCode::FAILED, '文档内容读取异常（UTF-8 校验失败），已中止重建索引，请重试');
        }
        foreach ($lines as $line) {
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
