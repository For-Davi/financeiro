<?php

namespace App\Telegram\Handlers;

use App\Domain\Enums\Role;
use App\Telegram\Support\TelegramCall;
use App\Telegram\Support\TokenMask;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use Throwable;

/**
 * Tratador geral de exceções do bot (F4-06): pega o que nenhum handler tratou.
 *
 * **O que ele resolve.** Sem tratador, o `Polling` do Nutgram (4.53.5) captura a exceção, escreve a pilha crua no STDERR
 * (o journal do systemd) e segue para o próximo update: o bot **não cai**, mas quem escreveu fica **sem resposta nenhuma** e o
 * erro nunca chega ao log do Laravel (provado em `PollingResilienceTest`). Aqui o erro vai para o log estruturado e a pessoa
 * recebe uma frase com um **código curto** que o administrador procura no log (`telegram.excecao`).
 *
 * **Quem recebe a frase:** só quem passou pelo porteiro, em chat privado. Se a exceção veio do próprio porteiro, ou de um
 * estranho, o silêncio vale também aqui (responder revelaria que o bot existe). **O log não leva o texto da mensagem**, só o
 * código, os ids do update e da pessoa e a exceção. 🔒 Se a mensagem da exceção traz o token do bot (falha de rede: a URL da
 * API leva o token), ela entra mascarada e sem a pilha ({@see TokenMask::exceptionContext()}).
 *
 * **Nunca lança:** o aviso passa por {@see TelegramCall::attempt()} (o Telegram pode estar justamente fora do ar). Uma exceção
 * que escapasse daqui voltaria ao laço do polling, que a escreve no STDERR e segue.
 */
final class ExceptionHandler
{
    /** O `%s` é o código do erro. */
    private const MESSAGE = 'Tive um problema para atender esse pedido. Tente de novo em instantes; se continuar, avise quem administra o bot e informe o código %s.';

    public function __invoke(Nutgram $bot, Throwable $e): void
    {
        $code = strtoupper(bin2hex(random_bytes(3)));

        Log::error('telegram.excecao', [
            'codigo' => $code,
            // `??` em vez de updateId(): em propriedade tipada não inicializada (bot falso) o acesso direto lança Error.
            'update_id' => $bot->update()?->update_id ?? null,
            'from_id' => $bot->userId(),
            // A exceção inteira, com a pilha; se a mensagem dela traz o token do bot (falha de rede), a versão mascarada.
            ...TokenMask::exceptionContext($e),
        ]);

        if (! $this->mayReply($bot)) {
            return;
        }

        // O clique que estourou fica girando até alguém responder ao callback: responde, e a frase vai como mensagem nova.
        if ($bot->callbackQuery() !== null) {
            TelegramCall::attempt('answerCallbackQuery', fn () => $bot->answerCallbackQuery());
        }

        TelegramCall::attempt('sendMessage', fn () => $bot->sendMessage(self::text($code)));
    }

    /** A frase que a pessoa lê, com o código do erro. */
    public static function text(string $code): string
    {
        return sprintf(self::MESSAGE, $code);
    }

    private function mayReply(Nutgram $bot): bool
    {
        return $bot->chat()?->type === ChatType::PRIVATE
            && Role::forTelegramId($bot->userId()) !== null;
    }
}
