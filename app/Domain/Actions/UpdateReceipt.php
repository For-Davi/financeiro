<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use App\Domain\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Altera os recebimentos de uma lista de IDs com um {@see ReceiptPatch}. Tudo numa transação, com as
 * linhas travadas (`FOR UPDATE`): **todos ou nenhum**.
 *
 * Como a {@see UpdateMovements}, devolve uma {@see ReceiptChange} só para as linhas que **de fato
 * mudaram** (antes ≠ depois), na ordem do ID; linha que já tinha o valor pedido fica de fora e não
 * é regravada. Lista vazia = o pedido não mudava nada, e quem chama decide como avisar.
 *
 * Recusa ({@see ActionException}, nada gravado): patch vazio, valor abaixo de R$ 0,01, ID que não
 * existe mais ou já foi apagado, e devedor novo inexistente ou arquivado. Um recebimento de devedor
 * arquivado continua editável (só a troca **para** um devedor arquivado é recusada).
 */
final class UpdateReceipt
{
    public function __construct(
        private readonly ReceiptSelector $selector,
        private readonly ActiveEntityGuard $guard,
    ) {}

    /**
     * @param  array<int>  $ids
     * @return list<ReceiptChange>
     *
     * @throws ActionException
     */
    public function handle(array $ids, ReceiptPatch $patch): array
    {
        if ($patch->isEmpty()) {
            throw new ActionException('Não há nada para alterar.');
        }

        if ($patch->has('value') && ! $patch->get('value')->isPositive()) {
            throw new ActionException('O valor precisa ser de pelo menos '.Money::of('0.01')->format().'.');
        }

        return DB::transaction(function () use ($ids, $patch): array {
            $receipts = $this->selector->resolve($ids, lock: true);

            if ($patch->has('member_id')) {
                $this->guard->assertActive(EntityKind::Member, [$patch->get('member_id')]);
            }

            $changes = [];

            foreach ($receipts as $receipt) {
                $before = ReceiptChange::snapshot($receipt);

                $receipt->fill($this->attributesFor($patch));

                if (ReceiptChange::snapshot($receipt) === $before) {
                    continue;
                }

                $receipt->save();
                $changes[] = ReceiptChange::between($before, $receipt);
            }

            return $changes;
        });
    }

    /** @return array<string, mixed> */
    private function attributesFor(ReceiptPatch $patch): array
    {
        $attributes = [];

        if ($patch->has('value')) {
            $attributes['value'] = $patch->get('value')->amount();
        }

        if ($patch->has('date_receipt')) {
            $attributes['date_receipt'] = $patch->get('date_receipt')->toDateString();
        }

        if ($patch->has('period')) {
            $attributes['period'] = $patch->get('period')->value();
        }

        foreach (['member_id', 'description'] as $field) {
            if ($patch->has($field)) {
                $attributes[$field] = $patch->get($field);
            }
        }

        return $attributes;
    }
}
