<?php

namespace App\Http\Presenters;

use App\Domain\Actions\MovementSelector;
use App\Domain\Queries\MovementFilter;
use App\Domain\Queries\MovementOrder;
use App\Domain\Support\Money;
use App\Models\Movement;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * As linhas de lançamentos como as telas as mostram (F6-07): a tela de lançamentos e a lista do dashboard (F6-08) usam a
 * mesma ordem (competência mais nova primeiro) e os mesmos campos.
 */
final class MovementRows
{
    /** A ordem padrão é a competência mais nova primeiro; a tela de lançamentos deixa escolher outra. */
    public static function page(MovementFilter $filter, int $perPage, MovementOrder $order = MovementOrder::PeriodDesc): LengthAwarePaginator
    {
        $page = $order->apply($filter->apply(Movement::query()))
            ->with(['member:id,name,archived_at', 'origin:id,name,archived_at', 'category:id,name,archived_at'])
            ->paginate($perPage)
            ->withQueryString();

        $sizes = self::groupSizes($page->getCollection());

        return $page->through(fn (Movement $movement): array => self::row($movement, $sizes));
    }

    /**
     * Quantas parcelas ativas cada compra da página tem (para a tela só oferecer "as seguintes" e "a compra inteira"
     * quando há outras parcelas).
     *
     * @param  Collection<int, Movement>  $rows
     * @return array<string, int>
     */
    private static function groupSizes(Collection $rows): array
    {
        $groups = $rows->pluck('group_id')->filter()->unique()->values()->all();

        if ($groups === []) {
            return [];
        }

        return Movement::query()
            ->whereIn('group_id', $groups)
            ->groupBy('group_id')
            ->selectRaw('group_id, COUNT(*) as n')
            ->pluck('n', 'group_id')
            ->map(fn (mixed $n): int => (int) $n)
            ->all();
    }

    /**
     * @param  array<string, int>  $sizes
     * @return array<string, mixed>
     */
    private static function row(Movement $movement, array $sizes): array
    {
        return [
            'id' => $movement->id,
            'installment' => $movement->installment,
            'installment_no' => MovementSelector::installmentNumber($movement->installment),
            'group_size' => $movement->group_id === null ? 1 : ($sizes[$movement->group_id] ?? 1),
            'value' => (string) $movement->value,
            'value_label' => Money::of((string) $movement->value)->format(),
            'date_buy' => $movement->date_buy?->toDateString(),
            'period' => $movement->period,
            'member' => LedgerLookups::entity($movement->member),
            'origin' => LedgerLookups::entity($movement->origin),
            'category' => LedgerLookups::entity($movement->category),
            'description' => $movement->description,
        ];
    }
}
