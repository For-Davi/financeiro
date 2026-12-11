<?php

namespace App\Domain\Reports;

use App\Domain\Services\BalanceTotals;
use App\Domain\Support\Period;

/** Uma competência de um devedor: o que foi lançado, o que foi pago e o saldo (`totals->balance()`). */
final readonly class PeriodStatement
{
    /**
     * @param  list<ReportMovement>  $movements  vencimento (número) → sem vencimento → sem origem
     * @param  list<ReportReceipt>  $receipts  pela data do recebimento
     */
    public function __construct(
        public Period $period,
        public array $movements,
        public array $receipts,
        public BalanceTotals $totals,
    ) {}
}
