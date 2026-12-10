<?php

/** @var Nutgram $bot */

use App\Telegram\Commands\AjudaCommand;
use App\Telegram\Commands\MeuIdCommand;
use App\Telegram\Commands\StartCommand;
use App\Telegram\Middleware\AllowedUsers;
use SergiX44\Nutgram\Nutgram;

/*
|--------------------------------------------------------------------------
| Handlers do bot (carregados pelo NutgramServiceProvider)
|--------------------------------------------------------------------------
*/

// Porteiro: roda antes de TODO handler (inclusive o fallback). Quem não está na
// allowlist não recebe resposta nenhuma. Ver App\Telegram\Middleware\AllowedUsers.
$bot->middleware(AllowedUsers::class);

$bot->registerCommand(StartCommand::class);
$bot->registerCommand(AjudaCommand::class);

// Desligue com TELEGRAM_ENABLE_MEUID=false quando todos os IDs estiverem no .env.
// Mesmo desligado aqui, o middleware também deixa de abrir a exceção para estranhos.
if (config('financeiro.telegram.enable_meuid')) {
    $bot->registerCommand(MeuIdCommand::class);
}

// Texto livre ainda não é tratado (o agente de IA chega na Fase 3). Só quem
// passou pelo porteiro chega aqui; para os demais o middleware já fez o log.
$bot->fallback(function (Nutgram $bot) {
    $bot->sendMessage('Ainda não entendo mensagens livres. Use /ajuda para ver os comandos.');
});
