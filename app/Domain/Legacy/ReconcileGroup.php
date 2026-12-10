<?php

namespace App\Domain\Legacy;

/** Totais de uma tabela com dinheiro para um par (membro, período). `memberId` nulo = sem membro. */
final readonly class ReconcileGroup
{
    public function __construct(
        public string $table,
        public ?int $memberId,
        public string $period,
        public ReconcileTotals $totals,
    ) {}
}
