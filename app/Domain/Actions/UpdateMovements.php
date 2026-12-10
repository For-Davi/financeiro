<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use App\Domain\Support\Money;
use App\Domain\Support\ParseException;
use App\Domain\Support\Period;
use App\Models\Movement;
use Illuminate\Support\Facades\DB;

/**
 * Altera os lançamentos de um {@see MovementScope} com um {@see MovementPatch}. Tudo numa
 * transação, com as linhas travadas (`FOR UPDATE`): **todas ou nenhuma**.
 *
 * Devolve uma {@see MovementChange} só para as linhas que **de fato mudaram** (antes ≠ depois), na
 * ordem das parcelas; linha que já tinha o valor pedido fica de fora e não é regravada. Lista
 * vazia = o pedido não mudava nada, e quem chama decide como avisar.
 *
 * Recusa ({@see ActionException}, nada gravado): patch vazio, valor abaixo de R$ 0,01, linhas que
 * não existem mais ou já foram apagadas, entidades inexistentes ou arquivadas, `period()` em mais
 * de uma linha (use `shiftPeriod()`) e deslocamento que tira o período do intervalo 0001–9999.
 */
final class UpdateMovements
{
    public function __construct(
        private readonly MovementSelector $selector,
        private readonly ActiveEntityGuard $guard,
    ) {}

    /**
     * @return list<MovementChange>
     *
     * @throws ActionException
     */
    public function handle(MovementScope $scope, MovementPatch $patch): array
    {
        if ($patch->isEmpty()) {
            throw new ActionException('Não há nada para alterar.');
        }

        if ($patch->has('value') && ! $patch->get('value')->isPositive()) {
            throw new ActionException('O valor precisa ser de pelo menos '.Money::of('0.01')->format().'.');
        }

        return DB::transaction(function () use ($scope, $patch): array {
            $movements = $this->selector->resolve($scope, lock: true);

            if ($patch->has('period') && count($movements) > 1) {
                throw new ActionException('Para mudar o período de várias parcelas de uma vez, informe o deslocamento em meses; o período exato só vale para um lançamento.');
            }

            foreach ([
                [EntityKind::Member, 'member_id'],
                [EntityKind::Origin, 'origin_id'],
                [EntityKind::Category, 'category_id'],
            ] as [$kind, $field]) {
                if ($patch->has($field)) {
                    $this->guard->assertActive($kind, [$patch->get($field)]);
                }
            }

            $changes = [];

            foreach ($movements as $movement) {
                $before = MovementChange::snapshot($movement);

                $movement->fill($this->attributesFor($movement, $patch));

                if (MovementChange::snapshot($movement) === $before) {
                    continue;
                }

                $movement->save();
                $changes[] = MovementChange::between($before, $movement);
            }

            return $changes;
        });
    }

    /** @return array<string, mixed> */
    private function attributesFor(Movement $movement, MovementPatch $patch): array
    {
        $attributes = [];

        if ($patch->has('value')) {
            $attributes['value'] = $patch->get('value')->amount();
        }

        if ($patch->has('date_buy')) {
            $attributes['date_buy'] = $patch->get('date_buy')->toDateString();
        }

        if ($patch->has('period')) {
            $attributes['period'] = $patch->get('period')->value();
        }

        if ($patch->has('shift_months')) {
            $attributes['period'] = $this->shifted($movement, $patch->get('shift_months'));
        }

        foreach (['member_id', 'origin_id', 'category_id', 'description'] as $field) {
            if ($patch->has($field)) {
                $attributes[$field] = $patch->get($field);
            }
        }

        return $attributes;
    }

    private function shifted(Movement $movement, int $months): string
    {
        try {
            return Period::parse((string) $movement->period)->addMonths($months)->value();
        } catch (ParseException) {
            throw new ActionException(sprintf(
                'Não dá para deslocar %+d mês(es) o período do lançamento #%d (%s): sairia do intervalo permitido.',
                $months,
                $movement->id,
                $movement->period,
            ));
        }
    }
}
