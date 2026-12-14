<?php

namespace App\Telegram\Support;

use Throwable;

/**
 * Tira o **token do bot** do que vai para o log (F4-06).
 *
 * O token está na URL de toda chamada à API do Telegram (`https://api.telegram.org/bot<token>/sendMessage`), e uma falha de rede
 * do cliente HTTP (DNS, conexão recusada, tempo esgotado) costuma trazer essa URL **inteira na mensagem da exceção**. Quem tem o
 * token controla o bot; os logs (`storage/logs`, o journal do systemd) não são lugar para ele.
 *
 * O padrão é o do próprio token (`<id numérico>:<segredo>`), então vale para a URL, para o token solto e para qualquer exceção,
 * venha ela de onde vier.
 */
final class TokenMask
{
    public const REPLACEMENT = '<token-oculto>';

    /** O token do Telegram tem 8 a 10 dígitos, dois-pontos e 35 caracteres de `[A-Za-z0-9_-]`; os mínimos abaixo são folgados. */
    private const PATTERN = '/\d{5,}:[A-Za-z0-9_-]{20,}/';

    private function __construct() {}

    /** O texto com todo token trocado por {@see self::REPLACEMENT}. */
    public static function text(string $text): string
    {
        return preg_replace(self::PATTERN, self::REPLACEMENT, $text) ?? '<mensagem oculta>';
    }

    /** Se a exceção, ou uma das que a causaram, traz um token na mensagem. Na dúvida (erro do `preg_match`), diz que sim. */
    public static function leaks(Throwable $e): bool
    {
        for ($each = $e; $each !== null; $each = $each->getPrevious()) {
            if (preg_match(self::PATTERN, $each->getMessage()) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * O que acrescentar ao contexto do log para registrar a exceção.
     *
     * Exceção limpa vai inteira (`exception`, com a pilha). Exceção com token na mensagem **não vai**: o formatador do log
     * escreveria a mensagem como está. No lugar entram a classe e a mensagem mascarada de cada exceção da cadeia e o ponto
     * onde ela nasceu, o que ainda diz o que aconteceu e onde, só sem a pilha.
     *
     * @return array<string, mixed>
     */
    public static function exceptionContext(Throwable $e): array
    {
        if (! self::leaks($e)) {
            return ['exception' => $e];
        }

        $chain = [];

        for ($each = $e; $each !== null; $each = $each->getPrevious()) {
            $chain[] = $each::class.': '.self::text($each->getMessage());
        }

        return ['excecoes' => $chain, 'local' => $e->getFile().':'.$e->getLine()];
    }
}
