<?php

namespace App\Domain\Actions;

use App\Models\Movement;

/**
 * {@see MovementScope} → linhas de `movements`. Só enxerga lançamentos **não apagados** (soft
 * delete) e devolve na ordem das parcelas (1, 2, … 10, 11: a ordem é numérica, não a do texto
 * `"10/12"` × `"2/12"`).
 *
 * Nunca devolve uma seleção pela metade: se algum ID pedido não existe (ou já foi apagado), ou se
 * o grupo/intervalo está vazio, lança {@see ActionException}. Assim a pendência que mirava linhas
 * que mudaram depois do preview falha inteira em vez de atingir só parte.
 */
final class MovementSelector
{
    /**
     * @param  bool  $lock  `FOR UPDATE` nas linhas; só faz sentido dentro de uma transação
     * @return list<Movement>
     *
     * @throws ActionException
     */
    public function resolve(MovementScope $scope, bool $lock = false): array
    {
        $query = Movement::query();

        if ($lock) {
            $query->lockForUpdate();
        }

        if ($scope->isByIds()) {
            $found = $query->whereKey($scope->ids)->get();
            $missing = array_values(array_diff($scope->ids, $found->modelKeys()));

            if ($missing !== []) {
                throw new ActionException($this->missingMessage($missing));
            }
        } else {
            $found = $query->where('group_id', $scope->groupId)->get();

            if ($scope->from !== null) {
                $found = $found->filter(function (Movement $movement) use ($scope): bool {
                    $number = self::installmentNumber($movement->installment);

                    return $number !== null
                        && $number >= $scope->from
                        && ($scope->to === null || $number <= $scope->to);
                });
            }

            if ($found->isEmpty()) {
                throw new ActionException($this->emptyMessage($scope));
            }
        }

        $movements = $found->all();

        usort($movements, fn (Movement $a, Movement $b): int => [self::installmentNumber($a->installment) ?? PHP_INT_MAX, $a->id]
            <=> [self::installmentNumber($b->installment) ?? PHP_INT_MAX, $b->id]);

        return $movements;
    }

    /** O `i` de `"i/N"`; `null` se não tem parcela ou o texto não é `i/N` (ex.: o `''` do legado). */
    public static function installmentNumber(?string $installment): ?int
    {
        if ($installment === null || preg_match('/^(\d+)\/\d+$/', $installment, $m) !== 1) {
            return null;
        }

        return (int) $m[1];
    }

    /** @param  list<int>  $ids */
    private function missingMessage(array $ids): string
    {
        $list = implode(', ', array_map(fn (int $id): string => '#'.$id, $ids));

        return count($ids) === 1
            ? "Lançamento {$list} não existe ou já foi apagado."
            : "Lançamentos {$list} não existem ou já foram apagados.";
    }

    private function emptyMessage(MovementScope $scope): string
    {
        if ($scope->from === null) {
            return 'Esse grupo não tem lançamentos ativos.';
        }

        return match (true) {
            $scope->to === null => "Nenhuma parcela ativa da {$scope->from} em diante nesse grupo.",
            $scope->to === $scope->from => "A parcela {$scope->from} não existe ou já foi apagada nesse grupo.",
            default => "Nenhuma parcela ativa da {$scope->from} à {$scope->to} nesse grupo.",
        };
    }
}
