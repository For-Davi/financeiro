<?php

namespace App\Domain\Reports;

use App\Domain\Enums\ReportLineKind;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonInterface;

/**
 * Uma linha do extrato completo: um lançamento (data da compra) ou um recebimento (data do recebimento).
 * O valor é sempre positivo; `kind` diz de que lado ele vai. Recebimento não tem origem, categoria nem parcela; num
 * lançamento, `originName` nulo é "Sem origem" (quem desenha escreve o rótulo).
 */
final readonly class StatementLine
{
    public function __construct(
        public ReportLineKind $kind,
        public int $id,
        public ?CarbonInterface $date,
        public Period $period,
        public string $memberName,
        public ?string $description,
        public ?string $originName,
        public ?int $originPayday,
        public ?string $categoryName,
        public ?string $installment,
        public Money $value,
    ) {}
}
