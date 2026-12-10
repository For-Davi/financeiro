<?php

namespace App\Console\Commands;

use App\Domain\Services\PendingActionService;
use App\Telegram\Handlers\ExpiredPreviewCloser;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Nutgram;
use Throwable;

/**
 * Marca como `expired` as propostas que passaram do prazo (padrão 30 minutos) sem o clique em ✅/❌
 * (PROJETO.md, 4.2) e fecha no Telegram a mensagem de cada uma ("⌛ Esta proposta expirou…", sem
 * botões). Roda a cada minuto pelo agendador (`routes/console.php`).
 *
 * É só a arrumação: o prazo também é conferido na hora do clique, então uma proposta vencida nunca é
 * confirmada mesmo que este comando ainda não tenha passado. A lógica está em
 * {@see PendingActionService::expireOverdue()} (marcar) e em {@see ExpiredPreviewCloser} (editar as
 * mensagens); aqui ficam a saída e o código de retorno.
 *
 * Marcar é o trabalho principal e acontece primeiro: se editar as mensagens falhar (Telegram fora do
 * ar, token ausente), o comando avisa e **termina bem**. A saída só leva contagens, nunca dados da proposta.
 */
class ExpirePendingActions extends Command
{
    protected $signature = 'pending:expire';

    protected $description = 'Marca como expiradas as propostas que passaram do prazo sem confirmação e fecha as mensagens delas no Telegram';

    public function handle(PendingActionService $service, ExpiredPreviewCloser $closer): int
    {
        $expired = $service->expireOverdue();

        if ($expired->isEmpty()) {
            $this->components->info('Nenhuma proposta vencida.');

            return self::SUCCESS;
        }

        $this->components->info(sprintf('%d proposta(s) marcada(s) como expirada(s).', $expired->count()));

        $this->closeMessages($closer, $expired->whereNotNull('message_id'));

        return self::SUCCESS;
    }

    /** O bot só é criado se houver mensagem para editar (o comando roda todo minuto, quase sempre sem nada). */
    private function closeMessages(ExpiredPreviewCloser $closer, Collection $withMessage): void
    {
        if ($withMessage->isEmpty()) {
            return;
        }

        try {
            $result = $closer->close(app(Nutgram::class), $withMessage);
        } catch (Throwable $e) {
            report($e);
            $this->components->warn('Não consegui atualizar as mensagens no Telegram (veja o log).');

            return;
        }

        if ($result['edited'] > 0) {
            $this->components->info(sprintf('%d mensagem(ns) atualizada(s) no Telegram.', $result['edited']));
        }

        if ($result['failed'] > 0) {
            $this->components->warn(sprintf('%d mensagem(ns) não puderam ser atualizadas (veja o log).', $result['failed']));
        }
    }
}
