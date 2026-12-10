<?php

namespace App\Telegram\Commands;

use SergiX44\Nutgram\Handlers\Type\Command;
use SergiX44\Nutgram\Nutgram;

class StartCommand extends Command
{
    protected string $command = 'start';

    protected ?string $description = 'Inicia o bot';

    public function handle(Nutgram $bot): void
    {
        $bot->sendMessage('Financeiro no ar. Use /ajuda para ver o que eu faço.');
    }
}
