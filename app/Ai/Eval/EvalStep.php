<?php

namespace App\Ai\Eval;

use Laravel\Ai\Responses\Data\ToolCall;

/**
 * Uma chamada à API (um passo do agente) como o evento `StepCompleted` do SDK a relatou: o modelo que respondeu, o uso e as
 * tools que ele pediu. Vem do evento, e não da resposta final, para sobreviver a uma mensagem que falha no meio.
 */
final readonly class EvalStep
{
    /** @param  list<ToolCall>  $toolCalls */
    public function __construct(
        public string $model,
        public int $input,
        public int $cacheRead,
        public int $cacheWrite,
        public int $output,
        public array $toolCalls,
    ) {}
}
