<?php

namespace App\Telegram\Dev;

use App\Domain\Actions\ActionException;
use App\Domain\Proposals\Proposal;
use App\Domain\Services\PendingActionService;
use App\Domain\Support\ParseException;
use App\Models\TelegramUser;
use App\Telegram\Formatters\DecisionText;
use App\Telegram\Formatters\PreviewFormatter;
use App\Telegram\Handlers\ExceptionHandler;
use App\Telegram\Handlers\PendingActionHandler;
use App\Telegram\Handlers\PreviewSender;
use App\Telegram\Support\TelegramCall;
use Closure;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use Throwable;

/**
 * Comandos de desenvolvimento (F2-08): `/lancar`, `/receber`, `/editar` e `/apagar`. Exercitam, **sem IA**,
 * o caminho inteiro de uma alteração: pedido → proposta → validação → pendência → preview com botões → ✅/❌.
 * São os mesmos serviços que o agente de IA usará na Fase 3; só a entrada muda.
 *
 * Só ficam ligados com `TELEGRAM_ENABLE_DEV_COMMANDS=true` (ver `routes/telegram.php`) e são
 * removíveis: apague esta pasta, o bloco da rota e a chave de configuração. O ✏️ não aparece nos
 * botões (`withEdit` falso), porque corrigir é por texto e quem entende texto livre é o agente.
 *
 * Nada aqui grava dinheiro: o handler só **propõe** (o `PendingActionService` valida e guarda a
 * pendência); quem grava é o clique em ✅ ({@see PendingActionHandler}).
 * Falha do Telegram ou erro inesperado nunca sobe: o que escapasse cairia no tratador geral
 * ({@see ExceptionHandler}, F4-06), com uma frase genérica.
 */
final class DevCommandHandler
{
    public const LANCAR_USAGE = "Uso: /lancar VALOR DEVEDOR ORIGEM COMPETÊNCIA [3x] [total]\n"
        ."Ex.: /lancar 10 beatriz nubank 2027-01\n"
        ."Ex.: /lancar 300 beatriz nubank 2027-01 3x total\n"
        .'Nome com espaço vai entre aspas. Sem "total", o valor é por parcela. A data da compra é hoje.';

    public const RECEBER_USAGE = "Uso: /receber VALOR DEVEDOR COMPETÊNCIA\n"
        ."Ex.: /receber 300 beatriz 2026-12\n"
        .'Nome com espaço vai entre aspas. A data do recebimento é hoje.';

    public const EDITAR_USAGE = "Uso: /editar ID [ID ...] CAMPO VALOR [CAMPO VALOR ...]\n"
        ."Ex.: /editar 12 valor 120 origem nubank\n"
        ."Ex.: /editar 12 13 14 deslocar +1\n"
        ."Ex.: /editar recebimento 7 data 2026-12-01\n"
        ."Lançamento: valor (por parcela), data, competencia, deslocar (meses), devedor, origem, categoria, descricao.\n"
        ."Recebimento: valor, data, competencia, devedor, descricao.\n"
        .'Para tirar origem, categoria ou descrição, use "-". Nome com espaço vai entre aspas. O ID (#id) aparece na tabela do /desfazer.';

    public const APAGAR_USAGE = "Uso: /apagar ID [ID ...]\n"
        ."Ex.: /apagar 12 13 14\n"
        ."Ex.: /apagar recebimento 7\n"
        .'O ID (#id) aparece na tabela do /desfazer. Sem a palavra recebimento, são lançamentos.';

    public function __construct(
        private readonly DevProposalBuilder $builder,
        private readonly DevChangeProposalBuilder $changes,
        private readonly PendingActionService $service,
        private readonly PreviewSender $sender,
        private readonly PreviewFormatter $formatter,
    ) {}

    public function lancar(Nutgram $bot, ?string $args): void
    {
        $this->run($bot, $args, self::LANCAR_USAGE, fn (array $list): Proposal => $this->builder->lancar($list));
    }

    public function receber(Nutgram $bot, ?string $args): void
    {
        $this->run($bot, $args, self::RECEBER_USAGE, fn (array $list): Proposal => $this->builder->receber($list));
    }

    public function editar(Nutgram $bot, ?string $args): void
    {
        $this->run($bot, $args, self::EDITAR_USAGE, fn (array $list): Proposal => $this->changes->editar($list));
    }

    public function apagar(Nutgram $bot, ?string $args): void
    {
        $this->run($bot, $args, self::APAGAR_USAGE, fn (array $list): Proposal => $this->changes->apagar($list));
    }

    /** @param  Closure(list<string>): Proposal  $build */
    private function run(Nutgram $bot, ?string $text, string $usage, Closure $build): void
    {
        try {
            $args = CommandArguments::split($text);

            if ($args === []) {
                $this->say($bot, $usage);

                return;
            }

            $proposal = $build($args);
            $author = $this->author($bot);
            $result = $this->service->propose($author, (int) $bot->chatId(), $proposal);

            if (! $result->accepted()) {
                TelegramCall::attempt('sendMessage', fn () => $bot->sendMessage(
                    text: $this->formatter->errors($result->validation),
                    parse_mode: ParseMode::HTML,
                ));

                return;
            }

            $this->sender->send($bot, $result->pending, $result->validation, withEdit: false);
        } catch (DevCommandException|ParseException $e) {
            $this->say($bot, $e->getMessage()."\n\n".$usage);
        } catch (ActionException $e) {
            $this->say($bot, $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            $this->say($bot, DecisionText::TRY_AGAIN);
        }
    }

    /** @throws DevCommandException */
    private function author(Nutgram $bot): TelegramUser
    {
        $user = TelegramUser::query()->where('telegram_id', $bot->userId())->first();

        return $user ?? throw new DevCommandException('Não encontrei o seu perfil. Tente de novo em instantes.');
    }

    private function say(Nutgram $bot, string $text): void
    {
        TelegramCall::attempt('sendMessage', fn () => $bot->sendMessage($text));
    }
}
