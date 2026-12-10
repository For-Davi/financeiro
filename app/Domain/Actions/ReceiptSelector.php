<?php

namespace App\Domain\Actions;

use App\Models\Receipt;

/**
 * IDs → linhas de `receipts`. Recebimento não tem grupo nem parcelas: o escopo é **só por IDs**
 * (PROJETO.md, 7, regra 6, vale para lançamentos; aqui é a forma mais simples dela). Só enxerga
 * recebimentos **não apagados** (soft delete) e devolve na ordem do ID.
 *
 * Como o {@see MovementSelector}, nunca devolve uma seleção pela metade: se algum ID pedido não
 * existe (ou já foi apagado), lança {@see ActionException}.
 */
final class ReceiptSelector
{
    /**
     * @param  array<int>  $ids  repetidos são ignorados
     * @param  bool  $lock  `FOR UPDATE` nas linhas; só faz sentido dentro de uma transação
     * @return list<Receipt>
     *
     * @throws ActionException
     */
    public function resolve(array $ids, bool $lock = false): array
    {
        $ids = $this->checkedIds($ids);

        $query = Receipt::query();

        if ($lock) {
            $query->lockForUpdate();
        }

        $found = $query->whereKey($ids)->orderBy('id')->get();
        $missing = array_values(array_diff($ids, $found->modelKeys()));

        if ($missing !== []) {
            throw new ActionException($this->missingMessage($missing));
        }

        return $found->all();
    }

    /**
     * @param  array<int>  $ids
     * @return list<int>
     *
     * @throws ActionException
     */
    private function checkedIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            throw new ActionException('Informe pelo menos um recebimento.');
        }

        foreach ($ids as $id) {
            if (! is_int($id) || $id < 1) {
                throw new ActionException('Identificador de recebimento inválido.');
            }
        }

        return $ids;
    }

    /** @param  list<int>  $ids */
    private function missingMessage(array $ids): string
    {
        $list = implode(', ', array_map(fn (int $id): string => '#'.$id, $ids));

        return count($ids) === 1
            ? "Recebimento {$list} não existe ou já foi apagado."
            : "Recebimentos {$list} não existem ou já foram apagados.";
    }
}
