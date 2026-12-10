<?php

namespace App\Domain\Actions;

use App\Domain\Enums\AuditSubject;
use App\Domain\Enums\UndoOperation;
use App\Domain\Proposals\UndoProposal;
use App\Domain\Services\ProposalIssue;
use App\Domain\Services\UndoPlanner;
use App\Domain\Services\UndoStep;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Reverte uma ação já confirmada (F2-09): o `/desfazer` depois do ✅. Numa transação, com as linhas
 * travadas, **todas ou nenhuma**: o {@see UndoPlanner} é consultado de novo aqui (o banco pode ter
 * mudado desde o preview) e qualquer problema vira {@see ActionException} sem nada gravado.
 *
 * Cada linha volta para o `before` que o `audit_logs` guardou:
 *
 *  - lançamento/recebimento criado → apagado (soft delete); apagado → restaurado; alterado → campos de
 *    volta ao que eram;
 *  - entidade: criada ou desarquivada → **arquivada** (entidade nunca é excluída, seção 7, regra 7);
 *    arquivada → desarquivada; renomeada → nome de volta. As três passam pelas Actions de entidade,
 *    que conferem as próprias regras (nome já usado por outra, por exemplo).
 *
 * Devolve o antes/depois de cada linha mexida, no mesmo formato das outras Actions: o serviço grava
 * esse rastro no `audit_logs` (com `action = undo`), e o `/desfazer` não perde a história.
 */
final class UndoPendingAction
{
    public function __construct(
        private readonly UndoPlanner $planner,
        private readonly RenameEntity $rename,
        private readonly ArchiveEntity $archive,
        private readonly UnarchiveEntity $unarchive,
    ) {}

    /**
     * @return list<MovementChange|ReceiptChange|EntityChange>
     *
     * @throws ActionException
     */
    public function handle(UndoProposal $proposal): array
    {
        return DB::transaction(function () use ($proposal): array {
            $plan = $this->planner->plan($proposal, lock: true);

            if (! $plan->isValid()) {
                throw new ActionException(implode(' ', array_map(fn (ProposalIssue $issue): string => $issue->message, $plan->issues)));
            }

            return array_map(fn (UndoStep $step): MovementChange|ReceiptChange|EntityChange => $this->apply($step), $plan->steps);
        });
    }

    private function apply(UndoStep $step): MovementChange|ReceiptChange|EntityChange
    {
        $kind = $step->entityKind();

        if ($kind !== null) {
            return match ($step->operation) {
                UndoOperation::Rename => $this->rename->handle($kind, $step->id, (string) ($step->before['name'] ?? '')),
                UndoOperation::Archive => $this->archive->handle($kind, $step->id),
                UndoOperation::Unarchive => $this->unarchive->handle($kind, $step->id),
                default => throw new LogicException('Operação sem sentido para entidade: '.$step->operation->value),
            };
        }

        /** @var Model $row o plano válido garante que a linha existe */
        $row = $step->current;
        $before = $step->subject->snapshot($row);

        match ($step->operation) {
            UndoOperation::Remove => $row->delete(),
            UndoOperation::Restore => $row->restore(),
            UndoOperation::Revert => $row->forceFill(Arr::except($step->before ?? [], ['deleted_at']))->save(),
            default => throw new LogicException('Operação sem sentido para lançamento ou recebimento: '.$step->operation->value),
        };

        return $step->subject === AuditSubject::Movement
            ? MovementChange::between($before, $row)
            : ReceiptChange::between($before, $row);
    }
}
