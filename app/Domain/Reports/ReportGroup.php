<?php

namespace App\Domain\Reports;

use App\Domain\Support\Money;

/**
 * Uma origem (no relatório por origem) ou uma categoria (no relatório por categoria) com as competências dela.
 * `id` nulo = as compras "sem origem" / "sem categoria". `payday` só existe para origem (o vencimento, do dia 1 ao 31).
 */
final readonly class ReportGroup
{
    /** @param  list<GroupPeriod>  $periods  da mais antiga para a mais nova */
    public function __construct(
        public ?int $id,
        public string $name,
        public ?int $payday,
        public array $periods,
        public Money $total,
        public int $count,
    ) {}
}
