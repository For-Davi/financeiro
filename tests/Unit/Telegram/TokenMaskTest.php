<?php

namespace Tests\Unit\Telegram;

use App\Telegram\Support\TokenMask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * F4-06: o token do bot não pode ir para o log. Puro: sem banco nem aplicação. O token abaixo é **fictício** (tem só o formato:
 * id numérico, dois-pontos e o segredo).
 */
class TokenMaskTest extends TestCase
{
    private const TOKEN = '123456789:AAFakeTokenParaTesteNaoEhReal_0123456789';

    private const SEGREDO = 'AAFakeTokenParaTesteNaoEhReal_0123456789';

    private function url(): string
    {
        return 'https://api.telegram.org/bot'.self::TOKEN.'/sendMessage';
    }

    public function test_troca_o_token_dentro_da_url_da_api(): void
    {
        $texto = 'cURL error 6: Could not resolve host: api.telegram.org for '.$this->url();

        $this->assertSame(
            'cURL error 6: Could not resolve host: api.telegram.org for https://api.telegram.org/bot<token-oculto>/sendMessage',
            TokenMask::text($texto),
        );
    }

    public function test_troca_o_token_solto_e_todas_as_ocorrencias(): void
    {
        $saida = TokenMask::text('a '.self::TOKEN.' b '.self::TOKEN.' c 987654321:ZZFakeOutroTokenParaTeste_9876543210');

        $this->assertSame(3, substr_count($saida, TokenMask::REPLACEMENT));
        $this->assertStringNotContainsString(self::SEGREDO, $saida);
        $this->assertStringNotContainsString('ZZFakeOutroToken', $saida);
        $this->assertSame('a <token-oculto> b <token-oculto> c <token-oculto>', $saida);
    }

    /** @return array<string, array{0: string}> */
    public static function textosQueNaoSaoToken(): array
    {
        return [
            'descrição do Telegram' => ['Bad Request: query is too old and response timeout expired or query ID is invalid'],
            'bot bloqueado' => ['Forbidden: bot was blocked by the user'],
            'erro de conexão sem URL' => ['cURL error 7: Failed to connect to api.telegram.org port 443 after 3 ms'],
            'hora' => ['venceu às 12:30:45 de ontem'],
            'dados de botão' => ['a:550e8400-e29b-41d4-a716-446655440000:ok'],
            'id com 4 dígitos' => ['1234:ABCDEFGHIJKLMNOPQRSTUVWXYZ'],
            'segredo com 19 caracteres' => ['12345:ABCDEFGHIJKLMNOPQRS'],
            'sem dois-pontos' => ['123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'],
            'vazio' => [''],
        ];
    }

    #[DataProvider('textosQueNaoSaoToken')]
    public function test_nao_mexe_no_que_nao_e_token(string $texto): void
    {
        $this->assertSame($texto, TokenMask::text($texto));
    }

    public function test_o_formato_minimo_do_padrao_e_5_digitos_e_20_caracteres(): void
    {
        $this->assertSame('<token-oculto>', TokenMask::text('12345:'.str_repeat('A', 20)));
        $this->assertSame('<token-oculto>', TokenMask::text('12345:'.str_repeat('-_', 10)), 'o segredo aceita - e _');
    }

    public function test_texto_que_nao_e_utf8_nao_quebra(): void
    {
        $this->assertSame("\xff\xfe falha", TokenMask::text("\xff\xfe falha"));
        $this->assertSame("\xff <token-oculto> \xfe", TokenMask::text("\xff ".self::TOKEN." \xfe"));
    }

    public function test_excecao_limpa_nao_vaza(): void
    {
        $e = new RuntimeException('Bad Request: algo comum');

        $this->assertFalse(TokenMask::leaks($e));
    }

    public function test_token_na_mensagem_da_excecao_ou_de_qualquer_causa_conta_como_vazamento(): void
    {
        $this->assertTrue(TokenMask::leaks(new RuntimeException('falha em '.$this->url())), 'na própria exceção');
        $this->assertTrue(TokenMask::leaks(new RuntimeException('falha', 0, new RuntimeException('rede: '.$this->url()))), 'na causa');
        $this->assertTrue(
            TokenMask::leaks(new RuntimeException('a', 0, new RuntimeException('b', 0, new RuntimeException('c '.self::TOKEN)))),
            'na causa da causa',
        );
    }

    public function test_excecao_limpa_vai_inteira_para_o_log(): void
    {
        $e = new RuntimeException('Bad Request: algo comum');

        $this->assertSame(['exception' => $e], TokenMask::exceptionContext($e));
    }

    public function test_excecao_com_token_vai_mascarada_e_sem_a_pilha(): void
    {
        $linha = __LINE__ + 1;
        $e = new RuntimeException('cURL error 28 para '.$this->url());

        $contexto = TokenMask::exceptionContext($e);

        $this->assertSame(['excecoes', 'local'], array_keys($contexto), 'a exceção em si (e a pilha) não vai');
        $this->assertSame(['RuntimeException: cURL error 28 para https://api.telegram.org/bot<token-oculto>/sendMessage'], $contexto['excecoes']);
        // Sem a pilha, o arquivo e a linha onde a exceção nasceu são o que ainda diz onde procurar.
        $this->assertSame(__FILE__.':'.$linha, $contexto['local']);
        $this->assertStringNotContainsString(self::SEGREDO, (string) json_encode($contexto));
    }

    public function test_a_cadeia_toda_entra_mascarada_na_ordem(): void
    {
        $e = new RuntimeException('não consegui enviar', 0, new RuntimeException('rede fora do ar: '.$this->url()));

        $contexto = TokenMask::exceptionContext($e);

        $this->assertSame([
            'RuntimeException: não consegui enviar',
            'RuntimeException: rede fora do ar: https://api.telegram.org/bot<token-oculto>/sendMessage',
        ], $contexto['excecoes']);
        $this->assertStringNotContainsString(self::SEGREDO, (string) json_encode($contexto));
    }
}
