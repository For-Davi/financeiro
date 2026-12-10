<?php
/** @var SergiX44\Nutgram\Nutgram $bot */

use SergiX44\Nutgram\Nutgram;

/*
|--------------------------------------------------------------------------
| Nutgram Handlers
|--------------------------------------------------------------------------
|
| Here is where you can register telegram handlers for Nutgram. These
| handlers are loaded by the NutgramServiceProvider. Enjoy!
|
*/

// TEMPORÁRIO (F0-07): handler só para provar que o polling funciona.
// Será substituído na F0-08, junto com o middleware AllowedUsers, que passa a
// bloquear qualquer pessoa fora da allowlist antes de chegar aqui.
$bot->onCommand('start', function (Nutgram $bot) {
    $bot->sendMessage('Financeiro no ar.');
})->description('Inicia o bot');
