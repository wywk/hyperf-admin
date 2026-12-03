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
use App\Factory\CachedRetrieverFactory;
use Relay\Retrieval\CachedRetriever;

return [
    // relay v1.7 检索缓存：跟随 Hyperf cache 配置，跨 worker 共享
    CachedRetriever::class => CachedRetrieverFactory::class,
];
