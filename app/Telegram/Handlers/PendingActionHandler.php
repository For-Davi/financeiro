<?php

namespace App\Telegram\Handlers;

use App\Domain\Enums\DecisionStatus;
use App\Domain\Proposals\InvalidProposalPayload;
use App\Domain\Services\DecisionResult;
use App\Domain\Services\PendingActionService;
use App\Models\PendingAction;
use App\Telegram\Formatters\DecisionText;
use App\Telegram\Formatters\PreviewDocument;
use App\Telegram\Formatters\PreviewFormatter;
use App\Telegram\Formatters\PreviewText;
use App\Telegram\Keyboards\PendingButton;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Os cliques nos botões de uma proposta (PROJETO.md, 4.2): ✅ confirmar, ❌ cancelar, ✏️ corrigir e
 * 🔎 ver todas. **Não decide nada**: pergunta ao {@see PendingActionService}, que confere autor,
 * papel, prazo e estado, e só traduz o {@see DecisionResult} em aviso (`answerCallbackQuery`) e em
 * edição da mensagem. Nenhum clique passa por IA.
 *
 * Três cuidados que valem para todos os botões:
 *
 *  - **Sempre responder ao callback**, mesmo quando a resposta é "não encontrei": sem isso o botão
 *    fica girando no celular.
 *  - **Falha do Telegram nunca desfaz nem trava nada.** Quando o clique chega aqui a decisão já foi
 *    tomada e gravada; se editar a mensagem ou responder falhar (mensagem velha demais, "message is
 *    not modified", rede), só se registra no log. No Nutgram uma exceção sem tratador derruba o
 *    `nutgram:run` (tratador global = F4-06).
 *  - **Erro inesperado** (banco fora do ar…) é reportado e o usuário recebe um aviso; a pendência
 *    continua `pending` (o serviço garante), então ele pode clicar de novo.
 *
 * A mensagem de uma proposta decidida **mantém o texto original** (a tabela que o usuário viu) e
 * ganha uma linha final; o texto e as `entities` vêm do próprio clique, porque não dá para refazer o
 * preview do banco depois de gravar (um lançamento apagado deixaria de aparecer).
 */
final class PendingActionHandler
{
    /** Quantas mensagens o 🔎 envia no máximo (o resto é só avisado, para não inundar o chat). */
    public const MAX_PAGES = 10;

    public function __construct(
        private readonly PendingActionService $service,
        private readonly PreviewFormatter $formatter,
    ) {}

    public function handle(Nutgram $bot, ?string $id, ?string $action): void
    {
        $button = PendingButton::tryFrom((string) $action);
        $actor = $bot->userId();

        if ($button === null || $actor === null || $id === null || ! Str::isUuid($id)) {
            $this->answer($bot);

            return;
        }

        try {
            match ($button) {
                PendingButton::Confirm => $this->finish($bot, $this->service->confirm($id, $actor)),
                PendingButton::Cancel => $this->finish($bot, $this->service->cancel($id, $actor)),
                PendingButton::Edit => $this->edit($bot, $this->service->openFor($id, $actor)),
                PendingButton::ViewAll => $this->viewAll($bot, $this->service->openFor($id, $actor)),
            };
        } catch (Throwable $e) {
            report($e);

            $this->answer($bot, DecisionText::TRY_AGAIN, alert: true);
        }
    }

    // ------------------------------------------------------------ ✅ ❌ (decidem)

    private function finish(Nutgram $bot, DecisionResult $result): void
    {
        $this->answer($bot, DecisionText::toast($result), DecisionText::alert($result));

        $footer = DecisionText::footer($result);

        if ($footer !== null) {
            $this->closeMessage($bot, $footer);
        } elseif ($result->status === DecisionStatus::AlreadyHandled) {
            // Botão velho (ou clique duplo): a mensagem já foi fechada; se ainda tiver botões, tira.
            $this->safely('editMessageReplyMarkup', fn () => $bot->editMessageReplyMarkup(reply_markup: InlineKeyboardMarkup::make()));
        }
    }

    /**
     * Acrescenta `$footer` ao texto da mensagem do clique, mantém as `entities` (a tabela em `<pre>`,
     * os negritos) e tira os botões. Sem o texto original (mensagem velha demais, ou que passaria do
     * limite com o rodapé), a mensagem passa a ser só o rodapé.
     */
    private function closeMessage(Nutgram $bot, string $footer): void
    {
        $message = $bot->callbackQuery()?->message;
        $original = $message?->text;

        $text = $footer;
        $entities = null;

        if (is_string($original) && $original !== '') {
            $joined = $original."\n\n".$footer;

            if (PreviewText::length($joined) <= PreviewDocument::LIMIT) {
                $text = $joined;
                $entities = $message->entities;
            }
        }

        $this->safely('editMessageText', fn () => $bot->editMessageText(
            text: $text,
            entities: $entities,
            reply_markup: InlineKeyboardMarkup::make(),
        ));
    }

    // ------------------------------------------------------------ ✏️ 🔎 (só olham)

    private function edit(Nutgram $bot, PendingAction|DecisionResult $open): void
    {
        if ($open instanceof DecisionResult) {
            $this->finish($bot, $open);

            return;
        }

        $this->answer($bot, DecisionText::EDIT_HINT);
    }

    /** Manda o preview inteiro, em mensagens que cabem no limite (as páginas de {@see PreviewDocument}). */
    private function viewAll(Nutgram $bot, PendingAction|DecisionResult $open): void
    {
        if ($open instanceof DecisionResult) {
            $this->finish($bot, $open);

            return;
        }

        try {
            $preview = $this->formatter->format($open->proposal(), $this->service->revalidate($open));
        } catch (InvalidProposalPayload $e) {
            report($e);

            $this->answer($bot, DecisionText::UNREADABLE, alert: true);

            return;
        }

        if (! $preview->truncated) {
            $this->answer($bot, 'A mensagem acima já mostra tudo.');

            return;
        }

        $this->answer($bot);

        foreach (array_slice($preview->pages, 0, self::MAX_PAGES) as $page) {
            $this->safely('sendMessage', fn () => $bot->sendMessage(text: $page, parse_mode: ParseMode::HTML));
        }

        $missing = count($preview->pages) - self::MAX_PAGES;

        if ($missing > 0) {
            $this->safely('sendMessage', fn () => $bot->sendMessage(
                text: "… e mais {$missing} ".($missing === 1 ? 'mensagem' : 'mensagens').' com o resto da lista não foram enviadas.',
            ));
        }
    }

    // -------------------------------------------------------------------- apoio

    /** Responde ao callback (para o botão parar de girar), com um aviso opcional. */
    private function answer(Nutgram $bot, ?string $text = null, bool $alert = false): void
    {
        $this->safely('answerCallbackQuery', fn () => $bot->answerCallbackQuery(text: $text, show_alert: $alert ?: null));
    }

    /**
     * Uma chamada ao Telegram que **não pode derrubar o bot**: a falha vai para o log (só o método
     * e a descrição do erro, que não carrega dados do usuário) e a execução segue.
     *
     * @param  callable(): mixed  $call
     */
    private function safely(string $method, callable $call): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            Log::warning('telegram.chamada_falhou', ['metodo' => $method, 'erro' => $e->getMessage()]);
        }
    }
}
