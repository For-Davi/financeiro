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
            '/desfazer - desfaz a última ação confirmada',
        ];

        if (config('financeiro.telegram.enable_meuid')) {
            $linhas[] = '/meuid - mostra o seu ID numérico do Telegram';
        }

        if (config('financeiro.telegram.enable_dev_commands')) {
            $linhas[] = '/lancar - (teste) propõe um lançamento. Ex.: /lancar 10 beatriz nubank 2027-01';
            $linhas[] = '/receber - (teste) propõe um recebimento. Ex.: /receber 300 beatriz 2026-12';
            $linhas[] = '/editar - (teste) propõe alterar lançamentos ou recebimentos pelo ID. Ex.: /editar 12 valor 120';
            $linhas[] = '/apagar - (teste) propõe apagar lançamentos ou recebimentos pelo ID. Ex.: /apagar 12 13';
        }

        $linhas[] = '';
        $linhas[] = 'Lançamentos e consultas por conversa ainda estão em desenvolvimento.';

        $bot->sendMessage(implode("\n", $linhas));
    }
}
