<?php

namespace App\Domain\Legacy;

/**
 * Contagem e soma de um mesmo recorte (uma tabela inteira ou um grupo membro/período) nos dois
 * bancos. Somas são strings decimais com 2 casas (nunca float) e só existem para tabelas com
 * dinheiro; nas demais ficam `null` nos dois lados.
 */
final readonly class ReconcileTotals
{
    public function __construct(
        public int $legacyCount,
        public int $targetCount,
        public ?string $legacySum,
        public ?string $targetSum,
    ) {}

    public function countsMatch(): bool
    {
        return $this->legacyCount === $this->targetCount;
    }

    /** Fecha ao centavo; sem soma (tabela sem dinheiro) não há o que comparar. */
    public function sumsMatch(): bool
    {
        if ($this->legacySum === null || $this->targetSum === null) {
            return $this->legacySum === $this->targetSum;
        }

        return bccomp($this->legacySum, $this->targetSum, 2) === 0;
    }

    public function matches(): bool
    {
        return $this->countsMatch() && $this->sumsMatch();
    }
}
