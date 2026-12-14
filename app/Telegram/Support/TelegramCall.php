<?php

namespace App\Telegram\Support;

use App\Telegram\Handlers\ExceptionHandler;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Uma chamada ao Telegram que **não pode derrubar o bot nem desfazer o que já foi decidido**.
 *
 * Usada quando a decisão já foi tomada e gravada e o que falta é só avisar o usuário (responder ao
 * clique, editar a mensagem): se o Telegram recusar (mensagem velha demais, "message is not
 * modified", limite de envios, rede), a falha vai para o log e a execução segue. Se a exceção escapasse, o resto do
 * handler não rodaria (o que ainda faltava gravar ou responder) e a pessoa só receberia a frase genérica do tratador geral
 * ({@see ExceptionHandler}, F4-06); ela não derruba o `nutgram:run` (o polling a escreve no STDERR e segue).
 *
 * O log leva só o método, a classe da exceção e a descrição do erro, que não carrega dados do usuário. 🔒 A descrição passa por
 * {@see TokenMask}: uma falha de rede traz a URL da API na mensagem, e a URL leva o token do bot.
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
            Log::warning('telegram.chamada_falhou', [
                'metodo' => $method,
                'excecao' => $e::class,
                'erro' => TokenMask::text($e->getMessage()),
            ]);

            return false;
        }
    }
}
