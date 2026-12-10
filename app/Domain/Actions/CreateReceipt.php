<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use App\Domain\Support\Money;
use App\Models\Receipt;
use Illuminate\Support\Facades\DB;

/**
 * Grava recebimentos em `receipts` (PROJETO.md, 6.3 e 7, regra 1: o saldo é lançamentos menos
 * recebimentos, por competência). Aceita vários de uma vez (uma confirmação só): **todos ou
 * nenhum**, numa transação. Devolve uma {@see ReceiptChange} por linha criada, na ordem.
 *
 * Revalida o que importa na hora de gravar (valor de pelo menos R$ 0,01; devedor existente e não
 * arquivado) e lança {@see ActionException} sem gravar nada. Alertas (valor alto, data estranha…)
 * são do `ProposalValidator` (F2-04).
 */
final class CreateReceipt
{
    public function __construct(private readonly ActiveEntityGuard $guard) {}

    /**
     * @return list<ReceiptChange>
     *
     * @throws ActionException
     */
    public function handle(NewReceipt ...$receipts): array
    {
        if ($receipts === []) {
            throw new ActionException('Não há nenhum recebimento para registrar.');
        }

        foreach ($receipts as $receipt) {
            if (! $receipt->value->isPositive()) {
                throw new ActionException('O valor precisa ser de pelo menos '.Money::of('0.01')->format().'.');
            }
        }

        return DB::transaction(function () use ($receipts): array {
            $this->guard->assertActive(EntityKind::Member, array_map(fn (NewReceipt $r): int => $r->memberId, $receipts));

            $changes = [];

            foreach ($receipts as $receipt) {
                $row = Receipt::create([
                    'value' => $receipt->value->amount(),
                    'period' => $receipt->period->value(),
                    'date_receipt' => $receipt->dateReceipt->toDateString(),
                    'member_id' => $receipt->memberId,
                    'description' => $receipt->description,
                ]);

                $changes[] = ReceiptChange::created($row);
            }

            return $changes;
        });
    }
}
