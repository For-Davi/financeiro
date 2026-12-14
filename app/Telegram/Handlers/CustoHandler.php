<?php

namespace App\Telegram\Handlers;

use App\Ai\Usage\UsageReport;
use App\Domain\Enums\Role;
use App\Telegram\Formatters\CostText;
use App\Telegram\Support\TelegramCall;
use SergiX44\Nutgram\Nutgram;
use Throwable;

/**
 * O comando `/custo` (PROJETO.md, F4-03): mostra o gasto com IA de hoje, do mês e dos últimos 7 dias, o que falta do teto
 * diário e quantos tokens ainda cabem. **Só lê** `llm_usage`; não chama a IA nem o Telegram além de responder.
 *
 * Só o administrador do `.env` vê: é o dinheiro de quem paga o bot, e o viewer não precisa dele. Falha do banco ou do
 * Telegram nunca sobe: o que escapasse cairia no tratador geral ({@see ExceptionHandler}, F4-06), com uma frase genérica no
 * lugar da específica daqui.
 */
final class CustoHandler
{
    public const ADMIN_ONLY = 'Só quem administra o bot vê o gasto com IA.';

    public const FAILED = 'Não consegui calcular o gasto agora. Tente de novo em instantes.';

    public function __construct(
        private readonly UsageReport $report,
        private readonly CostText $text,
    ) {}

    public function handle(Nutgram $bot): void
    {
        if (Role::forTelegramId($bot->userId())?->canWrite() !== true) {
            $this->say($bot, self::ADMIN_ONLY);

            return;
        }

        try {
            $text = $this->text->render($this->report->summary());
        } catch (Throwable $e) {
            report($e);

            $this->say($bot, self::FAILED);

            return;
        }

        $this->say($bot, $text);
    }

    private function say(Nutgram $bot, string $text): void
    {
        TelegramCall::attempt('sendMessage', fn () => $bot->sendMessage($text));
    }
}
