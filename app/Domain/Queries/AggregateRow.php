<?php

namespace App\Domain\Queries;

use App\Domain\Support\Money;

/**
 * Uma linha de {@see MovementReader::aggregate()}: soma e contagem de um grupo.
 *
 * `key` é o id do cadastro (`member`/`origin`/`category`), a competência `YYYY-MM` (`period`) ou o dia do
 * vencimento (`payday`); `null` = "sem devedor/origem/categoria/vencimento", ou a linha única de quando
 * não há agrupamento. `label` é o nome do cadastro (nulo nos outros casos).
 */
final readonly class AggregateRow
{
    public function __construct(
        public string|int|null $key,
        public ?string $label,
        public Money $sum,
        public int $count,
    ) {}

    /** Média por lançamento (por **parcela**, que é o que cada linha guarda), arredondada ao centavo (meio para cima). */
    public function average(): Money
    {
        if ($this->count === 0) {
            return Money::zero();
        }

        // Três casas e +0,005 truncando em duas = arredondar meio para cima. Os valores são sempre positivos.
        return Money::of(bcadd(bcdiv($this->sum->amount(), (string) $this->count, 3), '0.005', 2));
    }
}
