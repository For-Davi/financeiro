<?php

namespace App\Domain\Services;

use App\Domain\Support\Money;

/**
 * Lançamentos e recebimentos de um recorte (um mês, um devedor, tudo), com as contagens.
 * O saldo (PROJETO.md, seção 7, regra 1) é sempre `lançamentos − recebimentos`: positivo = ainda deve,
 * negativo = pagou a mais.
 */
final readonly class BalanceTotals
{
    public function __construct(
        public Money $movements,
        public Money $receipts,
        public int $movementCount,
        public int $receiptCount,
    ) {}

    public static function empty(): self
    {
        return new self(Money::zero(), Money::zero(), 0, 0);
    }

    public function balance(): Money
    {
        return $this->movements->subtract($this->receipts);
    }

    public function add(self $other): self
    {
        return new self(
            $this->movements->add($other->movements),
            $this->receipts->add($other->receipts),
            $this->movementCount + $other->movementCount,
            $this->receiptCount + $other->receiptCount,
        );
    }

    public function isEmpty(): bool
    {
        return $this->movementCount === 0 && $this->receiptCount === 0;
    }
}
