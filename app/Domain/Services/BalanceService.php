<?php

namespace App\Domain\Services;

use App\Domain\Support\Money;
use App\Domain\Support\NameNormalizer;
use App\Domain\Support\Period;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Saldo devedor (PROJETO.md, seção 7, regra 1): `Σ lançamentos − Σ recebimentos`, filtrado por devedor
 * e por **competência** (`period`), nunca pela data da compra nem pela do recebimento.
 *
 * Só lê. Linhas apagadas (soft delete) não contam. A soma é feita pelo MySQL em DECIMAL (exata) e
 * recomposta em {@see Money} (bcmath): nenhum float no caminho. As quebras (mês, origem, devedor) vêm
 * das mesmas linhas do total, então sempre somam o total.
 *
 * Sem `$from`/`$to` o recorte é "todas as competências": quem pergunta (a tool `get_balance`, que o
 * agente chama com o ano que o usuário disse) é que decide o intervalo.
 */
final class BalanceService
{
    /**
     * @param  int|null  $memberId  nulo = todos os devedores (e `byMember` vem preenchido)
     * @param  Period|null  $from  competência inicial, inclusive
     * @param  Period|null  $to  competência final, inclusive
     *
     * @throws InvalidArgumentException se `$from` vem depois de `$to`
     */
    public function balance(?int $memberId = null, ?Period $from = null, ?Period $to = null): Balance
    {
        if ($from !== null && $to !== null && $from->isAfter($to)) {
            throw new InvalidArgumentException('A competência inicial vem depois da final.');
        }

        $scope = static fn (Builder $query): Builder => $query
            ->when($memberId !== null, fn (Builder $q) => $q->where('member_id', $memberId))
            ->when($from !== null, fn (Builder $q) => $q->where('period', '>=', $from->value()))
            ->when($to !== null, fn (Builder $q) => $q->where('period', '<=', $to->value()));

        $movements = fn (string $column): array => $this->grouped($scope(Movement::query()), $column);
        $receipts = fn (string $column): array => $this->grouped($scope(Receipt::query()), $column);

        $byPeriod = $this->merge($movements('period'), $receipts('period'));
        ksort($byPeriod, SORT_STRING);

        $totals = BalanceTotals::empty();

        foreach ($byPeriod as $periodTotals) {
            $totals = $totals->add($periodTotals);
        }

        return new Balance(
            memberId: $memberId,
            from: $from,
            to: $to,
            totals: $totals,
            byPeriod: array_values(array_map(
                static fn (string|int $period, BalanceTotals $t): BalanceGroup => new BalanceGroup((string) $period, null, $t),
                array_keys($byPeriod),
                $byPeriod,
            )),
            byOrigin: $this->originsOf($movements('origin_id')),
            byMember: $memberId === null ? $this->membersOf($this->merge($movements('member_id'), $receipts('member_id'))) : [],
        );
    }

    /**
     * Soma e conta as linhas agrupando por uma coluna. A chave é o valor da coluna (`''` quando é nulo).
     *
     * @return array<int|string, array{total: Money, count: int}>
     */
    private function grouped(Builder $query, string $column): array
    {
        $rows = $query->toBase()
            ->select($column)
            ->selectRaw('COUNT(*) as n, SUM(value) as total')
            ->groupBy($column)
            ->get();

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[$row->{$column} ?? ''] = [
                'total' => Money::of((string) $row->total),
                'count' => (int) $row->n,
            ];
        }

        return $grouped;
    }

    /**
     * Junta lançamentos e recebimentos pela mesma chave (uma chave pode existir só de um lado).
     *
     * @param  array<int|string, array{total: Money, count: int}>  $movements
     * @param  array<int|string, array{total: Money, count: int}>  $receipts
     * @return array<int|string, BalanceTotals>
     */
    private function merge(array $movements, array $receipts): array
    {
        $merged = [];

        foreach ($movements as $key => $row) {
            $merged[$key] = new BalanceTotals($row['total'], Money::zero(), $row['count'], 0);
        }

        foreach ($receipts as $key => $row) {
            $base = $merged[$key] ?? BalanceTotals::empty();

            $merged[$key] = new BalanceTotals($base->movements, $row['total'], $base->movementCount, $row['count']);
        }

        return $merged;
    }

    /**
     * @param  array<int|string, array{total: Money, count: int}>  $rows  lançamentos por `origin_id`
     * @return list<OriginBalance> com vencimento (do dia 1 ao 31) → sem vencimento → sem origem
     */
    private function originsOf(array $rows): array
    {
        $origins = Origin::query()->whereIn('id', array_filter(array_keys($rows), 'is_int'))->get()->keyBy('id');
        $list = [];

        foreach ($rows as $key => $row) {
            /** @var Origin|null $origin */
            $origin = $key === '' ? null : $origins->get($key);

            $list[] = new OriginBalance(
                originId: $origin?->id,
                name: $origin?->name,
                kind: $origin?->kind,
                payday: $origin?->payday,
                archived: $origin?->isArchived() ?? false,
                total: $row['total'],
                count: $row['count'],
            );
        }

        usort($list, static fn (OriginBalance $a, OriginBalance $b): int => [
            $a->originId === null ? 2 : ($a->payday === null ? 1 : 0),
            $a->payday ?? 0,
            NameNormalizer::normalize($a->name ?? ''),
            $a->originId ?? 0,
        ] <=> [
            $b->originId === null ? 2 : ($b->payday === null ? 1 : 0),
            $b->payday ?? 0,
            NameNormalizer::normalize($b->name ?? ''),
            $b->originId ?? 0,
        ]);

        return $list;
    }

    /**
     * @param  array<int|string, BalanceTotals>  $rows  por `member_id` (`''` = sem devedor)
     * @return list<BalanceGroup> pelo nome (sem acento e caixa), sem devedor por último
     */
    private function membersOf(array $rows): array
    {
        $names = Member::query()->whereIn('id', array_filter(array_keys($rows), 'is_int'))->pluck('name', 'id');
        $groups = [];

        foreach ($rows as $key => $totals) {
            $groups[] = $key === ''
                ? new BalanceGroup(null, null, $totals)
                : new BalanceGroup($key, $names->get($key), $totals);
        }

        usort($groups, static fn (BalanceGroup $a, BalanceGroup $b): int => [
            $a->key === null ? 1 : 0,
            NameNormalizer::normalize($a->label ?? ''),
            $a->key ?? 0,
        ] <=> [
            $b->key === null ? 1 : 0,
            NameNormalizer::normalize($b->label ?? ''),
            $b->key ?? 0,
        ]);

        return $groups;
    }
}
