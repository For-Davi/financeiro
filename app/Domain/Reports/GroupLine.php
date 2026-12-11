<?php

namespace App\Domain\Reports;

use App\Domain\Support\Money;
use Carbon\CarbonInterface;

/** Uma compra dentro de um grupo (origem ou categoria): como {@see ReportMovement}, mais o devedor a quem pertence. */
final readonly class GroupLine
{
    public function __construct(
        public int $id,
        public string $memberName,
        public ?CarbonInterface $dateBuy,
        public ?string $description,
        public ?string $installment,
        public Money $value,
        public ?string $originName,
        public ?int $originPayday,
        public ?string $categoryName,
    ) {}
}
