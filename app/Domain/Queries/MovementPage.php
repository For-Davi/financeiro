<?php

namespace App\Domain\Queries;

use App\Domain\Support\Money;
use App\Models\Movement;

/**
 * Uma página de lançamentos. `total` e `sum` valem para **todos** os que casam com o filtro, não só para
 * os que vieram em `rows` (limitados por `limit`): é assim que o agente cita o total certo mesmo quando
 * a lista foi cortada. Cada linha traz `member`, `origin` e `category` já carregados.
 */
final readonly class MovementPage
{
    /** @param  list<Movement>  $rows */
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
