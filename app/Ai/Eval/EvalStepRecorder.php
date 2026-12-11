<?php

namespace App\Ai\Eval;

use App\Ai\FinanceAgent;
use App\Ai\Usage\RecordLlmUsage;
use Laravel\Ai\Events\StepCompleted;

/**
 * Ouvinte do `StepCompleted` que o `ai:eval` usa para saber, passo a passo, o que a API respondeu e quanto custou. Fica
 * registrado o tempo todo (como o {@see RecordLlmUsage}), mas **só anota** o agente que o executor mandou
 * observar: fora de uma avaliação não faz nada.
 */
final class EvalStepRecorder
{
    private ?FinanceAgent $watching = null;

    /** @var list<EvalStep> */
    private array $steps = [];

    public function watch(FinanceAgent $agent): void
    {
        $this->watching = $agent;
        $this->steps = [];
    }

    /**
     * Para de observar e devolve os passos vistos.
     *
     * @return list<EvalStep>
     */
    public function stop(): array
    {
        $steps = $this->steps;

        $this->watching = null;
        $this->steps = [];

        return $steps;
    }

    public function handle(StepCompleted $event): void
    {
        if ($this->watching === null || $event->agent !== $this->watching) {
            return;
        }

        $usage = $event->response->usage;

        $this->steps[] = new EvalStep(
            model: (string) ($event->response->meta->model ?: $event->model),
            input: max(0, $usage->uncachedInputTokens()),
            cacheRead: max(0, (int) $usage->cacheReadInputTokens),
            cacheWrite: max(0, (int) $usage->cacheWriteInputTokens),
            output: max(0, $usage->outputTokens),
            toolCalls: array_values($event->response->toolCalls),
        );
    }
}
