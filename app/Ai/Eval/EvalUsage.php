<?php

namespace App\Ai\Eval;

use App\Ai\Usage\UsageCost;

/**
 * O gasto de uma frase: tokens (sem sobreposição, como em `llm_usage`: entrada sem cache, leitura e escrita de cache, saída),
 * quantas chamadas à API foram e o custo estimado com a tabela `ai.pricing` ({@see UsageCost}).
 */
final readonly class EvalUsage
{
    public function __construct(
        public int $apiCalls = 0,
        public int $input = 0,
        public int $cacheRead = 0,
        public int $cacheWrite = 0,
        public int $output = 0,
        public string $costUsd = '0.000000',
        /** Tamanho do prompt do 1º passo (entrada sem cache + cache lido + cache escrito): o prefixo cacheado + a frase. */
        public int $firstPrompt = 0,
    ) {}

    /** Soma dois gastos (o do resumo geral). */
    public function plus(self $other): self
    {
        return new self(
            apiCalls: $this->apiCalls + $other->apiCalls,
            input: $this->input + $other->input,
            cacheRead: $this->cacheRead + $other->cacheRead,
            cacheWrite: $this->cacheWrite + $other->cacheWrite,
            output: $this->output + $other->output,
            costUsd: bcadd($this->costUsd, $other->costUsd, 6),
            firstPrompt: $this->firstPrompt !== 0 ? $this->firstPrompt : $other->firstPrompt,
        );
    }

    /** Toda a entrada, com ou sem cache. */
    public function inputTotal(): int
    {
        return $this->input + $this->cacheRead + $this->cacheWrite;
    }
}
