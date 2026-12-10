<?php

namespace App\Telegram\Commands;

use App\Telegram\Handlers\DesfazerHandler;
use SergiX44\Nutgram\Handlers\Type\Command;
use SergiX44\Nutgram\Nutgram;

/**
 * `/desfazer`: propõe desfazer a última ação confirmada (F2-09). A lógica está no
 * {@see DesfazerHandler}; o comando só o chama.
 */
class DesfazerCommand extends Command
{
    protected string $command = 'desfazer';

    protected ?string $description = 'Desfaz a última ação confirmada';

    public function handle(Nutgram $bot): void
    {
        app(DesfazerHandler::class)->handle($bot);
    }
}
