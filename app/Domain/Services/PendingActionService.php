<?php

namespace App\Domain\Services;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\EntityChange;
use App\Domain\Actions\MovementChange;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Enums\AuditSubject;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\Role;
use App\Domain\Proposals\InvalidProposalPayload;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\UndoProposal;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O ciclo de vida de uma proposta (PROJETO.md, 4.1 e 4.2): **propor**, **revisar**, **confirmar**,
 * **cancelar** e **expirar**. É a única porta por onde a IA e os comandos chegam ao banco de domínio:
 * quem propõe só grava uma linha em `pending_actions`; o PHP grava de verdade depois do clique de um
 * admin, pela Action do tipo ({@see ProposalRunner}), junto com o `audit_logs`.
 *
 * Não fala com o Telegram: devolve resultados ({@see ProposalResult}, {@see DecisionResult}) e quem
 * edita a mensagem e responde ao callback (F2-07) decide o texto.
 *
 * 🔒 **Quem decide:** confirmar e cancelar só valem para o **autor** da pendência e só se ele ainda
 * for **admin** no `.env` (a autoridade é o `.env`, não a coluna `role`). Propor também exige admin.
 *
 * **Idempotência:** a confirmação *reivindica* a pendência com um UPDATE condicional
 * (`status = 'pending' AND expires_at > agora`); quem leva 0 linhas não grava nada. Clique duplo,
 * botão antigo e dois processos ao mesmo tempo gravam **uma vez só**. O prazo é conferido no próprio
 * UPDATE, então uma proposta vencida nunca é confirmada mesmo que o `pending:expire` ainda não tenha
 * passado.
 */
final class PendingActionService
{
    private const NOT_FOUND = 'Não encontrei essa proposta.';

    public function __construct(
        private readonly ProposalRunner $runner,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Valida e, se não houver erro, salva a proposta aguardando o clique (vale por
     * `financeiro.rules.pending_ttl_minutes`). Com erro de validação não grava nada: o
     * {@see ProposalResult} diz o que corrigir.
     *
     * @throws ActionException quem propõe não é admin
     */
    public function propose(TelegramUser $author, int $chatId, Proposal $proposal): ProposalResult
    {
        if (Role::forTelegramId($author->telegram_id)?->canWrite() !== true) {
            throw new ActionException('Só quem administra o bot pode pedir alterações.');
        }

        // O desfazer carrega o autor no payload: só se desfaz a própria ação (conferido de novo na gravação).
        if ($proposal instanceof UndoProposal && $proposal->authorId !== (int) $author->getKey()) {
            throw new ActionException('Só dá para desfazer as suas próprias ações.');
        }

        $validation = $this->runner->validate($proposal);

        if (! $validation->isValid()) {
            return new ProposalResult(null, $validation);
        }

        $pending = PendingAction::query()->create([
            'telegram_user_id' => $author->getKey(),
            'chat_id' => $chatId,
            'type' => $proposal->type(),
            'payload' => $proposal->toPayload(),
            'status' => PendingStatus::Pending,
            'expires_at' => $this->newExpiry(),
        ]);

        return new ProposalResult($pending, $validation);
    }

    /**
     * Troca o conteúdo de uma proposta que ainda espera o clique ("é 2026", "muda para 12x"): o
     * novo conteúdo é revalidado, o `payload` é atualizado e o prazo recomeça. O **tipo** não muda
     * (para isso, cancele e proponha de novo). Com erro de validação a proposta antiga fica como estava.
     *
     * @throws ActionException proposta inexistente, de outro usuário, já resolvida, vencida, ou de outro tipo
     */
    public function revise(string $id, int $actorTelegramId, Proposal $revised): ProposalResult
    {
        $pending = PendingAction::query()->with('user')->find($id);

        if ($pending === null || ! $this->mayDecide($pending, $actorTelegramId)) {
            throw new ActionException(self::NOT_FOUND);
        }

        if ($revised->type() !== $pending->type) {
            throw new ActionException('Não dá para trocar o tipo de uma proposta: cancele esta e faça um novo pedido.');
        }

        $this->assertStillOpen($id);

        $validation = $this->runner->validate($revised);

        if (! $validation->isValid()) {
            return new ProposalResult(null, $validation);
        }

        $updated = PendingAction::query()
            ->whereKey($id)
            ->where('status', PendingStatus::Pending->value)
            ->where('expires_at', '>', now())
            ->update([
                'payload' => json_encode($revised->toPayload(), JSON_THROW_ON_ERROR),
                'expires_at' => $this->newExpiry(),
            ]);

        if ($updated === 0) {
            // Entre a leitura e a gravação alguém confirmou, cancelou ou o prazo venceu.
            $this->assertStillOpen($id);

            throw new ActionException('Não consegui atualizar a proposta. Tente de novo.');
        }

        return new ProposalResult(PendingAction::query()->findOrFail($id), $validation);
    }

    /**
     * O clique em ✅: reivindica a pendência, grava pela Action do tipo e escreve o `audit_logs`, tudo
     * na mesma transação. Se uma regra de domínio recusar, nada fica gravado e a pendência vira
     * `failed` com o motivo em `result`. Um erro inesperado (banco fora do ar…) sobe como exceção e
     * a pendência continua `pending`, para tentar de novo.
     */
    public function confirm(string $id, int $actorTelegramId): DecisionResult
    {
        $pending = $this->target($id, $actorTelegramId);

        if ($pending instanceof DecisionResult) {
            return $pending;
        }

        try {
            return DB::transaction(function () use ($pending): DecisionResult {
                if (! $this->claim($pending, PendingStatus::Confirmed)) {
                    return $this->notClaimed($pending);
                }

                $pending->refresh();

                $changes = $this->runner->execute($pending->proposal());

                $this->audit->record(
                    (int) $pending->telegram_user_id,
                    (string) $pending->getKey(),
                    $pending->type->auditAction(),
                    $changes,
                );

                $pending->update(['result' => $this->summary($changes)]);

                return DecisionResult::confirmed($pending, $changes);
            });
        } catch (ActionException $e) {
            return $this->fail($pending, $e->getMessage());
        } catch (InvalidProposalPayload $e) {
            report($e);

            return $this->fail($pending, 'Não consegui ler esta proposta. Faça o pedido de novo.');
        }
    }

    /** O clique em ❌: encerra a pendência sem gravar nada no domínio. */
    public function cancel(string $id, int $actorTelegramId): DecisionResult
    {
        $pending = $this->target($id, $actorTelegramId);

        if ($pending instanceof DecisionResult) {
            return $pending;
        }

        if (! $this->claim($pending, PendingStatus::Cancelled)) {
            return $this->notClaimed($pending);
        }

        return DecisionResult::cancelled($pending->refresh());
    }

    /**
     * Marca como `expired` o que passou do prazo sem clique (é o que o comando agendado
     * `pending:expire` chama) e devolve essas pendências, para quem editar as mensagens no Telegram.
     *
     * @return Collection<int, PendingAction>
     */
    public function expireOverdue(): Collection
    {
        $ids = PendingAction::query()
            ->where('status', PendingStatus::Pending->value)
            ->where('expires_at', '<=', now())
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return new Collection;
        }

        PendingAction::query()
            ->whereIn('id', $ids)
            ->where('status', PendingStatus::Pending->value)
            ->update(['status' => PendingStatus::Expired->value]);

        return PendingAction::query()
            ->whereIn('id', $ids)
            ->where('status', PendingStatus::Expired->value)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * As propostas do chat que ainda esperam o clique (e não venceram), da mais antiga para a mais
     * nova: vão no contexto do agente ("pendências ativas do chat", seção 4.2).
     *
     * @return Collection<int, PendingAction>
     */
    public function activeForChat(int $chatId): Collection
    {
        return PendingAction::query()
            ->where('chat_id', $chatId)
            ->where('status', PendingStatus::Pending->value)
            ->where('expires_at', '>', now())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * A pendência para quem só **olha** (✏️ corrigir e 🔎 ver todas): devolve a pendência se ela ainda
     * espera o clique e quem pede é o autor e ainda admin; senão, o {@see DecisionResult} que diz
     * por quê (`NotFound`/`Forbidden` sem revelar que ela existe, `Expired`, `AlreadyHandled`).
     * Não muda nada, a não ser encerrar como `expired` uma pendência que venceu e ainda não foi varrida.
     */
    public function openFor(string $id, int $actorTelegramId): PendingAction|DecisionResult
    {
        $pending = $this->target($id, $actorTelegramId);

        if ($pending instanceof DecisionResult) {
            return $pending;
        }

        if ($pending->status === PendingStatus::Pending && $pending->expires_at->lte(now())) {
            $this->markExpired((string) $pending->getKey());
            $pending->refresh();
        }

        return match ($pending->status) {
            PendingStatus::Pending => $pending,
            PendingStatus::Expired => DecisionResult::expired($pending),
            default => DecisionResult::alreadyHandled($pending),
        };
    }

    /** Guarda o `message_id` do preview enviado, para depois editar a mesma mensagem. */
    public function bindMessage(PendingAction $pending, int $messageId): void
    {
        $pending->update(['message_id' => $messageId]);
    }

    /**
     * Os erros e alertas de uma proposta **que ainda espera o clique**, recalculados agora. Depois de
     * confirmada não serve: o que foi gravado apareceria como duplicata de si mesmo.
     *
     * @throws InvalidProposalPayload
     */
    public function revalidate(PendingAction $pending): ValidationResult
    {
        return $this->runner->validate($pending->proposal());
    }

    /** O autor e só ele, ainda admin no `.env`. */
    private function mayDecide(PendingAction $pending, int $actorTelegramId): bool
    {
        return $pending->user->telegram_id === $actorTelegramId
            && Role::forTelegramId($actorTelegramId)?->canWrite() === true;
    }

    private function target(string $id, int $actorTelegramId): PendingAction|DecisionResult
    {
        $pending = PendingAction::query()->with('user')->find($id);

        if ($pending === null) {
            return DecisionResult::notFound();
        }

        return $this->mayDecide($pending, $actorTelegramId) ? $pending : DecisionResult::forbidden();
    }

    /**
     * Reivindica a pendência: só quem leva a linha (ainda `pending` e dentro do prazo) segue. É o
     * UPDATE condicional da seção 4.2.
     */
    private function claim(PendingAction $pending, PendingStatus $to): bool
    {
        $changes = ['status' => $to->value];

        if ($to === PendingStatus::Confirmed) {
            $changes['executed_at'] = now();
        }

        return PendingAction::query()
            ->whereKey($pending->getKey())
            ->where('status', PendingStatus::Pending->value)
            ->where('expires_at', '>', now())
            ->update($changes) === 1;
    }

    /** A reivindicação não levou nada: descobre por quê (já resolvida ou vencida). */
    private function notClaimed(PendingAction $pending): DecisionResult
    {
        $current = PendingAction::query()->find($pending->getKey());

        if ($current === null) {
            return DecisionResult::notFound();
        }

        if ($current->status === PendingStatus::Pending) {
            // Venceu e a varredura ainda não passou: encerra agora.
            $this->markExpired($current->getKey());
            $current->refresh();
        }

        return $current->status === PendingStatus::Expired
            ? DecisionResult::expired($current)
            : DecisionResult::alreadyHandled($current);
    }

    private function markExpired(string $id): void
    {
        PendingAction::query()
            ->whereKey($id)
            ->where('status', PendingStatus::Pending->value)
            ->where('expires_at', '<=', now())
            ->update(['status' => PendingStatus::Expired->value]);
    }

    /** A regra de domínio recusou: a transação já desfez tudo, e a pendência é encerrada com o motivo. */
    private function fail(PendingAction $pending, string $message): DecisionResult
    {
        PendingAction::query()
            ->whereKey($pending->getKey())
            ->where('status', PendingStatus::Pending->value)
            ->update([
                'status' => PendingStatus::Failed->value,
                'executed_at' => now(),
                'result' => json_encode(['error' => $message], JSON_THROW_ON_ERROR),
            ]);

        return DecisionResult::refused($pending->refresh(), $message);
    }

    /**
     * Para o `result` da pendência: o que foi gravado, sem repetir o antes/depois (esse está no
     * `audit_logs`).
     *
     * @param  list<MovementChange|ReceiptChange|EntityChange>  $changes
     * @return array{subject_type: string|null, ids: list<int>}
     */
    private function summary(array $changes): array
    {
        return [
            'subject_type' => $changes === [] ? null : AuditSubject::forChange($changes[0])->value,
            'ids' => array_map(fn (MovementChange|ReceiptChange|EntityChange $change): int => $change->id, $changes),
        ];
    }

    /** Se uma proposta ainda espera o clique; se não, diz por quê. */
    private function assertStillOpen(string $id): void
    {
        $pending = PendingAction::query()->find($id);

        if ($pending === null) {
            throw new ActionException(self::NOT_FOUND);
        }

        if ($pending->status === PendingStatus::Pending && $pending->expires_at->lte(now())) {
            $this->markExpired($id);
            $pending->refresh();
        }

        match ($pending->status) {
            PendingStatus::Pending => null,
            PendingStatus::Confirmed => throw new ActionException('Essa proposta já foi confirmada.'),
            PendingStatus::Cancelled => throw new ActionException('Essa proposta já foi cancelada.'),
            PendingStatus::Expired => throw new ActionException('Essa proposta expirou. Faça o pedido de novo.'),
            PendingStatus::Failed => throw new ActionException('Essa proposta foi recusada na gravação e está encerrada.'),
        };
    }

    private function newExpiry(): CarbonInterface
    {
        return now()->addMinutes((int) config('financeiro.rules.pending_ttl_minutes', 30));
    }
}
