<?php

namespace App\Domain\Reports;

use App\Domain\Services\BalanceTotals;

/** Um devedor no relatório. `memberId` nulo = lançamentos e recebimentos sem devedor (o legado tinha). */
final readonly class MemberStatement
{
    /** @param  list<PeriodStatement>  $periods  da competência mais antiga para a mais nova */
    public function __construct(
        public ?int $memberId,
        public string $name,
        public bool $archived,
        public array $periods,
        public BalanceTotals $totals,
    ) {}
}
