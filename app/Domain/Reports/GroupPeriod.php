<?php

namespace App\Domain\Reports;

use App\Domain\Support\Money;
use App\Domain\Support\Period;

/** Uma competência dentro de um grupo (a fatura de um mês, no relatório por origem): as compras e o total. */
final readonly class GroupPeriod
{
    /** @param  list<GroupLine>  $lines  por data da compra, depois devedor e id */
    public function __construct(
        public Period $period,
        public array $lines,
        public Money $total,
        public int $count,
    ) {}
}
