<?php

namespace App\Ai\Usage;

/** O uso de um grupo (um modelo ou uma pessoa) no `/custo`: o nome e a soma das chamadas dele. */
final readonly class UsageGroup
{
    public function __construct(
        public string $label,
        public UsageTotals $totals,
        /** Só para modelo: tem tarifa na tabela? (falso = custo estimado pela tarifa mais alta). */
        public bool $hasRates = true,
    ) {}
}
