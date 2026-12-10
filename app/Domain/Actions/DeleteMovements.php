<?php

namespace App\Domain\Actions;

use Illuminate\Support\Facades\DB;

/**
 * Apaga (soft delete, PROJETO.md 6.1 e 7, regra 6) os lançamentos de um {@see MovementScope}: só
 * esta parcela, todas do grupo, de N em diante (ou de N a M) ou IDs específicos. Nada é removido
 * do banco: a linha ganha `deleted_at` e some das consultas, e o `/desfazer` (F2-09) pode
 * restaurá-la a partir do {@see MovementChange}.
 *
 * Transação com as linhas travadas: **todas ou nenhuma**. Se alguma linha pedida não existe mais
 * ou já foi apagada, ou o escopo está vazio, lança {@see ActionException} e nada é apagado.
 * Devolve uma {@see MovementChange} por linha, na ordem das parcelas (`after.deleted_at`
 * preenchido).
 */
final class DeleteMovements
{
    public function __construct(private readonly MovementSelector $selector) {}

    /**
     * @return list<MovementChange>
     *
     * @throws ActionException
     */
    public function handle(MovementScope $scope): array
    {
        return DB::transaction(function () use ($scope): array {
            $changes = [];

            foreach ($this->selector->resolve($scope, lock: true) as $movement) {
                $before = MovementChange::snapshot($movement);

                $movement->delete();

                $changes[] = MovementChange::between($before, $movement);
            }

            return $changes;
        });
    }
}
