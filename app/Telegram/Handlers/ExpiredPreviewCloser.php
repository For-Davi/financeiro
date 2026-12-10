<?php

namespace App\Telegram\Handlers;

use App\Domain\Services\PendingActionService;
use App\Models\PendingAction;
use App\Telegram\Formatters\DecisionText;
use App\Telegram\Support\TelegramCall;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Fecha no Telegram a mensagem de uma proposta que **venceu sem clique** (PROJETO.md, 4.2): troca o
 * preview por "⌛ Esta proposta expirou…" e tira os botões, para ninguém clicar num botão morto.
 * Quem chama é o `pending:expire`, com as pendências que {@see PendingActionService::expireOverdue()}
 * acabou de marcar como `expired`.
 *
 * A mensagem inteira é **substituída** (no clique, ao contrário, o texto original fica e ganha um
 * rodapé): uma proposta que expirou nunca foi gravada, então a tabela não é registro de nada, e fora
 * de um clique não há o texto original para reaproveitar.
 *
 * Só mexe em pendência que tem `message_id` (a que chegou a ser enviada). Falha do Telegram em uma
 * mensagem (velha demais, já apagada, limite de envios, rede) é registrada no log e não impede as
 * demais: o usuário que clicar depois recebe o aviso de proposta expirada de qualquer jeito.
 */
final class ExpiredPreviewCloser
{
    /**
     * @param  iterable<PendingAction>  $expired
     * @return array{edited: int, failed: int}
     */
    public function close(Nutgram $bot, iterable $expired): array
    {
        $edited = 0;
        $failed = 0;

        foreach ($expired as $pending) {
            if ($pending->message_id === null) {
                continue;
            }

            $worked = TelegramCall::attempt('editMessageText', fn () => $bot->editMessageText(
                text: DecisionText::EXPIRED,
                chat_id: $pending->chat_id,
                message_id: $pending->message_id,
                reply_markup: InlineKeyboardMarkup::make(),
            ));

            $worked ? $edited++ : $failed++;
        }

        return ['edited' => $edited, 'failed' => $failed];
    }
}
