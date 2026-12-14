<?php

namespace App\Telegram\Middleware;

use App\Telegram\Handlers\ExceptionHandler;
use App\Telegram\Handlers\RateLimitNotice;
use SergiX44\Nutgram\Middleware\RateLimit;
use SergiX44\Nutgram\Nutgram;

/**
 * Limite de uso por pessoa (F4-06), em cima do `RateLimit` do Nutgram: **mensagens** (texto e comandos) e **cliques nos
 * botões** têm limites separados, porque uma pessoa confirma várias propostas em seguida mas não escreve 30 mensagens por
 * minuto. Janela fixa por pessoa e chat; passou do limite, o update é descartado e a pessoa recebe **um** aviso por janela
 * ({@see RateLimitNotice}).
 *
 * **Por que um middleware global registrado depois do porteiro, e não o `$bot->throttle()` do Nutgram:** o `throttle()` global
 * é aplicado por último e por isso roda **antes** de todos os middlewares, inclusive do porteiro: um estranho gastaria cache
 * e receberia o aviso de "muitas mensagens", o que revela que o bot existe. Os middlewares globais rodam na ordem em que são
 * registrados (`routes/telegram.php`), então este, registrado depois do `AllowedUsers`, só vê quem já foi aceito.
 *
 * O contador mora no cache do Laravel (`database`). Se o cache estiver fora do ar a exceção sobe e o
 * {@see ExceptionHandler} responde: o bot sem banco também não atenderia a mensagem.
 */
final class UserRateLimit
{
    private readonly ?RateLimit $messages;

    private readonly ?RateLimit $buttons;

    /**
     * @param  int  $messages  máximo de mensagens (texto e comandos) por janela; 0 não limita
     * @param  int  $buttons  máximo de cliques nos botões por janela; 0 não limita
     * @param  int  $seconds  tamanho da janela
     */
    public function __construct(int $messages, int $buttons, int $seconds)
    {
        $notice = new RateLimitNotice;

        $this->messages = $messages > 0 ? new RateLimit($messages, $seconds, 'mensagens', $notice) : null;
        $this->buttons = $buttons > 0 ? new RateLimit($buttons, $seconds, 'botoes', $notice) : null;
    }

    public static function fromConfig(): self
    {
        return new self(
            (int) config('financeiro.telegram.rate_limit.messages'),
            (int) config('financeiro.telegram.rate_limit.buttons'),
            (int) config('financeiro.telegram.rate_limit.seconds'),
        );
    }

    public function __invoke(Nutgram $bot, callable $next): void
    {
        $limit = $bot->callbackQuery() !== null ? $this->buttons : $this->messages;

        if ($limit === null) {
            $next($bot);

            return;
        }

        $limit($bot, $next);
    }
}
