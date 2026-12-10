<?php

namespace App\Telegram\Commands;

use SergiX44\Nutgram\Handlers\Type\Command;
use SergiX44\Nutgram\Nutgram;

/**
 * Devolve só o ID de quem pediu (from.id), nada mais. Serve para o primeiro
 * cadastro na allowlist; desligue com TELEGRAM_ENABLE_MEUID=false depois.
 *
 * É a única resposta que o bot dá a quem não está autorizado: nesse caso quem
 * responde é o middleware AllowedUsers, reaproveitando mensagem() abaixo.
 */
class MeuIdCommand extends Command
{
    protected string $command = 'meuid';

    protected ?string $description = 'Mostra o seu ID numérico do Telegram';

    public static function mensagem(int $telegramId): string
    {
        return "Seu ID no Telegram: {$telegramId}";
    }

    public function handle(Nutgram $bot): void
    {
        $bot->sendMessage(self::mensagem($bot->userId()));
    }
}
