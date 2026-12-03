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

namespace HyperfTest\Cases;

use App\Exception\BusinessException;
use App\Service\AiCodegenService;
use App\Service\AiRagService;
use App\Service\Rag\RetrievalCacheStack;
use Hyperf\Context\ApplicationContext;
use Hyperf\Testing\TestCase;
use ReflectionClass;
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\QueryNormalizer;

/**
 * @internal
 * @coversNothing
 */
class AiAdvancedTest extends TestCase
{
    private AiCodegenService $codegen;

    private AiRagService $rag;

    protected function setUp(): void
    {
        parent::setUp();
        $container = ApplicationContext::getContainer();
        $this->codegen = $container->get(AiCodegenService::class);
        $this->rag = $container->get(AiRagService::class);
    }

    public function testNormalizeCleansAndValidatesSpec(): void
    {
        $spec = $this->codegen->normalize($this->validSpec());
        $this->assertSame('bookmanage', $spec['module']);
        $this->assertSame('图书管理', $spec['title']);
        $this->assertCount(3, $spec['fields']);
        $this->assertTrue($spec['fields'][0]['required']);
        $this->assertSame(['1=上架', '0=下架'], $spec['fields'][2]['options']);
    }

    public function testNormalizeRejectsInvalidModule(): void
    {
        $spec = $this->validSpec();
        $spec['module'] = '1bad-name';
        $this->expectException(BusinessException::class);
        $this->codegen->normalize($spec);
    }

    public function testNormalizeRejectsReservedField(): void
    {
        $spec = $this->validSpec();
        $spec['fields'][0]['name'] = 'created_at';
        $this->expectException(BusinessException::class);
        $this->codegen->normalize($spec);
    }

    public function testNormalizeRejectsDuplicateField(): void
    {
        $spec = $this->validSpec();
        $spec['fields'][1]['name'] = 'book_name';
        $this->expectException(BusinessException::class);
        $this->codegen->normalize($spec);
    }

    public function testNormalizeRejectsInvalidFormType(): void
    {
        $spec = $this->validSpec();
        $spec['fields'][0]['form_type'] = 'evil_code';
        $this->expectException(BusinessException::class);
        $this->codegen->normalize($spec);
    }

    public function testDdlUsesWhitelistedColumnTypes(): void
    {
        $method = (new ReflectionClass(AiCodegenService::class))->getMethod('ddl');
        $sql = $method->invoke($this->codegen, $this->codegen->normalize($this->validSpec()));
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS', $sql);
        $this->assertStringContainsString('`book_name` varchar(191) NOT NULL', $sql);
        $this->assertStringContainsString('`price` decimal(12,2) NULL DEFAULT NULL', $sql);
        $this->assertStringContainsString('`status` varchar(64)', $sql);
        $this->assertStringContainsString('PRIMARY KEY (`id`)', $sql);
    }

    public function testRagCosineSimilarity(): void
    {
        $method = (new ReflectionClass(AiRagService::class))->getMethod('cosine');
        $a = [1.0, 0.0, 0.0];
        $this->assertSame(1.0, round((float) $method->invoke($this->rag, $a, $a), 6));
        $this->assertSame(0.0, round((float) $method->invoke($this->rag, $a, [0.0, 1.0, 0.0]), 6));
    }

    public function testRagChunkingByHeading(): void
    {
        $method = (new ReflectionClass(AiRagService::class))->getMethod('chunk');
        $md = "# 第一章\n这是第一章的内容。\n\n## 第二节\n这是第二节的内容。\n";
        $chunks = $method->invoke($this->rag, $md);
        $this->assertCount(2, $chunks);
        $this->assertSame('第一章', $chunks[0]['heading']);
        $this->assertSame('第二节', $chunks[1]['heading']);
    }

    public function testRagKeywordSearchFallback(): void
    {
        $hits = $this->rag->keywordSearch('Hyperf', 3);
        $this->assertIsArray($hits);
        $this->assertLessThanOrEqual(3, count($hits));
        foreach ($hits as $hit) {
            $this->assertArrayHasKey('source', $hit);
            $this->assertArrayHasKey('content', $hit);
        }
    }

    public function testRagKeywordSearchEmptyReturnsEmpty(): void
    {
        $this->assertSame([], $this->rag->keywordSearch(''));
    }

    public function testRagCacheFactoryIsBoundAndStatsExposeCache(): void
    {
        $stack = ApplicationContext::getContainer()->get(RetrievalCacheStack::class);
        $this->assertInstanceOf(RetrievalCacheStack::class, $stack);

        $stats = $this->rag->stats();
        foreach (['cache_enabled', 'cache_hits', 'cache_misses', 'cache_writes', 'cache_hit_rate', 'semantic_enabled', 'semantic_hits', 'semantic_misses', 'semantic_hit_rate'] as $key) {
            $this->assertArrayHasKey($key, $stats);
        }
    }

    public function testRagCacheNormalizationAvoidsDuplicateRetrieval(): void
    {
        $calls = 0;
        $inner = new ClosureRetriever(static function (string $query, array $options) use (&$calls): array {
            ++$calls;
            return [['source' => 'docs/test.md', 'heading' => 'h', 'content' => $query, 'score' => 1.0]];
        });
        $cached = new CachedRetriever($inner, new QueryNormalizer(), new ArrayCache(), ['index' => 'test', 'ttl' => 60]);

        $first = $cached->retrieve('  怎么退货？ ', ['top_k' => 4]);
        $second = $cached->retrieve('怎么退货？', ['top_k' => 4]);

        $this->assertSame($first, $second);
        $this->assertSame(1, $calls, '归一化后相同查询命中缓存，不应重复调用底层检索');
        $this->assertSame(1, $cached->getStats()['hits']);
        $cached->invalidate('test');
        $cached->retrieve('怎么退货？', ['top_k' => 4]);
        $this->assertSame(2, $calls, '主动失效后应重新检索');
    }

    public function testRagCacheStackFallsBackToExactWhenSemanticDisabled(): void
    {
        $calls = 0;
        $inner = new ClosureRetriever(static function (string $query, array $options) use (&$calls): array {
            ++$calls;
            return [['source' => 'docs/test.md', 'heading' => 'h', 'content' => $query, 'score' => 1.0]];
        });
        $exact = new CachedRetriever($inner, new QueryNormalizer(), new ArrayCache(), ['index' => 'test', 'ttl' => 60]);
        $stack = new RetrievalCacheStack($exact, null);

        $this->assertFalse($stack->hasSemantic());
        $stack->retrieve('怎么退货', ['top_k' => 4]);
        $this->assertSame(1, $calls);
        $stack->retrieve('怎么退货', ['top_k' => 4]);
        $this->assertSame(1, $calls, '无语义层时直接命中精确缓存');

        $stats = $stack->getStats();
        $this->assertSame(1, $stats['exact']['hits']);
        $this->assertNull($stats['semantic']);
        $stack->invalidate();
        $stack->retrieve('怎么退货', ['top_k' => 4]);
        $this->assertSame(2, $calls, 'invalidate 应清掉精确缓存');
    }

    private function validSpec(): array
    {
        return [
            'module' => 'BookManage',
            'title' => '图书管理',
            'description' => '测试模块',
            'fields' => [
                ['name' => 'book_name', 'label' => '书名', 'form_type' => 'input', 'required' => true, 'list' => true, 'search' => true, 'options' => []],
                ['name' => 'price', 'label' => '价格', 'form_type' => 'number', 'required' => false, 'list' => true, 'search' => false, 'options' => []],
                ['name' => 'status', 'label' => '状态', 'form_type' => 'select', 'required' => false, 'list' => true, 'search' => true, 'options' => ['1=上架', '0=下架']],
            ],
        ];
    }
}
