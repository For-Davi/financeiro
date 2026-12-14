<?php

namespace App\Ai\Context;

use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * As propostas **deste usuário, neste chat**, escritas para o modelo, em duas listas:
 *
 *  - **as que ainda esperam clique** (status `pending` e dentro do prazo). É o que permite "é 2026" ou
 *    "muda para 12x" virar `revise_proposal` (PROJETO.md, 4.2): sem isto o agente não sabe que existe uma
 *    proposta aberta nem qual é o id;
 *  - **as encerradas há pouco**, com o desfecho (confirmada, cancelada, vencida, recusada ou desfeita). O
 *    clique acontece fora da conversa: sem isto o histórico ainda diz "não foi gravada" e o modelo oferece
 *    lançar de novo o que já está no banco (visto no teste manual de 2026-12-14). Vão **sem id**, porque não
 *    há mais o que fazer com elas. "Há pouco" é a janela da memória da conversa
 *    (`financeiro.ai.history_minutes`).
 *
 * Mostra o `payload` como JSON compacto: é exatamente o que será (ou foi) gravado, já com IDs; o catálogo
 * do prompt de sistema traduz os IDs em nomes. Propostas de outro usuário ou de outro chat nunca
 * entram (cada um só vê e corrige as suas).
 *
 * Isto vai na **mensagem**, não no prompt de sistema: muda a cada interação e quebraria o cache.
 */
final class PendingActionsContext
{
    /** Quantas propostas abertas aparecem (as mais recentes). */
    public const MAX_SHOWN = 5;

    /** Quantas propostas encerradas aparecem (as decididas por último). */
    public const MAX_CLOSED = 5;

    /** Tamanho máximo dos dados de cada proposta aberta, em caracteres; passando disso, corta e avisa. */
    public const MAX_PAYLOAD_CHARS = 1500;

    /** O mesmo para as encerradas: aqui os dados só servem para reconhecer de qual pedido se trata. */
    public const MAX_CLOSED_PAYLOAD_CHARS = 300;

    /**
     * @param  int|null  $replyToMessageId  `message_id` da mensagem do bot a que o usuário respondeu
     *                                      (*reply*): a proposta daquela mensagem tem prioridade
     */
    public function render(
        TelegramUser $user,
        int $chatId,
        CarbonImmutable $now,
        ?int $replyToMessageId = null,
    ): string {
        return implode("\n", [
            ...$this->open($user, $chatId, $now, $replyToMessageId),
            ...$this->closed($user, $chatId, $now),
        ]);
    }

    /** @return list<string> */
    private function open(TelegramUser $user, int $chatId, CarbonImmutable $now, ?int $replyToMessageId): array
    {
        $pendings = $this->ofChat($user, $chatId)
            ->where('status', PendingStatus::Pending)
            ->where('expires_at', '>', $now)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_SHOWN + 1)
            ->get();

        if ($pendings->isEmpty()) {
            return ['Propostas aguardando clique neste chat: nenhuma.'];
        }

        $lines = ['Propostas aguardando clique neste chat (a mais recente primeiro):'];

        foreach ($pendings->take(self::MAX_SHOWN) as $pending) {
            $lines[] = $this->line($pending, $now, $replyToMessageId);
            $lines[] = '  dados: '.$this->payload($pending, self::MAX_PAYLOAD_CHARS);
        }

        if ($pendings->count() > self::MAX_SHOWN) {
            $lines[] = '- (há outras propostas mais antigas, não listadas aqui)';
        }

        return $lines;
    }

    /** @return list<string> vazia quando nada foi encerrado há pouco */
    private function closed(TelegramUser $user, int $chatId, CarbonImmutable $now): array
    {
        $since = $now->subMinutes(max(1, (int) config('financeiro.ai.history_minutes')));

        // Vencida que o `pending:expire` ainda não varreu também já está encerrada.
        $recent = $this->ofChat($user, $chatId)
            ->where('updated_at', '>=', $since)
            ->where(fn (Builder $query) => $query
                ->where('status', '!=', PendingStatus::Pending)
                ->orWhere('expires_at', '<=', $now))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        if ($recent->isEmpty()) {
            return [];
        }

        // O desfazer é sempre mais novo que o alvo: se o alvo está na janela, o desfazer dele também está.
        $undone = $recent
            ->filter(fn (PendingAction $action): bool => $action->type === PendingType::Undo
                && $action->status === PendingStatus::Confirmed)
            ->map(fn (PendingAction $undo): string => (string) ($undo->payload['target'] ?? ''))
            ->all();

        $lines = ['Propostas deste chat encerradas há pouco (a decidida por último primeiro; não esperam mais clique):'];

        foreach ($recent->take(self::MAX_CLOSED) as $action) {
            $lines[] = $this->closedLine($action, $now, in_array($action->getKey(), $undone, true));

            // O payload do desfazer só aponta outra proposta pelo id: não diz nada ao modelo.
            if ($action->type !== PendingType::Undo) {
                $lines[] = '  dados: '.$this->payload($action, self::MAX_CLOSED_PAYLOAD_CHARS);
            }
        }

        if ($recent->count() > self::MAX_CLOSED) {
            $lines[] = '- (há outras encerradas antes destas, não listadas aqui)';
        }

        return $lines;
    }

    /** @return Builder<PendingAction> */
    private function ofChat(TelegramUser $user, int $chatId): Builder
    {
        return PendingAction::query()
            ->where('telegram_user_id', $user->getKey())
            ->where('chat_id', $chatId);
    }

    private function line(PendingAction $pending, CarbonImmutable $now, ?int $replyToMessageId): string
    {
        $line = sprintf(
            '- id %s: %s (%s); expira às %s',
            $pending->getKey(),
            $pending->type->label(),
            $pending->type->value,
            $pending->expires_at->setTimezone($now->getTimezone())->format('H:i'),
        );

        if ($pending->message_id !== null) {
            $line .= sprintf('; mensagem do bot nº %d', $pending->message_id);

            if ($replyToMessageId !== null && $pending->message_id === $replyToMessageId) {
                $line .= ' ← o usuário respondeu a esta mensagem: é esta a proposta que ele quer corrigir';
            }
        }

        return $line;
    }

    private function closedLine(PendingAction $action, CarbonImmutable $now, bool $undone): string
    {
        // Nas decididas, `updated_at` é a hora da decisão; na vencida ainda não varrida, vale o prazo.
        $when = $action->status === PendingStatus::Pending ? $action->expires_at : $action->updated_at;

        $outcome = match ($action->status) {
            PendingStatus::Confirmed => $undone
                ? 'foi confirmada e depois DESFEITA: o que ela gravou foi revertido'
                : 'CONFIRMADA: já está gravada',
            PendingStatus::Cancelled => 'cancelada: nada foi gravado',
            PendingStatus::Failed => 'recusada na gravação: nada foi gravado',
            PendingStatus::Expired, PendingStatus::Pending => 'venceu sem confirmação: nada foi gravado',
        };

        return sprintf(
            '- %s, às %s: %s',
            $action->type->label(),
            $when->setTimezone($now->getTimezone())->format('H:i'),
            $outcome,
        );
    }

    private function payload(PendingAction $pending, int $max): string
    {
        $json = (string) json_encode($pending->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (mb_strlen($json) <= $max) {
            return $json;
        }

        return mb_substr($json, 0, $max).' … (dados cortados: grande demais para o contexto)';
    }
}
