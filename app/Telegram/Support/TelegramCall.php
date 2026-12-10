<?php

namespace App\Telegram\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Uma chamada ao Telegram que **não pode derrubar o bot nem desfazer o que já foi decidido**.
 *
 * Usada quando a decisão já foi tomada e gravada e o que falta é só avisar o usuário (responder ao
 * clique, editar a mensagem): se o Telegram recusar (mensagem velha demais, "message is not
 * modified", limite de envios, rede), a falha vai para o log e a execução segue. No Nutgram uma
 * exceção sem tratador derruba o `nutgram:run` (tratador global = F4-06).
 *
 * O log leva só o método e a descrição do erro, que não carrega dados do usuário.
 */
final class TelegramCall
{
    private function __construct() {}

    /**
     * @param  callable(): mixed  $call
     * @return bool `true` se a chamada funcionou
     */
    public static function attempt(string $method, callable $call): bool
    {
        try {
            $call();

            return true;
        } catch (Throwable $e) {
            Log::warning('telegram.chamada_falhou', ['metodo' => $method, 'erro' => $e->getMessage()]);

            return false;
        }
    }
}
