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
use App\Factory\RagRetrieverFactory;
use App\Service\Rag\RetrievalCacheStack;

return [
    // relay 检索缓存栈（精确 + 可选语义层）：跟随 Hyperf cache 配置，跨 worker 共享
    RetrievalCacheStack::class => RagRetrieverFactory::class,
];
