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

namespace App\Factory;

use App\Service\AiRagService;
use App\Service\ConfigService;
use App\Service\Rag\RetrievalCacheStack;
use Hyperf\Guzzle\ClientFactory;
use Psr\Container\ContainerInterface;
use Relay\RelayFactory;
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\SemanticCachedRetriever;
use Throwable;

/**
 * RAG 检索缓存栈工厂（relay v1.7 精确缓存 + v1.9 语义缓存）。
 *
 * - 精确层：QueryNormalizer 归一化 + CachedRetriever，store 默认 'hyperf' 跨 worker 共享
 * - 语义层（可选）：SemanticCachedRetriever + Milvus 向量库，相近问法复用检索结果；
 *   Milvus / 向量模型不可用时构建失败自动降级为仅精确层，不影响主流程
 * - inner 延迟从容器取 AiRagService，避免与注入缓存栈的服务形成循环依赖
 */
class RagRetrieverFactory
{
    /** 常见 embedding 模型的默认输出维度（维度必须与 Milvus collection 一致） */
    private const MODEL_DIMENSIONS = [
        'text-embedding-3-small' => 1536,
        'text-embedding-3-large' => 3072,
        'bge-m3' => 1024,
        'text-embedding-v3' => 1024,
        'embedding-3' => 2048,
    ];

    public function __construct(
        protected ConfigService $config,
        protected ClientFactory $clientFactory
    ) {
    }

    public function __invoke(ContainerInterface $container): RetrievalCacheStack
    {
        $exact = $this->buildExactCache($container);
        $semantic = $this->buildSemanticCache($container, $exact);

        return new RetrievalCacheStack($exact, $semantic);
    }

    private function buildExactCache(ContainerInterface $container): CachedRetriever
    {
        // 支持 'hyperf' / 'array' / 'redis' 等字符串，或完整 JSON 配置数组
        $store = $this->config->string('ai_rag_cache_store', 'hyperf');
        if (str_starts_with($store, '{')) {
            $decoded = json_decode($store, true);
            $store = is_array($decoded) ? $decoded : 'hyperf';
        }
        // 显式把 Hyperf DI 容器交给 relay：测试/CLI 引导阶段 ApplicationContext 可能尚未初始化
        if ($store === 'hyperf' || $store === 'auto') {
            $store = ['type' => $store, 'container' => $container];
        } elseif (is_array($store) && in_array($store['type'] ?? null, ['hyperf', 'auto'], true)) {
            $store['container'] = $container;
        }

        // 同义词表：JSON 对象，键和值会被 QueryNormalizer 自动归一化
        $synonyms = json_decode($this->config->string('ai_rag_cache_synonyms', '{}'), true);

        return RelayFactory::cachedRetriever([
            'inner' => static function (string $query, array $options) use ($container): array {
                $topK = max(1, min(10, (int) ($options['top_k'] ?? 4)));

                return $container->get(AiRagService::class)->rawSearch($query, $topK);
            },
            'store' => $store,
            'index' => 'ai-rag',
            'ttl' => $this->config->int('ai_rag_cache_ttl', 300),
            'normalizer' => is_array($synonyms) ? ['synonyms' => $synonyms] : [],
        ]);
    }

    private function buildSemanticCache(ContainerInterface $container, CachedRetriever $inner): ?SemanticCachedRetriever
    {
        if (! $this->config->bool('ai_rag_semantic_cache_enabled', false)) {
            return null;
        }

        $model = $this->config->string('ai_embedding_model', 'text-embedding-3-small');
        $dimension = $this->resolveDimension($model);
        if ($dimension === null) {
            // 维度未知时无法保证与 Milvus collection 一致，宁可不启用语义层
            return null;
        }

        try {
            return RelayFactory::semanticRetriever([
                'inner' => $inner,
                'embedder' => [
                    'name' => 'hyperf-admin-rag',
                    // 向量化专用渠道优先，未配置则回落主渠道（多数中转渠道不支持 /embeddings）
                    'api_key' => $this->config->string('ai_embedding_api_key', '') ?: $this->config->string('ai_api_key'),
                    'base_uri' => rtrim($this->config->string('ai_embedding_base_url', '') ?: $this->config->string('ai_base_url'), '/'),
                    'model' => $model,
                    // 复用连接池客户端（timeout 60s）
                    'client' => $this->clientFactory->create(['timeout' => 60]),
                ],
                'vector_store' => [
                    'type' => 'milvus',
                    'base_uri' => $this->config->string('ai_rag_milvus_base_uri', 'http://milvus:19530'),
                    // relay 要求 token 非空；Milvus 未开启鉴权时服务端忽略该头，回退默认凭据占位
                    'token' => $this->config->string('ai_rag_milvus_token', '') ?: 'root:Milvus',
                    'collection' => $this->config->string('ai_rag_milvus_collection', 'relay_rag_semantic_cache'),
                    'dimension' => $dimension,
                    // Milvus v2.6 REST v2 的 COSINE distance 直接返回相似度（相同向量=1），
                    // 必须用 identity 原样取分；默认 cosine 按 1-distance 换算会得 0 分
                    'score_mode' => 'identity',
                    // 其余键均与 relay v1.10.1 默认值一致，显式省略：
                    // metric_type=COSINE、auto_create=true、timeout=30
                ],
                'index' => 'ai-rag',
                'threshold' => (float) $this->config->string('ai_rag_semantic_cache_threshold', '0.92'),
                'ttl' => $this->config->int('ai_rag_semantic_cache_ttl', 300),
            ]);
        } catch (Throwable $e) {
            // Milvus 不可用（如容器未启动、建表失败）时降级为仅精确层，保证应用能启动
            return null;
        }
    }

    /** 维度解析：显式配置优先，否则按模型名推断；无法推断返回 null（语义层不启用） */
    private function resolveDimension(string $model): ?int
    {
        $configured = $this->config->int('ai_rag_milvus_dimension', 0);
        if ($configured > 0) {
            return $configured;
        }
        foreach (self::MODEL_DIMENSIONS as $needle => $dimension) {
            if (str_contains($model, $needle)) {
                return $dimension;
            }
        }

        return null;
    }
}
