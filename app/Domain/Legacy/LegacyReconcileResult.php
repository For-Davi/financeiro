<?php

namespace App\Domain\Legacy;

final readonly class LegacyReconcileResult
{
    /**
     * @param  array<string, ReconcileTotals>  $tables  por tabela, na ordem das FKs
     * @param  list<ReconcileGroup>  $groups  membro × período, de movements e receipts
     * @param  list<ReconcileRows>  $rows  uma entrada por tabela, na mesma ordem
     */
    public function __construct(
        public array $tables,
        public array $groups,
        public array $rows,
    ) {}

    /** @return array<string, ReconcileTotals> só as tabelas cuja contagem ou soma não fecha */
    public function tablesWithDifferences(): array
    {
        return array_filter($this->tables, fn (ReconcileTotals $t): bool => ! $t->matches());
    }

    /** @return list<ReconcileGroup> */
    public function groupsWithDifferences(): array
    {
        return array_values(array_filter($this->groups, fn (ReconcileGroup $g): bool => ! $g->totals->matches()));
    }

    /** @return list<ReconcileRows> */
    public function rowsWithDifferences(): array
    {
        return array_values(array_filter($this->rows, fn (ReconcileRows $r): bool => ! $r->isEmpty()));
    }

    /** Quantidade total de achados (tabelas + grupos + linhas): zero quer dizer "fecha ao centavo". */
    public function differenceCount(): int
    {
        return count($this->tablesWithDifferences())
            + count($this->groupsWithDifferences())
            + array_sum(array_map(fn (ReconcileRows $r): int => $r->count(), $this->rows));
    }

    public function matches(): bool
    {
        return $this->differenceCount() === 0;
    }
}
