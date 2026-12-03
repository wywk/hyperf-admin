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

namespace App\Service\Rag;

use Relay\Contracts\Retriever;
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\SemanticCachedRetriever;

/**
 * RAG 检索缓存栈：精确归一化缓存（CachedRetriever，便宜）在前，
 * 语义相似缓存（SemanticCachedRetriever + Milvus，要调 embedding）在后。
 *
 * 精确命中不产生向量调用；语义命中复用相近问法的检索结果；
 * 两层都未命中才走底层检索。统一暴露 invalidate / getStats 供索引重建与状态展示。
 */
final class RetrievalCacheStack implements Retriever
{
    public function __construct(
        private CachedRetriever $exact,
        private ?SemanticCachedRetriever $semantic
    ) {
    }

    public function retrieve(string $query, array $options = []): array
    {
        if ($this->semantic !== null) {
            return $this->semantic->retrieve($query, $options);
        }

        return $this->exact->retrieve($query, $options);
    }

    /** 索引重建后清两层缓存：精确层清全部本实例键，语义层清空整个 collection */
    public function invalidate(): void
    {
        $this->exact->invalidate();
        $this->semantic?->invalidate();
    }

    /**
     * @return array<string, mixed> exact / semantic 两层各自的命中统计
     */
    public function getStats(): array
    {
        return [
            'exact' => $this->exact->getStats(),
            'semantic' => $this->semantic?->getStats(),
        ];
    }

    public function hasSemantic(): bool
    {
        return $this->semantic !== null;
    }
}
