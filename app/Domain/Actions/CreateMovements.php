<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use App\Domain\Support\Money;
use App\Domain\Support\ParseException;
use App\Models\Movement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Grava compras como linhas de `movements` (PROJETO.md, 7.2 e 7.3): para `quantity = N`, N linhas,
 * a linha *i* com `period = início + (i − 1) meses`, `installment = "i/N"` e o **mesmo `group_id`**
 * (uuid novo por compra; compra à vista é `1/1` com grupo próprio). `value` é por parcela.
 *
 * Aceita várias compras de uma vez (`propose_movements(itens[])` é uma confirmação só): **todas
 * ou nenhuma**, numa transação. Devolve uma {@see MovementChange} por linha criada, na ordem.
 *
 * Revalida o que importa na hora de gravar (quantidade de 1 a 1000, valor por parcela de pelo
 * menos R$ 0,01, período dentro de 0001–9999, entidades existentes e não arquivadas) e lança
 * {@see ActionException} sem gravar nada. Alertas (data absurda, valor alto, duplicata…) são do
 * `ProposalValidator` (F2-04): aqui só o que impede a gravação.
 */
final class CreateMovements
{
    public function __construct(private readonly ActiveEntityGuard $guard) {}

    /**
     * @return list<MovementChange>
     *
     * @throws ActionException
     */
    public function handle(NewMovements ...$purchases): array
    {
        if ($purchases === []) {
            throw new ActionException('Não há nada para lançar.');
        }

        foreach ($purchases as $purchase) {
            $this->assertValid($purchase);
        }

        return DB::transaction(function () use ($purchases): array {
            $this->guard->assertActive(EntityKind::Member, array_map(fn (NewMovements $p): int => $p->memberId, $purchases));
            $this->guard->assertActive(EntityKind::Origin, array_map(fn (NewMovements $p): ?int => $p->originId, $purchases));
            $this->guard->assertActive(EntityKind::Category, array_map(fn (NewMovements $p): ?int => $p->categoryId, $purchases));

            $changes = [];

            foreach ($purchases as $purchase) {
                $groupId = (string) Str::uuid();

                foreach ($purchase->installmentValues() as $index => $value) {
                    $movement = Movement::create([
                        'group_id' => $groupId,
                        'value' => $value->amount(),
                        'date_buy' => $purchase->dateBuy->toDateString(),
                        'period' => $purchase->firstPeriod->addMonths($index)->value(),
                        'member_id' => $purchase->memberId,
                        'origin_id' => $purchase->originId,
                        'category_id' => $purchase->categoryId,
                        'description' => $purchase->description,
                        'installment' => ($index + 1).'/'.$purchase->quantity,
                    ]);

                    $changes[] = MovementChange::created($movement);
                }
            }

            return $changes;
        });
    }

    /** O que dá para conferir sem o banco. */
    private function assertValid(NewMovements $purchase): void
    {
        if ($purchase->quantity < NewMovements::MIN_QUANTITY || $purchase->quantity > NewMovements::MAX_QUANTITY) {
            throw new ActionException(sprintf(
                'A quantidade de parcelas deve ficar entre %d e %d (veio %d).',
                NewMovements::MIN_QUANTITY,
                NewMovements::MAX_QUANTITY,
                $purchase->quantity,
            ));
        }

        // Em qualquer modo a menor parcela é a primeira (a última absorve a sobra).
        if (! $purchase->installmentValues()[0]->isPositive()) {
            throw new ActionException($this->tooSmallMessage($purchase));
        }

        try {
            $purchase->firstPeriod->addMonths($purchase->quantity - 1);
        } catch (ParseException) {
            throw new ActionException(sprintf(
                'Com %d parcelas a partir de %s, o período da última sairia do intervalo de anos permitido (0001 a 9999).',
                $purchase->quantity,
                $purchase->firstPeriod->label(),
            ));
        }
    }

    private function tooSmallMessage(NewMovements $purchase): string
    {
        $minimum = Money::of('0.01')->format();

        if ($purchase->quantity > 1 && $purchase->amount->isPositive()) {
            return sprintf(
                '%s em %dx deixaria menos de %s por parcela.',
                $purchase->amount->format(),
                $purchase->quantity,
                $minimum,
            );
        }

        return "O valor precisa ser de pelo menos {$minimum}.";
    }
}
