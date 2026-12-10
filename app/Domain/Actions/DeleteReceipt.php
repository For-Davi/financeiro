<?php

namespace App\Domain\Actions;

use Illuminate\Support\Facades\DB;

/**
 * Apaga (soft delete, PROJETO.md 6.1) os recebimentos de uma lista de IDs. Nada é removido do
 * banco: a linha ganha `deleted_at` e some das consultas e do saldo, e o `/desfazer` (F2-09) pode
 * restaurá-la a partir do {@see ReceiptChange}.
 *
 * Transação com as linhas travadas: **todos ou nenhum**. Se algum ID pedido não existe mais ou já
 * foi apagado, lança {@see ActionException} e nada é apagado. Devolve uma {@see ReceiptChange} por
 * linha, na ordem do ID (`after.deleted_at` preenchido).
 */
final class DeleteReceipt
{
    public function __construct(private readonly ReceiptSelector $selector) {}

    /**
     * @param  array<int>  $ids
     * @return list<ReceiptChange>
     *
     * @throws ActionException
     */
    public function handle(array $ids): array
    {
        return DB::transaction(function () use ($ids): array {
            $changes = [];

            foreach ($this->selector->resolve($ids, lock: true) as $receipt) {
                $before = ReceiptChange::snapshot($receipt);

                $receipt->delete();

                $changes[] = ReceiptChange::between($before, $receipt);
            }

            return $changes;
        });
    }
}
