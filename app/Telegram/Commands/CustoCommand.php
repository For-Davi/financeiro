<?php

namespace App\Telegram\Commands;

use App\Telegram\Handlers\CustoHandler;
use SergiX44\Nutgram\Handlers\Type\Command;
use SergiX44\Nutgram\Nutgram;

/**
 * `/custo`: o gasto com IA de hoje e do mês, o que falta do teto e os tokens que ainda cabem (F4-03). A lógica está no
 * {@see CustoHandler}; o comando só o chama.
 */
class CustoCommand extends Command
{
    protected string $command = 'custo';

    protected ?string $description = 'Mostra o gasto com IA de hoje e do mês';

    public function handle(Nutgram $bot): void
    {
        app(CustoHandler::class)->handle($bot);
    }
}
