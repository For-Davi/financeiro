<?php

namespace App\Domain\Services;

use App\Domain\Enums\OriginKind;
use App\Domain\Support\Money;

/**
 * Quanto dos lançamentos veio de cada origem (cartão, banco, lote), com o vencimento. Recebimento não
 * tem origem, então esta quebra só fala de lançamentos. `originId` nulo = lançamentos sem origem
 * (existem no legado) e nunca podem sumir da conta.
 */
final readonly class OriginBalance
{
    public function __construct(
        public ?int $originId,
        public ?string $name,
        public ?OriginKind $kind,
        public ?int $payday,
        public bool $archived,
        public Money $total,
        public int $count,
    ) {}
}
