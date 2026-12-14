<?php

namespace App\Domain\Services;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\ActiveEntityGuard;
use App\Domain\Actions\UndoPendingAction;
use App\Domain\Enums\AuditSubject;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\IssueCode;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Domain\Enums\UndoOperation;
use App\Domain\Proposals\UndoProposal;
use App\Models\AuditLog;
use App\Models\PendingAction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * O "que ação desfazer" e o "o que isso mudaria" do `/desfazer` (F2-09; PROJETO.md, 4.3). **Só lê**:
 * quem grava é a {@see UndoPendingAction}, que chama o planejamento de novo, com as linhas travadas,
 * dentro da transação.
 *
 * **Qual ação:** a última ação confirmada do usuário que deixou linhas no `audit_logs` e ainda não foi
 * desfeita ({@see self::lastUndoable()}). Um desfazer em si nunca é alvo de outro desfazer: para ter
 * a ação de volta, o usuário a pede de novo. Pedir `/desfazer` duas vezes volta duas ações.
 *
 * **Como se decide o que fazer em cada linha:** só pelo `before`/`after` gravado ({@see UndoOperation}).
 *
 * **Quando não dá:** uma linha só é revertida se ainda está **exatamente como a ação a deixou**
 * (comparando os campos de domínio; de uma data/hora como `deleted_at` só importa se está preenchida).
 * Se alguém mexeu nela depois, desfazer perderia essa mudança: o plano acusa conflito e nada é
 * revertido (todas ou nenhuma). Restaurar ou voltar uma linha também exige que o devedor, a origem e a
 * categoria que ela tinha continuem existindo e ativos.
 */
final class UndoPlanner
{
    private const IDS_CHUNK = 500;

    /** Quantos IDs a mensagem de conflito lista antes de dizer "e mais N". */
    private const LISTED_IDS = 5;

    public function __construct(private readonly ActiveEntityGuard $entities) {}

    /** A última ação confirmada do usuário que ainda dá para desfazer; `null` se não há nenhuma. */
    public function lastUndoable(int $telegramUserId): ?PendingAction
    {
        return PendingAction::query()
            ->where('telegram_user_id', $telegramUserId)
            ->where('status', PendingStatus::Confirmed->value)
            ->where('type', '!=', PendingType::Undo->value)
            ->whereNotIn('id', $this->undoneTargets($telegramUserId))
            ->whereHas('auditLogs')
            ->orderByDesc('executed_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  bool  $lock  trava (`FOR UPDATE`) as linhas lidas; só para quem já está numa transação
     */
    public function plan(UndoProposal $proposal, bool $lock = false): UndoPlan
    {
        $target = Str::isUuid($proposal->targetId) ? PendingAction::query()->find($proposal->targetId) : null;
        $refusal = $this->refusal($target, $proposal);

        if ($refusal !== null) {
            return new UndoPlan($target, [], [new ProposalIssue(IssueCode::UndoUnavailable, $refusal)]);
        }

        $logs = AuditLog::query()->where('pending_action_id', $target->getKey())->orderBy('id')->get();

        if ($logs->isEmpty()) {
            return new UndoPlan($target, [], [new ProposalIssue(IssueCode::UndoUnavailable, 'Essa ação não deixou nada para desfazer.')]);
        }

        $rows = $this->currentRows($logs, $lock);
        $steps = [];
        $changed = [];

        foreach ($logs as $log) {
            $subject = AuditSubject::from($log->subject_type);
            $id = (int) $log->subject_id;
            $model = $rows[$subject->value][$id] ?? null;

            $steps[] = new UndoStep($subject, $id, $this->operation($subject, $log->before, $log->after), $log->before, $log->after, $model);

            if ($model === null || ! $this->unchanged($subject, $model, $log->after)) {
                $changed[$subject->value][] = $id;
            }
        }

        return new UndoPlan($target, $steps, [...$this->changedIssues($changed), ...$this->entityIssues($steps)]);
    }

    /** Por que a ação não pode ser desfeita; `null` se pode. */
    private function refusal(?PendingAction $target, UndoProposal $proposal): ?string
    {
        if ($target === null || (int) $target->telegram_user_id !== $proposal->authorId) {
            return 'Não encontrei a ação que seria desfeita.';
        }

        if ($target->status !== PendingStatus::Confirmed) {
            return 'Essa ação não foi confirmada, então não há o que desfazer.';
        }

        if ($target->type === PendingType::Undo) {
            return 'Não dá para desfazer um desfazer. Se quiser a ação de volta, peça de novo.';
        }

        if (in_array((string) $target->getKey(), $this->undoneTargets($proposal->authorId), true)) {
            return 'Essa ação já foi desfeita.';
        }

        return null;
    }

    /**
     * Os IDs das ações do usuário que um desfazer já reverteu. Conta só o desfazer que **deixou linhas
     * no `audit_logs`**, e não o que apenas está `confirmed`: na confirmação o próprio desfazer em
     * andamento já está marcado assim (dentro da transação, antes de gravar), e não pode se recusar.
     *
     * @return list<string>
     */
    private function undoneTargets(int $telegramUserId): array
    {
        return PendingAction::query()
            ->where('telegram_user_id', $telegramUserId)
            ->where('type', PendingType::Undo->value)
            ->where('status', PendingStatus::Confirmed->value)
            ->whereHas('auditLogs')
            ->pluck('payload')
            ->map(fn (mixed $payload): ?string => is_array($payload) && is_string($payload['target'] ?? null) ? $payload['target'] : null)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * As linhas de hoje, por tipo e ID. Lançamentos e recebimentos apagados também vêm.
     *
     * @param  Collection<int, AuditLog>  $logs
     * @return array<string, array<int, Model>>
     */
    private function currentRows(Collection $logs, bool $lock): array
    {
        $idsByType = [];

        foreach ($logs as $log) {
            $idsByType[$log->subject_type][] = (int) $log->subject_id;
        }

        $rows = [];

        foreach ($idsByType as $type => $ids) {
            $subject = AuditSubject::from($type);

            foreach (array_chunk(array_values(array_unique($ids)), self::IDS_CHUNK) as $chunk) {
                $query = $subject->modelClass()::query();

                if ($subject->usesSoftDeletes()) {
                    $query->withTrashed();
                }

                if ($lock) {
                    $query->lockForUpdate();
                }

                foreach ($query->whereKey($chunk)->get() as $model) {
                    $rows[$type][(int) $model->getKey()] = $model;
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function operation(AuditSubject $subject, ?array $before, ?array $after): UndoOperation
    {
        if ($subject->usesSoftDeletes()) {
            return match (true) {
                $before === null => UndoOperation::Remove,
                ($before['deleted_at'] ?? null) === null && ($after['deleted_at'] ?? null) !== null => UndoOperation::Restore,
                default => UndoOperation::Revert,
            };
        }

        $wasArchived = ($before['archived_at'] ?? null) !== null;
        $isArchived = ($after['archived_at'] ?? null) !== null;

        return match (true) {
            $before === null => UndoOperation::Archive,
            ! $wasArchived && $isArchived => UndoOperation::Unarchive,
            $wasArchived && ! $isArchived => UndoOperation::Archive,
            default => UndoOperation::Rename,
        };
    }

    /**
     * A linha ainda está como a ação a deixou? Compara os campos do `after`; nos de data/hora
     * (`deleted_at`, `archived_at`) só importa estar ou não preenchido.
     *
     * @param  array<string, mixed>|null  $after
     */
    private function unchanged(AuditSubject $subject, Model $model, ?array $after): bool
    {
        if ($after === null) {
            return false;
        }

        $current = $this->normalized($subject->snapshot($model));

        foreach ($this->normalized($after) as $field => $expected) {
            $actual = $current[$field] ?? null;

            $same = str_ends_with((string) $field, '_at')
                ? ($actual === null) === ($expected === null)
                : $actual === $expected;

            if (! $same) {
                return false;
            }
        }

        return true;
    }

    /**
     * Passa pelo JSON, como o `audit_logs` guarda, para os dois lados terem os mesmos tipos.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function normalized(array $state): array
    {
        return json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Um problema por tipo de linha que mudou depois da ação.
     *
     * @param  array<string, list<int>>  $changed
     * @return list<ProposalIssue>
     */
    private function changedIssues(array $changed): array
    {
        $issues = [];

        foreach ($changed as $type => $ids) {
            $issues[] = new ProposalIssue(IssueCode::UndoConflict, $this->changedMessage(AuditSubject::from($type), $ids));
        }

        return $issues;
    }

    /** @param  list<int>  $ids */
    private function changedMessage(AuditSubject $subject, array $ids): string
    {
        [$one, $many, $feminine] = match ($subject) {
            AuditSubject::Movement => ['lançamento', 'lançamentos', false],
            AuditSubject::Receipt => ['recebimento', 'recebimentos', false],
            AuditSubject::Member => ['devedor', 'devedores', false],
            AuditSubject::Origin => ['origem', 'origens', true],
            AuditSubject::Category => ['categoria', 'categorias', true],
            AuditSubject::User => ['usuário', 'usuários', false],
        };

        $listed = implode(', ', array_map(fn (int $id): string => "#{$id}", array_slice($ids, 0, self::LISTED_IDS)));
        $more = count($ids) - self::LISTED_IDS;

        if (count($ids) === 1) {
            return sprintf('%s %s %s mudou depois dessa ação: não dá para desfazer sem perder essa mudança.', $feminine ? 'A' : 'O', $one, $listed);
        }

        return sprintf(
            '%s %s %s%s mudaram depois dessa ação: não dá para desfazer sem perder essas mudanças.',
            $feminine ? 'As' : 'Os',
            $many,
            $listed,
            $more > 0 ? " e mais {$more}" : '',
        );
    }

    /**
     * Restaurar ou voltar um lançamento/recebimento devolve o devedor, a origem e a categoria que ele
     * tinha: se algum foi arquivado (ou não existe), o desfazer espera o usuário resolver.
     *
     * @param  list<UndoStep>  $steps
     * @return list<ProposalIssue>
     */
    private function entityIssues(array $steps): array
    {
        $ids = [];

        foreach ($steps as $step) {
            if (! $step->subject->usesSoftDeletes() || $step->operation === UndoOperation::Remove || $step->before === null) {
                continue;
            }

            foreach (EntityKind::cases() as $kind) {
                $ids[$kind->value][] = $step->before[$kind->value.'_id'] ?? null;
            }
        }

        $issues = [];

        foreach (EntityKind::cases() as $kind) {
            try {
                $this->entities->assertActive($kind, $ids[$kind->value] ?? []);
            } catch (ActionException $e) {
                $issues[] = new ProposalIssue(IssueCode::UndoConflict, 'Não dá para desfazer: '.$e->getMessage());
            }
        }

        return $issues;
    }
}
