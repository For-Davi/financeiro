<?php

namespace App\Domain\Reports;

use App\Domain\Support\Money;
use Carbon\CarbonInterface;

/** Uma linha de lançamento (uma parcela) como o relatório a mostra. `originName` nulo = "Sem origem". */
final readonly class ReportMovement
{
    public function __construct(
        public int $id,
        public ?CarbonInterface $dateBuy,
        public ?string $description,
        public ?string $installment,
        public Money $value,
        public ?string $originName,
        public ?int $originPayday,
        public ?string $categoryName,
    ) {}
}
