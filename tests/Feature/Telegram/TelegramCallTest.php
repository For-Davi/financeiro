<?php

namespace Tests\Feature\Telegram;

use App\Telegram\Support\TelegramCall;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use Tests\TestCase;

/**
 * `TelegramCall::attempt()` (F2-07, F4-06): a chamada ao Telegram que não pode derrubar nada. Aqui, o que ela escreve no log
 * quando falha, em especial que **o token do bot nunca vai junto**. O token abaixo é fictício (só tem o formato).
 */
class TelegramCallTest extends TestCase
{
    private const TOKEN = '123456789:AAFakeTokenParaTesteNaoEhReal_0123456789';

    private function urlComToken(): string
    {
        return 'https://api.telegram.org/bot'.self::TOKEN.'/sendMessage';
    }

    public function test_chamada_que_funciona_devolve_true_e_nao_registra_nada(): void
    {
        Log::spy();

        $this->assertTrue(TelegramCall::attempt('sendMessage', fn () => 'ok'));

        Log::shouldNotHaveReceived('warning');
    }

    public function test_chamada_recusada_devolve_false_e_registra_metodo_classe_e_descricao(): void
    {
        Log::spy();

        $resultado = TelegramCall::attempt('answerCallbackQuery', function (): never {
            throw new TelegramException('Bad Request: query is too old');
        });

        $this->assertFalse($resultado);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.chamada_falhou'
            && $contexto === [
                'metodo' => 'answerCallbackQuery',
                'excecao' => TelegramException::class,
                'erro' => 'Bad Request: query is too old',
            ])->once();
    }

    public function test_erro_de_rede_com_a_url_da_api_nao_leva_o_token_ao_log(): void
    {
        Log::spy();

        $resultado = TelegramCall::attempt('sendMessage', function (): never {
            throw new ConnectException(
                'cURL error 6: Could not resolve host: api.telegram.org (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for '.$this->urlComToken(),
                new Request('POST', $this->urlComToken()),
            );
        });

        $this->assertFalse($resultado, 'a falha não sobe');
        Log::shouldHaveReceived('warning')->withArgs(function (string $mensagem, array $contexto): bool {
            $tudo = (string) json_encode($contexto);

            return $mensagem === 'telegram.chamada_falhou'
                && $contexto['metodo'] === 'sendMessage'
                && $contexto['excecao'] === ConnectException::class
                // O que ajuda a achar o problema fica; o token não.
                && str_contains($contexto['erro'], 'Could not resolve host: api.telegram.org')
                && str_contains($contexto['erro'], 'https://api.telegram.org/bot<token-oculto>/sendMessage')
                && ! str_contains($tudo, self::TOKEN)
                && ! str_contains($tudo, 'AAFakeToken');
        })->once();
    }

    public function test_qualquer_excecao_com_o_token_na_mensagem_e_mascarada(): void
    {
        Log::spy();

        TelegramCall::attempt('editMessageText', function (): never {
            throw new RuntimeException('falha em '.$this->urlComToken());
        });

        Log::shouldHaveReceived('warning')->withArgs(fn (string $mensagem, array $contexto): bool => $contexto['erro'] === 'falha em https://api.telegram.org/bot<token-oculto>/sendMessage'
            && $contexto['excecao'] === RuntimeException::class)->once();
    }
}
