<?php

namespace App\Domain\Queries;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementScope;
use App\Domain\Actions\MovementSelector;
use App\Domain\Support\Money;
use App\Domain\Support\NameNormalizer;
use App\Models\Movement;
use App\Models\Origin;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use InvalidArgumentException;

/**
 * Consultas de lançamentos para as tools de leitura (seção 8.2): lista, soma por grupo e parcelas de uma
 * compra. **Só lê.** Linhas apagadas (soft delete) nunca aparecem. Soma e contagem vêm do MySQL em
 * DECIMAL (exatas) e voltam como {@see Money}: nenhum float no caminho.
 *
 * Cadastros arquivados continuam aparecendo com o nome: consultar o histórico de quem foi arquivado é
 * justamente o uso.
 */
final class MovementReader
{
    public const DEFAULT_LIMIT = 25;

    /** Teto de linhas por consulta: o resultado volta ao modelo como texto, e cada linha custa tokens. */
    public const MAX_LIMIT = 100;

    public function __construct(private readonly MovementSelector $selector) {}

    /** Os lançamentos que casam com o filtro, na ordem pedida, cortados em `$limit` (1 a {@see self::MAX_LIMIT}). */
    public function search(MovementFilter $filter, MovementOrder $order = MovementOrder::DateBuyDesc, int $limit = self::DEFAULT_LIMIT): MovementPage
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $totals = $filter->apply(Movement::query())->toBase()
            ->selectRaw('COUNT(*) as n, SUM(value) as total')
            ->first();

        $rows = $order->apply($filter->apply(Movement::query()))
            ->with(['member:id,name', 'origin:id,name', 'category:id,name'])
            ->limit($limit)
            ->get();

        return new MovementPage($rows->all(), (int) $totals->n, self::sumOf($totals->total), $limit);
    }

    /**
     * Soma e contagem dos lançamentos que casam com o filtro, por grupo. Sem `$by` devolve **uma** linha
     * com o total (mesmo que seja zero). A média é de {@see AggregateRow::average()}.
     *
     * Ordem: competência do mais antigo ao mais novo; vencimento do dia 1 ao 31; devedor, origem e
     * categoria da maior soma para a menor. "Sem …" (chave nula) vai sempre por último.
     *
     * @return list<AggregateRow>
     */
    public function aggregate(MovementFilter $filter, ?AggregateBy $by = null): array
    {
        $query = $filter->apply(Movement::query())->toBase()->selectRaw('COUNT(*) as n, SUM(value) as total');

        if ($by === null) {
            $row = $query->first();

            return [new AggregateRow(null, null, self::sumOf($row->total), (int) $row->n)];
        }

        $groups = [];

        foreach ($query->addSelect($by->column())->groupBy($by->column())->get() as $row) {
            $groups[$row->{$by->column()} ?? ''] = ['sum' => self::sumOf($row->total), 'count' => (int) $row->n];
        }

        return match ($by) {
            AggregateBy::Period => $this->byPeriod($groups),
            AggregateBy::Payday => $this->byPayday($groups),
            default => $this->byEntity($by, $groups),
        };
    }

    /**
     * As parcelas da compra de um lançamento (`$movementId`) ou de um grupo (`$groupId`; se vierem os dois,
     * vale o grupo), na ordem das parcelas (`2/12` antes de `10/12`). Lançamento antigo do legado sem grupo
     * volta sozinho: não dá para adivinhar as outras parcelas.
     *
     * @return list<Movement> com devedor, origem e categoria carregados
     *
     * @throws ActionException id que não existe (ou já foi apagado), grupo vazio ou inválido
     * @throws InvalidArgumentException se não vier nenhum dos dois
     */
    public function installments(?int $movementId = null, ?string $groupId = null): array
    {
        if ($movementId === null && $groupId === null) {
            throw new InvalidArgumentException('Informe o id de um lançamento ou o id do grupo.');
        }

        if ($groupId === null) {
            $movement = Movement::query()->find($movementId);

            if ($movement === null) {
                throw new ActionException("Lançamento #{$movementId} não existe ou foi apagado.");
            }

            $rows = $movement->group_id === null
                ? [$movement]
                : $this->selector->resolve(MovementScope::group($movement->group_id));
        } else {
            $rows = $this->selector->resolve(MovementScope::group($groupId));
        }

        return EloquentCollection::make($rows)->load(['member:id,name', 'origin:id,name', 'category:id,name'])->all();
    }

    /**
     * @param  array<int|string, array{sum: Money, count: int}>  $groups
     * @return list<AggregateRow>
     */
    private function byPeriod(array $groups): array
    {
        ksort($groups, SORT_STRING);

        $rows = [];

        foreach ($groups as $period => $group) {
            $rows[] = new AggregateRow((string) $period, null, $group['sum'], $group['count']);
        }

        return $rows;
    }

    /**
     * Cada origem tem o seu vencimento; origens com o mesmo dia viram uma linha só.
     *
     * @param  array<int|string, array{sum: Money, count: int}>  $groups  por `origin_id`
     * @return list<AggregateRow>
     */
    private function byPayday(array $groups): array
    {
        $paydays = Origin::query()->whereIn('id', self::idsOf($groups))->pluck('payday', 'id');
        $merged = [];

        foreach ($groups as $originId => $group) {
            $payday = $originId === '' ? null : $paydays->get($originId);
            $current = $merged[$payday ?? ''] ?? ['sum' => Money::zero(), 'count' => 0];

            $merged[$payday ?? ''] = ['sum' => $current['sum']->add($group['sum']), 'count' => $current['count'] + $group['count']];
        }

        $rows = [];

        foreach ($merged as $payday => $group) {
            $rows[] = new AggregateRow($payday === '' ? null : (int) $payday, null, $group['sum'], $group['count']);
        }

        usort($rows, fn (AggregateRow $a, AggregateRow $b): int => ($a->key === null) <=> ($b->key === null)
            ?: ($a->key ?? 0) <=> ($b->key ?? 0));

        return $rows;
    }

    /**
     * @param  array<int|string, array{sum: Money, count: int}>  $groups
     * @return list<AggregateRow>
     */
    private function byEntity(AggregateBy $by, array $groups): array
    {
        $model = $by->entity()->modelClass();
        $names = $model::query()->whereIn('id', self::idsOf($groups))->pluck('name', 'id');
        $rows = [];

        foreach ($groups as $id => $group) {
            $rows[] = $id === ''
                ? new AggregateRow(null, null, $group['sum'], $group['count'])
                : new AggregateRow($id, $names->get($id), $group['sum'], $group['count']);
        }

        usort($rows, fn (AggregateRow $a, AggregateRow $b): int => ($a->key === null) <=> ($b->key === null)
            ?: $b->sum->compare($a->sum)
            ?: NameNormalizer::normalize($a->label ?? '') <=> NameNormalizer::normalize($b->label ?? '')
            ?: ($a->key ?? 0) <=> ($b->key ?? 0));

        return $rows;
    }

    /**
     * @param  array<int|string, mixed>  $groups
     * @return list<int>
     */
    private static function idsOf(array $groups): array
    {
        return array_values(array_filter(array_keys($groups), 'is_int'));
    }

    /** `SUM()` de nenhuma linha é `NULL`: vira zero. */
    private static function sumOf(mixed $total): Money
    {
        return Money::of($total === null ? '0.00' : (string) $total);
    }
}
