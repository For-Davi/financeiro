<?php

namespace App\Telegram\Handlers;

use App\Domain\Services\PendingActionService;
use App\Domain\Services\ValidationResult;
use App\Models\PendingAction;
use App\Telegram\Formatters\Preview;
use App\Telegram\Formatters\PreviewFormatter;
use App\Telegram\Keyboards\PendingKeyboard;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

/**
 * Manda ao chat da pendência o preview da proposta com os botões (✅ ❌ e, se pedido, ✏️ 🔎) e
 * guarda o `message_id` da mensagem enviada, para o {@see PendingActionHandler} e o `pending:expire`
 * poderem editá-la depois (PROJETO.md, 4.2).
 *
 * É o ponto único de envio: os comandos de desenvolvimento (F2-08) e o agente de IA (F3-06) só
 * chamam {@see self::send()}; o texto vem do PHP, a partir da proposta, nunca do modelo (4.1, item 7).
 *
 * Se o Telegram recusar o envio, a exceção sobe para quem chamou (ele sabe o que fazer: avisar o
 * usuário, tentar de novo…); a pendência continua gravada e vence sozinha pelo prazo.
 */
final class PreviewSender
{
    public function __construct(
        private readonly PreviewFormatter $formatter,
        private readonly PendingActionService $service,
    ) {}

    /**
     * @param  ValidationResult  $validation  os alertas (e erros) de agora; vêm de `ProposalResult::$validation`
     *                                        ou de `PendingActionService::revalidate()`
     * @param  bool  $withEdit  mostra o ✏️ (só quando há agente para entender a correção)
     */
    public function send(Nutgram $bot, PendingAction $pending, ValidationResult $validation, bool $withEdit = false): Preview
    {
        $preview = $this->formatter->format($pending->proposal(), $validation);

        $sent = $bot->sendMessage(
            text: $preview->text,
            chat_id: $pending->chat_id,
            parse_mode: ParseMode::HTML,
            reply_markup: PendingKeyboard::make($pending, $preview, $withEdit),
        );

        if ($sent instanceof Message) {
            $this->service->bindMessage($pending, $sent->message_id);
        }

        return $preview;
    }

    /**
     * Refaz o preview **na mesma mensagem** (`editMessageText`) de uma proposta que o agente corrigiu
     * (`revise_proposal`): o usuário vê a tabela nova no lugar da velha, com os mesmos botões. Exige que a
     * pendência já tenha `message_id`.
     *
     * "Message is not modified" (a correção deixou o preview idêntico) não é falha: o Telegram só recusa
     * repetir o texto, e a mensagem já está certa. Qualquer outra recusa sobe para quem chamou, que decide
     * (o agente manda uma mensagem nova).
     *
     * @param  bool  $withEdit  mostra o ✏️, como em {@see self::send()}
     */
    public function edit(Nutgram $bot, PendingAction $pending, ValidationResult $validation, bool $withEdit = false): Preview
    {
        $preview = $this->formatter->format($pending->proposal(), $validation);

        try {
            $bot->editMessageText(
                text: $preview->text,
                chat_id: $pending->chat_id,
                message_id: $pending->message_id,
                parse_mode: ParseMode::HTML,
                reply_markup: PendingKeyboard::make($pending, $preview, $withEdit),
            );
        } catch (TelegramException $e) {
            if (! str_contains($e->getMessage(), 'message is not modified')) {
                throw $e;
            }
        }

        return $preview;
    }
}
