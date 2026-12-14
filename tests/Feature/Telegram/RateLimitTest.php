<?php

namespace Tests\Feature\Telegram;

use App\Telegram\Handlers\ExceptionHandler;
use App\Telegram\Handlers\RateLimitNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\SimpleCache\CacheInterface;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Feature\Telegram\Concerns\InspectsTelegramCalls;
use Tests\TestCase;

/**
 * F4-06: o limite de uso por pessoa (`UserRateLimit`, em cima do `RateLimit` do Nutgram), de ponta a ponta com o bot falso.
 * Usa `/ajuda` como mensagem barata (não chama a IA). Limites do teste: 3 mensagens e 2 cliques por janela de 60 s.
 */
class RateLimitTest extends TestCase
{
    use InspectsTelegramCalls;
    use RefreshDatabase;

    private const ADMIN = 111;

    private const VIEWER = 222;

    private const ESTRANHO = 333;

    private const AJUDA = 'Comandos disponíveis';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'financeiro.telegram.admin_ids' => [self::ADMIN],
            'financeiro.telegram.allowed_ids' => [self::VIEWER],
            'financeiro.telegram.enable_dev_commands' => false,
            'financeiro.telegram.rate_limit.messages' => 3,
            'financeiro.telegram.rate_limit.buttons' => 2,
            'financeiro.telegram.rate_limit.seconds' => 60,
        ]);

        Http::preventStrayRequests();
    }

    private function conversar(FakeNutgram $bot, int $usuario): FakeNutgram
    {
        $user = new User;
        $user->id = $usuario;
        $user->is_bot = false;
        $user->first_name = 'Teste';

        $chat = new Chat;
        $chat->id = $usuario;
        $chat->type = ChatType::PRIVATE;

        return $bot->setCommonUser($user)->setCommonChat($chat);
    }

    private function digitar(string $texto, int $usuario = self::ADMIN, ?FakeNutgram $bot = null): FakeNutgram
    {
        return $this->conversar($bot ?? $this->bot(), $usuario)->hearText($texto)->reply();
    }

    private function clicar(int $usuario = self::ADMIN, ?FakeNutgram $bot = null): FakeNutgram
    {
        // Uma proposta que não existe: o handler do botão responde ao callback e nada mais acontece.
        return $this->conversar($bot ?? $this->bot(), $usuario)->hearCallbackQueryData('a:'.Str::uuid().':ok')->reply();
    }

    /** @return list<string> */
    private function textosEnviados(FakeNutgram $bot): array
    {
        return array_values(array_map(
            fn (array $chamada): string => (string) $chamada[1]['text'],
            array_filter($this->chamadas($bot), fn (array $chamada): bool => $chamada[0] === 'sendMessage'),
        ));
    }

    private function foiAtendido(FakeNutgram $bot): bool
    {
        $textos = $this->textosEnviados($bot);

        return $textos !== [] && str_starts_with($textos[0], self::AJUDA);
    }

    private function recebeuOAviso(FakeNutgram $bot): bool
    {
        $textos = $this->textosEnviados($bot);

        return $textos !== [] && str_starts_with($textos[0], 'Você está mandando mensagens rápido demais');
    }

    // ---------------------------------------------------------------------

    public function test_ate_o_limite_atende_a_seguinte_recebe_um_aviso_e_as_demais_sao_descartadas_em_silencio(): void
    {
        $bot = $this->bot();
        Log::spy();

        foreach ([1, 2, 3] as $n) {
            $this->assertTrue($this->foiAtendido($this->digitar('/ajuda', bot: $bot)), "a mensagem {$n} está dentro do limite");
        }

        $quarta = $this->digitar('/ajuda', bot: $bot);

        $this->assertTrue($this->recebeuOAviso($quarta));
        // Mensagem comum: só o aviso. Responder a um callback que não existe seria uma chamada errada ao Telegram.
        $this->assertSame(['sendMessage'], $this->metodos($quarta));
        $this->assertSame(1, preg_match('/em (\d+) s\. Este aviso aparece uma vez\.$/', $this->textosEnviados($quarta)[0], $espera));
        // A janela é a da configuração (60 s), contada desde a 1ª mensagem: a espera é o que sobra dela (folga de 10 s para a lentidão do teste).
        $this->assertGreaterThanOrEqual(50, (int) $espera[1]);
        $this->assertLessThanOrEqual(60, (int) $espera[1]);

        // O aviso é um só por janela: as próximas são ignoradas sem uma palavra.
        $this->assertSame([], $this->chamadas($this->digitar('/ajuda', bot: $bot)));
        $this->assertSame([], $this->chamadas($this->digitar('oi', bot: $bot)));

        // E o log também sai uma vez só (uma enxurrada não pode encher o disco).
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.limite_de_taxa'
            && $contexto['from_id'] === self::ADMIN
            && $contexto['espera_segundos'] >= 1);
    }

    public function test_o_aviso_tem_o_texto_combinado(): void
    {
        $this->assertSame(
            'Você está mandando mensagens rápido demais, então vou ignorar as próximas por um tempo. Tente de novo em 42 s. Este aviso aparece uma vez.',
            RateLimitNotice::text(42),
        );
    }

    public function test_o_aviso_nunca_promete_espera_de_zero_segundos(): void
    {
        $bot = $this->bot();
        Log::spy();
        $this->conversar($bot, self::ADMIN)->hearText('oi');

        // O Nutgram pode calcular 0 s de espera quando a janela está acabando: a frase diz "1 s", nunca "0 s".
        (new RateLimitNotice)($bot, 0);

        $this->assertSame([RateLimitNotice::text(1)], $this->textosEnviados($bot));
        // E o log diz o mesmo que a pessoa leu.
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.limite_de_taxa'
            && $contexto['espera_segundos'] === 1);
    }

    public function test_telegram_recusando_o_aviso_vai_para_o_log_e_nao_vira_erro(): void
    {
        $bot = $this->bot();
        Log::spy();

        foreach (range(1, 3) as $ignorado) {
            $this->digitar('/ajuda', bot: $bot);
        }

        // A próxima chamada ao Telegram é a do aviso da 4ª mensagem: o Telegram a recusa.
        $bot->willReceive(['error_code' => 400, 'description' => 'Bad Request: chat not found'], ok: false);

        $quarta = $this->digitar('/ajuda', bot: $bot);

        $this->assertSame(['sendMessage'], $this->metodos($quarta));
        // `withArgs` antes de `once`: a contagem vale só para as chamadas que casam (o aviso do limite também é um `warning`).
        Log::shouldHaveReceived('warning')->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.chamada_falhou'
            && $contexto['metodo'] === 'sendMessage')->once();
        // Não chegou ao tratador geral: não conseguir avisar do limite não é um erro do bot.
        Log::shouldNotHaveReceived('error');
    }

    public function test_telegram_recusando_a_resposta_ao_clique_nao_impede_o_aviso(): void
    {
        $bot = $this->bot();
        Log::spy();

        foreach ([1, 2] as $ignorado) {
            $this->clicar(bot: $bot);
        }

        // O 3º clique estoura o limite e o aviso começa respondendo ao callback: o Telegram o recusa (clique velho demais).
        $bot->willReceive(['error_code' => 400, 'description' => 'Bad Request: query is too old'], ok: false);

        $terceiro = $this->clicar(bot: $bot);

        $this->assertSame(['answerCallbackQuery', 'sendMessage'], $this->metodos($terceiro));
        $this->assertTrue($this->recebeuOAviso($terceiro), 'o aviso sai como mensagem mesmo com o callback recusado');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.chamada_falhou'
            && $contexto['metodo'] === 'answerCallbackQuery')->once();
        Log::shouldNotHaveReceived('error');
    }

    public function test_passada_a_janela_a_pessoa_volta_a_ser_atendida_e_o_aviso_rearma(): void
    {
        $bot = $this->bot();

        foreach (range(1, 3) as $ignorado) {
            $this->digitar('/ajuda', bot: $bot);
        }

        $this->assertTrue($this->recebeuOAviso($this->digitar('/ajuda', bot: $bot)));

        $this->travel(61)->seconds();

        $this->assertTrue($this->foiAtendido($this->digitar('/ajuda', bot: $bot)), 'a janela acabou');

        // Esgota de novo: o aviso volta a sair (não ficou "já avisei" de uma janela para a outra).
        $this->digitar('/ajuda', bot: $bot);
        $this->digitar('/ajuda', bot: $bot);

        $this->assertTrue($this->recebeuOAviso($this->digitar('/ajuda', bot: $bot)));
    }

    public function test_mensagens_e_cliques_nos_botoes_tem_limites_separados(): void
    {
        $bot = $this->bot();

        foreach (range(1, 3) as $ignorado) {
            $this->digitar('/ajuda', bot: $bot);
        }

        $this->assertTrue($this->recebeuOAviso($this->digitar('/ajuda', bot: $bot)), 'as mensagens acabaram');

        // Os cliques têm a sua conta: os dois primeiros passam e só o terceiro estoura (limite de 2).
        foreach ([1, 2] as $n) {
            $clique = $this->clicar(bot: $bot);

            $this->assertSame(['answerCallbackQuery'], $this->metodos($clique), "o clique {$n} chega ao handler do botão");
        }

        $terceiro = $this->clicar(bot: $bot);

        // O botão para de girar (callback respondido) e o aviso vem como mensagem.
        $this->assertSame(['answerCallbackQuery', 'sendMessage'], $this->metodos($terceiro));
        $this->assertTrue($this->recebeuOAviso($terceiro));

        // E o inverso: gastar os cliques não tira nada de quem ainda tem mensagens (outra pessoa, para não depender da janela).
        $this->assertTrue($this->foiAtendido($this->digitar('/ajuda', self::VIEWER, $bot)));
    }

    public function test_o_limite_e_de_cada_pessoa(): void
    {
        $bot = $this->bot();

        foreach (range(1, 4) as $ignorado) {
            $this->digitar('/ajuda', bot: $bot);
        }

        $this->assertSame([], $this->chamadas($this->digitar('/ajuda', bot: $bot)), 'o admin está no limite');
        $this->assertTrue($this->foiAtendido($this->digitar('/ajuda', self::VIEWER, $bot)), 'quem só lê tem a conta dele');
    }

    public function test_estranho_nao_gasta_cache_nem_recebe_aviso_porque_o_porteiro_roda_antes(): void
    {
        $bot = $this->bot();

        foreach (range(1, 8) as $ignorado) {
            $this->assertSame([], $this->chamadas($this->digitar('/ajuda', self::ESTRANHO, $bot)), 'silêncio total, mesmo passando do limite');
        }

        // Nem um contador nem um aviso foi criado para ele: o limitador nunca o viu.
        $this->assertFalse(Cache::has('RATE_LIMITER:mensagens:'.self::ESTRANHO.'.'.self::ESTRANHO));
        $this->assertFalse(Cache::has('RATE_LIMITER:mensagens:'.self::ESTRANHO.'.'.self::ESTRANHO.':warning'));
    }

    public function test_zero_desliga_o_limite(): void
    {
        config(['financeiro.telegram.rate_limit.messages' => 0, 'financeiro.telegram.rate_limit.buttons' => 0]);

        $bot = $this->bot();

        foreach (range(1, 15) as $n) {
            $this->assertTrue($this->foiAtendido($this->digitar('/ajuda', bot: $bot)), "mensagem {$n}");
        }

        foreach (range(1, 5) as $ignorado) {
            $this->assertSame(['answerCallbackQuery'], $this->metodos($this->clicar(bot: $bot)));
        }
    }

    public function test_a_janela_e_o_limite_vem_da_configuracao(): void
    {
        config(['financeiro.telegram.rate_limit.messages' => 1, 'financeiro.telegram.rate_limit.seconds' => 10]);

        $bot = $this->bot();

        $this->assertTrue($this->foiAtendido($this->digitar('/ajuda', bot: $bot)));

        $segunda = $this->digitar('/ajuda', bot: $bot);

        $this->assertTrue($this->recebeuOAviso($segunda), 'o limite era 1');

        // Com a janela de 60 s o tempo de espera seria ~60: aqui é de 10 s.
        $this->assertSame(1, preg_match('/em (\d+) s\./', $this->textosEnviados($segunda)[0], $espera));
        $this->assertGreaterThanOrEqual(5, (int) $espera[1]);
        $this->assertLessThanOrEqual(10, (int) $espera[1]);
    }

    public function test_a_janela_dos_cliques_tambem_vem_da_configuracao(): void
    {
        config(['financeiro.telegram.rate_limit.buttons' => 1, 'financeiro.telegram.rate_limit.seconds' => 10]);

        $bot = $this->bot();

        $this->assertSame(['answerCallbackQuery'], $this->metodos($this->clicar(bot: $bot)));

        $segundo = $this->clicar(bot: $bot);

        $this->assertTrue($this->recebeuOAviso($segundo), 'o limite dos cliques era 1');

        // Com a janela de 60 s o tempo de espera seria ~60: aqui é de 10 s.
        $this->assertSame(1, preg_match('/em (\d+) s\./', $this->textosEnviados($segundo)[0], $espera));
        $this->assertGreaterThanOrEqual(5, (int) $espera[1]);
        $this->assertLessThanOrEqual(10, (int) $espera[1]);
    }

    public function test_cache_fora_do_ar_cai_no_tratador_geral_e_o_bot_segue(): void
    {
        $bot = $this->bot();
        Log::spy();

        // O contador do limite mora no cache: sem ele a conta não fecha, e o erro tem de aparecer como qualquer outro.
        // O Nutgram tem contêiner próprio e guarda o cache recebido ao ser criado: é nele que se troca.
        $bot->getContainer()->set(CacheInterface::class, new class implements CacheInterface
        {
            public function get(string $key, mixed $default = null): mixed
            {
                throw new \RuntimeException('cache fora do ar');
            }

            public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool
            {
                throw new \RuntimeException('cache fora do ar');
            }

            public function delete(string $key): bool
            {
                throw new \RuntimeException('cache fora do ar');
            }

            public function clear(): bool
            {
                throw new \RuntimeException('cache fora do ar');
            }

            public function getMultiple(iterable $keys, mixed $default = null): iterable
            {
                throw new \RuntimeException('cache fora do ar');
            }

            public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool
            {
                throw new \RuntimeException('cache fora do ar');
            }

            public function deleteMultiple(iterable $keys): bool
            {
                throw new \RuntimeException('cache fora do ar');
            }

            public function has(string $key): bool
            {
                throw new \RuntimeException('cache fora do ar');
            }
        });

        $resposta = $this->digitar('/ajuda', bot: $bot);

        $textos = $this->textosEnviados($resposta);

        $this->assertCount(1, $textos);
        $this->assertSame(1, preg_match('/código ([0-9A-F]{6})\.$/', $textos[0], $achou), 'respondeu: '.mb_substr($textos[0], 0, 120));
        $this->assertSame(ExceptionHandler::text($achou[1]), $textos[0]);

        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.excecao'
            && $contexto['exception']->getMessage() === 'cache fora do ar');
    }
}
