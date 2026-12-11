<?php

namespace App\Ai\Context;

use App\Domain\Enums\PendingStatus;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Carbon\CarbonImmutable;

/**
 * As propostas **deste usuário, neste chat, que ainda esperam clique** (status `pending` e dentro do
 * prazo), escritas para o modelo. É o que permite "é 2026" ou "muda para 12x" virar `revise_proposal`
 * (PROJETO.md, 4.2): sem isto o agente não sabe que existe uma proposta aberta nem qual é o id.
 *
 * Mostra o `payload` como JSON compacto: é exatamente o que será gravado, já com IDs; o catálogo
 * do prompt de sistema traduz os IDs em nomes. Propostas de outro usuário ou de outro chat nunca
 * entram (cada um só vê e corrige as suas).
 *
 * Isto vai na **mensagem**, não no prompt de sistema: muda a cada interação e quebraria o cache.
 */
final class PendingActionsContext
{
    /** Quantas propostas aparecem (as mais recentes). */
    public const MAX_SHOWN = 5;

    /** Tamanho máximo dos dados de cada proposta, em caracteres; passando disso, corta e avisa. */
    public const MAX_PAYLOAD_CHARS = 1500;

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
        $pendings = PendingAction::query()
            ->where('telegram_user_id', $user->getKey())
            ->where('chat_id', $chatId)
            ->where('status', PendingStatus::Pending)
            ->where('expires_at', '>', $now)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_SHOWN + 1)
            ->get();

        if ($pendings->isEmpty()) {
            return 'Propostas aguardando clique neste chat: nenhuma.';
        }

        $lines = ['Propostas aguardando clique neste chat (a mais recente primeiro):'];

        foreach ($pendings->take(self::MAX_SHOWN) as $pending) {
            $lines[] = $this->line($pending, $now, $replyToMessageId);
            $lines[] = '  dados: '.$this->payload($pending);
        }

        if ($pendings->count() > self::MAX_SHOWN) {
            $lines[] = '- (há outras propostas mais antigas, não listadas aqui)';
        }

        return implode("\n", $lines);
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

    private function payload(PendingAction $pending): string
    {
        $json = (string) json_encode($pending->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (mb_strlen($json) <= self::MAX_PAYLOAD_CHARS) {
            return $json;
        }

        return mb_substr($json, 0, self::MAX_PAYLOAD_CHARS).' … (dados cortados: grande demais para o contexto)';
    }
}
