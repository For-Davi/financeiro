<?php

namespace App\Domain\Services;

/**
 * Uma fatia do saldo: por competência (`key` = `2027-01`, sem `label`) ou por devedor (`key` = id,
 * `label` = nome; `key` nulo = lançamento ou recebimento sem devedor).
 */
final readonly class BalanceGroup
{
    public function __construct(
        public string|int|null $key,
        public ?string $label,
        public BalanceTotals $totals,
    ) {}
}
