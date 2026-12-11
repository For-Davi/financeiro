<?php

namespace App\Ai\Usage;

use App\Models\LlmUsage;
use Carbon\CarbonImmutable;

/**
 * A soma de várias linhas de `llm_usage` (uma linha = uma chamada à API): quantas chamadas, o custo em US$ e os tokens
 * de cada faixa. As quatro faixas de tokens **não se sobrepõem** (ver {@see LlmUsage}). O dinheiro é texto com
 * 6 casas e só se soma com bcmath; nunca float.
 */
final readonly class UsageTotals
{
    public function __construct(
        public int $calls = 0,
        public string $costUsd = '0.000000',
        /** A entrada **sem cache** (tarifa cheia). */
        public int $inputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
        public int $outputTokens = 0,
        public ?CarbonImmutable $lastAt = null,
    ) {}

    public static function empty(): self
    {
        return new self;
    }

    public function isEmpty(): bool
    {
        return $this->calls === 0;
    }

    public function plus(self $other): self
    {
        return new self(
            $this->calls + $other->calls,
            bcadd($this->costUsd, $other->costUsd, 6),
            $this->inputTokens + $other->inputTokens,
            $this->cacheReadTokens + $other->cacheReadTokens,
            $this->cacheWriteTokens + $other->cacheWriteTokens,
            $this->outputTokens + $other->outputTokens,
            match (true) {
                $this->lastAt === null => $other->lastAt,
                $other->lastAt === null => $this->lastAt,
                default => $other->lastAt->greaterThan($this->lastAt) ? $other->lastAt : $this->lastAt,
            },
        );
    }

    /** Toda a entrada: a sem cache, a lida do cache e a gravada nele. */
    public function inputTotal(): int
    {
        return $this->inputTokens + $this->cacheReadTokens + $this->cacheWriteTokens;
    }

    /** Todos os tokens (entrada total + saída). */
    public function totalTokens(): int
    {
        return $this->inputTotal() + $this->outputTokens;
    }

    /** Que parte da entrada veio do cache de prompt (0 a 1), ou `null` se não houve entrada. */
    public function cacheShare(): ?float
    {
        $input = $this->inputTotal();

        return $input === 0 ? null : $this->cacheReadTokens / $input;
    }

    /** O custo médio de uma chamada, em US$ com 6 casas, ou `null` sem chamadas. */
    public function averageCostPerCall(): ?string
    {
        return $this->calls === 0 ? null : bcdiv($this->costUsd, (string) $this->calls, 6);
    }

    /** Quantos tokens uma chamada gasta, em média (arredondado para baixo), ou `null` sem chamadas. */
    public function averageTokensPerCall(): ?int
    {
        return $this->calls === 0 ? null : intdiv($this->totalTokens(), $this->calls);
    }
}
