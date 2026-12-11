<?php

namespace App\Domain\Queries;

use App\Models\Movement;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ordem da lista de lançamentos. Os valores são os do parâmetro `order` da tool `query_movements`.
 * Todas desempatam pelo `id`, para a mesma consulta devolver sempre a mesma lista.
 */
enum MovementOrder: string
{
    case PeriodAsc = 'period_asc';
    case PeriodDesc = 'period_desc';
    case DateBuyAsc = 'date_buy_asc';
    case DateBuyDesc = 'date_buy_desc';
    case ValueAsc = 'value_asc';
    case ValueDesc = 'value_desc';

    /**
     * @param  Builder<Movement>  $query
     * @return Builder<Movement>
     */
    public function apply(Builder $query): Builder
    {
        return match ($this) {
            self::PeriodAsc => $query->orderBy('period')->orderBy('date_buy')->orderBy('id'),
            self::PeriodDesc => $query->orderByDesc('period')->orderByDesc('date_buy')->orderByDesc('id'),
            self::DateBuyAsc => $query->orderBy('date_buy')->orderBy('id'),
            self::DateBuyDesc => $query->orderByDesc('date_buy')->orderByDesc('id'),
            self::ValueAsc => $query->orderBy('value')->orderBy('id'),
            self::ValueDesc => $query->orderByDesc('value')->orderBy('id'),
        };
    }
}
