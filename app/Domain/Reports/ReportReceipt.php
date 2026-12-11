<?php

namespace App\Domain\Reports;

use App\Domain\Support\Money;
use Carbon\CarbonInterface;

/** Uma linha de recebimento (dinheiro que o devedor pagou) como o relatório a mostra. */
final readonly class ReportReceipt
{
    public function __construct(
        public int $id,
        public ?CarbonInterface $dateReceipt,
        public ?string $description,
        public Money $value,
    ) {}
}
