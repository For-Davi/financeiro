<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Para entidades que são arquivadas, nunca excluídas (membros, categorias e origens:
 * PROJETO.md, seções 6.1 e 7.7). Exige a coluna `archived_at` e o cast `datetime`.
 * Quem arquiva e desarquiva são as Actions `ArchiveEntity` e `UnarchiveEntity` (F2-03); a
 * auditoria é da `PendingActionService` (F2-05).
 */
trait Archivable
{
    /** Só as entidades não arquivadas. */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('archived_at'));
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
