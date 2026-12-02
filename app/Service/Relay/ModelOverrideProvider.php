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

namespace App\Service\Relay;

use Generator;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;

/**
 * 覆写 ChatRequest 的 model，用于降级链里不同厂商使用不同 model id 的场景。
 *
 * relay 的降级链对所有 provider 复用同一个 ChatRequest；当主模型与备用模型的
 * model id 不同（例如 gpt-4o-mini → deepseek-chat）时，用本装饰器把请求里的
 * model 换成对应 provider 的值，其余字段原样透传。
 */
final class ModelOverrideProvider implements Provider
{
    public function __construct(
        private readonly Provider $inner,
        private readonly string $model,
    ) {
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        return $this->inner->chat($this->withModel($request));
    }

    public function stream(ChatRequest $request): Generator
    {
        yield from $this->inner->stream($this->withModel($request));
    }

    private function withModel(ChatRequest $request): ChatRequest
    {
        return new ChatRequest(
            model: $this->model,
            messages: $request->messages,
            temperature: $request->temperature,
            maxTokens: $request->maxTokens,
            extra: $request->extra,
            jsonSchema: $request->jsonSchema,
            tools: $request->tools,
            toolChoice: $request->toolChoice,
        );
    }
}
