<?php

namespace App\Telegram\Handlers;

use App\Telegram\Support\TelegramCall;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;

/**
 * O aviso de quem passou do limite de uso (F4-06): o `RateLimit` do Nutgram o chama **uma vez por janela** (os updates
 * seguintes, dentro da mesma janela, são descartados em silêncio), então o log também sai uma vez por janela e uma enxurrada
 * não enche o disco. Só chega aqui quem já passou pelo porteiro.
 *
 * Os nomes dos parâmetros (`$bot`, `$availableIn`) são os que o `RateLimit` passa pelo nome.
 */
final class RateLimitNotice
{
    public function __invoke(Nutgram $bot, int $availableIn): void
    {
        $wait = max(1, $availableIn);

        Log::warning('telegram.limite_de_taxa', ['from_id' => $bot->userId(), 'espera_segundos' => $wait]);

        // Clique em botão: sem responder ao callback o botão fica girando.
        if ($bot->callbackQuery() !== null) {
            TelegramCall::attempt('answerCallbackQuery', fn () => $bot->answerCallbackQuery());
        }

        TelegramCall::attempt('sendMessage', fn () => $bot->sendMessage(self::text($wait)));
    }

    public static function text(int $seconds): string
    {
        return "Você está mandando mensagens rápido demais, então vou ignorar as próximas por um tempo. Tente de novo em {$seconds} s. Este aviso aparece uma vez.";
    }
}
