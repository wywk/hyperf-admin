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
use Psr\Container\ContainerInterface;
use Relay\RelayFactory;
use Relay\Retrieval\CachedRetriever;

/**
 * relay v1.7 检索缓存工厂（Hyperf 集成）。
 *
 * - store 默认 'hyperf'：复用 config/autoload/cache.php 的 Redis 驱动，跨 worker 共享缓存
 * - inner 延迟从容器取 AiRagService，避免与注入 CachedRetriever 的服务形成循环依赖
 * - 查询归一化只作用于缓存键，原始 query 仍传给检索实现
 */
class CachedRetrieverFactory
{
    public function __construct(protected ConfigService $config)
    {
    }

    public function __invoke(ContainerInterface $container): CachedRetriever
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
}
