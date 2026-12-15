<?php

namespace App\Domain\Queries;

use App\Domain\Services\BalanceGroup;
use App\Domain\Services\BalanceService;
use App\Domain\Services\BalanceTotals;
use App\Domain\Support\Money;
use App\Domain\Support\NameNormalizer;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Receipt;

/**
 * As consultas do dashboard (F6-08). **Só lê.** Saldo = lançamentos − recebimentos, por **competência**, como no
 * {@see BalanceService} que o bot usa (um teste exige o mesmo resultado nos mesmos filtros); aqui
 * entram também os filtros de origem e de categoria e a quebra por categoria e por ano.
 *
 * Os totais são a soma das competências, então as quebras sempre fecham com eles. A soma é do MySQL em DECIMAL e a
 * recomposição é em {@see Money} (bcmath): nenhum float no caminho.
 */
final class DashboardReader
{
    public function __construct(private readonly MovementReader $movements) {}

    /**
     * @param  ReceiptFilter|null  $receipts  o mesmo recorte para os recebimentos; nulo quando o filtro tem origem ou
     *                                        categoria, que recebimento não tem (decisão da Fase 6)
     */
    public function read(MovementFilter $movements, ?ReceiptFilter $receipts): DashboardData
    {
        $byPeriod = $this->periods($movements, $receipts);

        $totals = BalanceTotals::empty();

        foreach ($byPeriod as $period) {
            $totals = $totals->add($period->totals);
        }

        return new DashboardData(
            totals: $totals,
            byPeriod: $byPeriod,
            byYear: $this->years($byPeriod),
            byMember: $this->members($movements, $receipts),
            byOrigin: $this->movements->aggregate($movements, AggregateBy::Origin),
            byCategory: $this->movements->aggregate($movements, AggregateBy::Category),
        );
    }

    /**
     * As opções do filtro de ano.
     *
     * @param  list<int|null>  $always  anos que entram mesmo sem nada lançado neles (o corrente e o escolhido)
     * @return list<int> esses e os que têm competência em lançamento ou recebimento, do mais novo ao mais antigo
     */
    public function filterYears(array $always): array
    {
        return collect($always)
            ->merge(Movement::query()->toBase()->selectRaw('DISTINCT LEFT(period, 4) as y')->pluck('y'))
            ->merge(Receipt::query()->toBase()->selectRaw('DISTINCT LEFT(period, 4) as y')->pluck('y'))
            // Nulo (sem ano escolhido) e competência antiga fora do formato não viram opção.
            ->filter(fn (mixed $year): bool => preg_match('/^[1-9]\d{3}$/', (string) $year) === 1)
            ->map(fn (mixed $year): int => (int) $year)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();
    }

    /** @return list<BalanceGroup> */
    private function periods(MovementFilter $movements, ?ReceiptFilter $receipts): array
    {
        $merged = $this->merge(
            $this->movements->aggregate($movements, AggregateBy::Period),
            $receipts === null ? [] : $this->receiptsBy($receipts, 'period'),
        );
        ksort($merged, SORT_STRING);

        return array_map(
            static fn (string|int $period, BalanceTotals $totals): BalanceGroup => new BalanceGroup((string) $period, null, $totals),
            array_keys($merged),
            array_values($merged),
        );
    }

    /**
     * @param  list<BalanceGroup>  $periods  já em ordem, então os anos saem em ordem
     * @return list<BalanceGroup>
     */
    private function years(array $periods): array
    {
        $years = [];

        foreach ($periods as $period) {
            $year = substr((string) $period->key, 0, 4);
            $years[$year] = ($years[$year] ?? BalanceTotals::empty())->add($period->totals);
        }

        return array_map(
            static fn (string|int $year, BalanceTotals $totals): BalanceGroup => new BalanceGroup((string) $year, null, $totals),
            array_keys($years),
            array_values($years),
        );
    }

    /** @return list<BalanceGroup> quem mais deve primeiro; empate por nome; sem devedor por último */
    private function members(MovementFilter $movements, ?ReceiptFilter $receipts): array
    {
        $merged = $this->merge(
            $this->movements->aggregate($movements, AggregateBy::Member),
            $receipts === null ? [] : $this->receiptsBy($receipts, 'member_id'),
        );
        $names = Member::query()->whereIn('id', array_filter(array_keys($merged), 'is_int'))->pluck('name', 'id');
        $groups = [];

        foreach ($merged as $id => $totals) {
            $groups[] = $id === ''
                ? new BalanceGroup(null, null, $totals)
                : new BalanceGroup($id, $names->get($id), $totals);
        }

        usort($groups, static fn (BalanceGroup $a, BalanceGroup $b): int => ($a->key === null) <=> ($b->key === null)
            ?: $b->totals->balance()->compare($a->totals->balance())
            ?: NameNormalizer::normalize($a->label ?? '') <=> NameNormalizer::normalize($b->label ?? '')
            ?: ($a->key ?? 0) <=> ($b->key ?? 0));

        return $groups;
    }

    /** @return array<int|string, array{total: Money, count: int}> a chave é o valor da coluna (`''` quando é nulo) */
    private function receiptsBy(ReceiptFilter $filter, string $column): array
    {
        $rows = $filter->apply(Receipt::query())->toBase()
            ->select($column)
            ->selectRaw('COUNT(*) as n, SUM(value) as total')
            ->groupBy($column)
            ->get();

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[$row->{$column} ?? ''] = ['total' => Money::of((string) $row->total), 'count' => (int) $row->n];
        }

        return $grouped;
    }

    /**
     * Junta lançamentos e recebimentos pela mesma chave (uma chave pode existir só de um lado).
     *
     * @param  list<AggregateRow>  $movements
     * @param  array<int|string, array{total: Money, count: int}>  $receipts
     * @return array<int|string, BalanceTotals>
     */
    private function merge(array $movements, array $receipts): array
    {
        $merged = [];

        foreach ($movements as $row) {
            $merged[$row->key ?? ''] = new BalanceTotals($row->sum, Money::zero(), $row->count, 0);
        }

        foreach ($receipts as $key => $row) {
            $base = $merged[$key] ?? BalanceTotals::empty();

            $merged[$key] = new BalanceTotals($base->movements, $row['total'], $base->movementCount, $row['count']);
        }

        return $merged;
    }
}
