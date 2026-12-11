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
            '/custo - mostra o gasto com IA de hoje e do mês (só quem administra)',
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
        $linhas[] = 'Escreva do jeito que falaria. Por exemplo: "quanto a Beatriz deve?" ou "lance 150 para a Beatriz no Nubank em 3x".';
        $linhas[] = 'Toda alteração vem em uma tabela para você conferir; só vale depois de tocar em ✅ Confirmar.';

        $bot->sendMessage(implode("\n", $linhas));
    }
}
