<?php

namespace App\Domain\Queries;

use App\Models\Movement;
use Illuminate\Database\Eloquent\Builder;

/**
 * O tipo de compra de um lançamento, para o filtro da lista: **parcelada** (`installment = "i/N"` com N > 1) ou
 * **à vista** (`1/1`, e também o lançamento antigo sem parcela). "Todas" é não filtrar (`null` no
 * {@see MovementFilter}). Os valores são os do parâmetro `parcelas` da tela.
 */
enum InstallmentKind: string
{
    case Installments = 'parceladas';
    case Single = 'avista';

    /**
     * Texto que termina em `/1` (`1/1`) é compra de uma parcela só; `3/11` não casa porque o `1` final vem depois de
     * outro `1`, e não de uma barra. Texto sem barra (dado antigo fora do padrão) conta como à vista.
     *
     * @param  Builder<Movement>  $query
     * @return Builder<Movement>
     */
    public function apply(Builder $query): Builder
    {
        return match ($this) {
            self::Installments => $query->whereNotNull('installment')
                ->where('installment', 'like', '%/%')
                ->where('installment', 'not like', '%/1'),
            self::Single => $query->where(fn (Builder $single): Builder => $single
                ->whereNull('installment')
                ->orWhere('installment', 'not like', '%/%')
                ->orWhere('installment', 'like', '%/1')),
        };
    }
}
