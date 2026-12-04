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

use Closure;
use Relay\Contracts\Reranker;
use Relay\Contracts\Retriever;
use RuntimeException;
use Throwable;

/**
 * Rerank 检索层（relay v1.15 重排序）：项目侧的行格式适配 + 降级。
 *
 * relay 的 RerankingRetriever 要求标准行 {id, score, text, metadata}，
 * 而 AiRagService::rawSearch 返回项目行 {source, heading, content, score}。
 * 本层负责两种行格式的互转，并把 rerank 失败降级为原排序——
 * 重排序只是锦上添花，绝不能影响检索可用性。
 *
 * 链路位置（缓存在外，命中即免 rerank 计费调用）：
 *   SemanticCachedRetriever → CachedRetriever → RerankStageRetriever → rawSearch
 */
final class RerankStageRetriever implements Retriever
{
    /** rerank 单请求最大候选数：防止 over-fetch 后把过多文档塞进一次 API 调用 */
    private const MAX_FETCH = 30;

    /**
     * @param Closure(string, int): array $inner fn(query, topK): rawSearch 原始行
     * @param null|Closure(Throwable): void $onError 降级回调（打日志用）
     */
    public function __construct(
        private Closure $inner,
        private Reranker $reranker,
        private int $overFetch = 4,
        private ?Closure $onError = null,
    ) {
    }

    public function retrieve(string $query, array $options = []): array
    {
        $topK = max(1, min(10, (int) ($options['top_k'] ?? 4)));
        $fetchK = $this->overFetch > 1 ? min(self::MAX_FETCH, max($topK, $topK * $this->overFetch)) : $topK;

        $rows = ($this->inner)($query, $fetchK);

        // 空结果或单候选无需重排：rerank 不可能改变顺序，还白调一次 API
        if (count($rows) <= 1) {
            return $rows;
        }

        try {
            $ranked = $this->reranker->rerank($query, $this->toStandardRows($rows));
            if ($ranked === []) {
                throw new RuntimeException('rerank 返回空结果');
            }
        } catch (Throwable $e) {
            // 降级：原排序截断到 topK，检索照常可用
            if ($this->onError !== null) {
                ($this->onError)($e);
            }

            return array_slice($rows, 0, $topK);
        }

        return $this->toRawRows($ranked, $topK);
    }

    /**
     * rawSearch 行 → relay 标准行。metadata 携带 source/heading，rerank 后可完整还原。
     *
     * @param array<int, array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function toStandardRows(array $rows): array
    {
        $standard = [];
        foreach ($rows as $row) {
            $standard[] = [
                'id' => ($row['source'] ?? '') . '|' . ($row['heading'] ?? ''),
                'score' => (float) ($row['score'] ?? 0.0),
                'text' => (string) ($row['content'] ?? ''),
                'metadata' => [
                    'source' => (string) ($row['source'] ?? ''),
                    'heading' => (string) ($row['heading'] ?? ''),
                ],
            ];
        }

        return $standard;
    }

    /**
     * rerank 后的标准行 → rawSearch 行。CohereReranker 的行契约：不丢行不重命名，
     * score 换成 relevance（0~1，越大越相关），原向量分保留在 metadata.vector_score。
     *
     * @param list<array<string, mixed>> $ranked
     */
    private function toRawRows(array $ranked, int $topK): array
    {
        $rows = [];
        foreach (array_slice($ranked, 0, $topK) as $row) {
            $meta = is_array($row['metadata'] ?? null) ? $row['metadata'] : [];
            $rows[] = [
                'source' => (string) ($meta['source'] ?? ''),
                'heading' => (string) ($meta['heading'] ?? ''),
                'content' => (string) ($row['text'] ?? ''),
                'score' => round((float) ($row['score'] ?? 0.0), 4),
            ];
        }

        return $rows;
    }
}
