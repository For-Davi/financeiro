<?php

namespace App\Http\Presenters;

use App\Domain\Queries\AggregateRow;
use App\Domain\Queries\DashboardData;
use App\Domain\Services\BalanceGroup;
use App\Domain\Services\BalanceTotals;
use App\Domain\Support\Money;
use App\Domain\Support\Period;

/**
 * O {@see DashboardData} no formato que a tela usa (F6-08). Cada valor vai duas vezes: decimal (`"1250.50"`, só para a
 * tela medir as barras) e pronto para mostrar (`"R$ 1.250,50"`); os textos são montados aqui, não no navegador.
 *
 * Sem recebimentos no recorte (filtro de origem ou categoria), recebido, saldo e a situação vão nulos.
 */
final class DashboardPresenter
{
    /**
     * @param  list<array{id: int, name: string, is_archived: bool}>  $members
     * @param  list<array{id: int, name: string, is_archived: bool}>  $origins
     * @param  list<array{id: int, name: string, is_archived: bool}>  $categories
     * @return array<string, mixed>
     */
    public static function present(DashboardData $data, bool $withReceipts, array $members, array $origins, array $categories): array
    {
        $members = self::names($members);
        $origins = self::names($origins);
        $categories = self::names($categories);

        return [
            'with_receipts' => $withReceipts,
            'totals' => self::totals($data->totals, $withReceipts),
            'by_month' => array_map(
                static fn (BalanceGroup $g): array => self::group((string) $g->key, self::month((string) $g->key), $g->totals, $withReceipts),
                $data->byPeriod,
            ),
            'by_year' => array_map(
                static fn (BalanceGroup $g): array => self::group((string) $g->key, (string) $g->key, $g->totals, $withReceipts),
                $data->byYear,
            ),
            'by_member' => array_map(
                static fn (BalanceGroup $g): array => self::group($g->key, $g->key === null ? 'Sem devedor' : $members[$g->key], $g->totals, $withReceipts),
                $data->byMember,
            ),
            'by_origin' => self::rows($data->byOrigin, $origins, 'Sem origem'),
            'by_category' => self::rows($data->byCategory, $categories, 'Sem categoria'),
        ];
    }

    /** "todas as competências", "01/2027", "01/2026 a 12/2026", "a partir de 01/2026", "até 12/2026". */
    public static function rangeLabel(?Period $from, ?Period $to): string
    {
        return match (true) {
            $from !== null && $to !== null => $from->equals($to) ? $from->label() : "{$from->label()} a {$to->label()}",
            $from !== null => "a partir de {$from->label()}",
            $to !== null => "até {$to->label()}",
            default => 'todas as competências',
        };
    }

    /**
     * @param  list<array{id: int, name: string, is_archived: bool}>  $lookups
     * @return array<int, string>
     */
    private static function names(array $lookups): array
    {
        $names = [];

        foreach ($lookups as $lookup) {
            $names[$lookup['id']] = $lookup['is_archived'] ? "{$lookup['name']} (arquivado)" : $lookup['name'];
        }

        return $names;
    }

    /** Competência antiga fora do formato aparece como está. */
    private static function month(string $period): string
    {
        return Period::tryParse($period)?->label() ?? $period;
    }

    /** @return array<string, mixed> */
    private static function totals(BalanceTotals $totals, bool $withReceipts): array
    {
        $balance = $totals->balance();

        return [
            'launched_label' => $totals->movements->format(),
            'received_label' => $withReceipts ? $totals->receipts->format() : null,
            'balance_label' => $withReceipts ? $balance->format() : null,
            // As mesmas palavras do bot (`get_balance`).
            'situation' => ! $withReceipts ? null : match (true) {
                $totals->isEmpty() => 'sem lançamentos nem recebimentos nesse recorte',
                $balance->isPositive() => 'ainda deve',
                $balance->isNegative() => 'pagou a mais',
                default => 'quitado (saldo zero)',
            },
            'movement_count' => $totals->movementCount,
            'receipt_count' => $withReceipts ? $totals->receiptCount : null,
        ];
    }

    /**
     * @param  list<AggregateRow>  $rows
     * @param  array<int, string>  $names
     * @return list<array<string, mixed>>
     */
    private static function rows(array $rows, array $names, string $none): array
    {
        return array_map(
            static fn (AggregateRow $row): array => self::group(
                $row->key,
                $row->key === null ? $none : $names[$row->key],
                new BalanceTotals($row->sum, Money::zero(), $row->count, 0),
                false,
            ),
            $rows,
        );
    }

    /** @return array<string, mixed> */
    private static function group(int|string|null $key, string $label, BalanceTotals $totals, bool $withReceipts): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'launched' => $totals->movements->amount(),
            'launched_label' => $totals->movements->format(),
            'received' => $withReceipts ? $totals->receipts->amount() : null,
            'received_label' => $withReceipts ? $totals->receipts->format() : null,
            'balance_label' => $withReceipts ? $totals->balance()->format() : null,
        ];
    }
}
