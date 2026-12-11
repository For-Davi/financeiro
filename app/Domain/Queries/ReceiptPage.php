<?php

namespace App\Domain\Queries;

use App\Domain\Support\Money;
use App\Models\Receipt;

/** Uma página de recebimentos; `total` e `sum` valem para todos os que casam com o filtro (ver {@see MovementPage}). */
final readonly class ReceiptPage
{
    /** @param  list<Receipt>  $rows */
    public function __construct(
        public array $rows,
        public int $total,
        public Money $sum,
        public int $limit,
    ) {}

    public function isTruncated(): bool
    {
        return $this->total > count($this->rows);
    }
}
