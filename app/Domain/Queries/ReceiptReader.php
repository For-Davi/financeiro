<?php

namespace App\Domain\Queries;

use App\Domain\Support\Money;
use App\Models\Receipt;

/**
 * Consulta de recebimentos para a tool `query_receipts` (seção 8.2). Só lê; apagados (soft delete) não
 * aparecem. A soma vem do MySQL em DECIMAL e volta como {@see Money}.
 *
 * Ordem: do mais novo ao mais antigo (competência, depois data em que o dinheiro entrou, depois id), para
 * que, se a lista for cortada, o que fica de fora seja o mais velho.
 */
final class ReceiptReader
{
    public const DEFAULT_LIMIT = 25;

    /** Teto de linhas por consulta (o resultado volta ao modelo como texto). */
    public const MAX_LIMIT = 100;

    public function search(ReceiptFilter $filter, int $limit = self::DEFAULT_LIMIT): ReceiptPage
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $totals = $filter->apply(Receipt::query())->toBase()
            ->selectRaw('COUNT(*) as n, SUM(value) as total')
            ->first();

        $rows = $filter->apply(Receipt::query())
            ->with('member:id,name')
            ->orderByDesc('period')->orderByDesc('date_receipt')->orderByDesc('id')
            ->limit($limit)
            ->get();

        return new ReceiptPage(
            $rows->all(),
            (int) $totals->n,
            Money::of($totals->total === null ? '0.00' : (string) $totals->total),
            $limit,
        );
    }
}
