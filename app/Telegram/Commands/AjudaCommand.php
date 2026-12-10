<?php

namespace App\Telegram\Commands;

use SergiX44\Nutgram\Handlers\Type\Command;
use SergiX44\Nutgram\Nutgram;

class AjudaCommand extends Command
{
    protected string $command = 'ajuda';

    protected ?string $description = 'Mostra os comandos disponíveis';

    public function handle(Nutgram $bot): void
    {
        $linhas = [
            'Comandos disponíveis:',
            '/start - inicia o bot',
            '/ajuda - mostra esta mensagem',
        ];

        if (config('financeiro.telegram.enable_meuid')) {
            $linhas[] = '/meuid - mostra o seu ID numérico do Telegram';
        }

        $linhas[] = '';
        $linhas[] = 'Lançamentos e consultas por conversa ainda estão em desenvolvimento.';

        $bot->sendMessage(implode("\n", $linhas));
    }
}
