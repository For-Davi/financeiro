<?php

namespace Tests\Feature\Telegram;

use App\Telegram\Handlers\AgentHandler;
use App\Telegram\Handlers\ExceptionHandler;
use App\Telegram\Handlers\PendingActionHandler;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\RunningMode\RunningMode;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Feature\Telegram\Concerns\InspectsTelegramCalls;
use Tests\TestCase;
use Throwable;

/**
 * F4-06: o tratador geral de exceções (`ExceptionHandler`), de ponta a ponta com o bot falso do Nutgram. O erro inesperado
 * é provocado fazendo o handler de verdade explodir ao ser resolvido; nada sai para o Telegram nem para a internet, e só há
 * IDs fictícios. O que o Nutgram faz SEM tratador está provado em `PollingResilienceTest`.
 */
class ExceptionHandlerTest extends TestCase
{
    use InspectsTelegramCalls;
    use RefreshDatabase;

    private const ADMIN = 111;

    private const VIEWER = 222;

    private const ESTRANHO = 333;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'financeiro.telegram.admin_ids' => [self::ADMIN],
            'financeiro.telegram.allowed_ids' => [self::VIEWER],
            'financeiro.telegram.enable_dev_commands' => false,
            // O limite de uso tem testes próprios: aqui só atrapalharia.
            'financeiro.telegram.rate_limit.messages' => 0,
            'financeiro.telegram.rate_limit.buttons' => 0,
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

    private function clicar(string $dados, int $usuario = self::ADMIN, ?FakeNutgram $bot = null): FakeNutgram
    {
        return $this->conversar($bot ?? $this->bot(), $usuario)->hearCallbackQueryData($dados)->reply();
    }

    /** O handler do texto livre passa a explodir assim que o bot o resolve: um erro inesperado qualquer. */
    private function quebrarOAgente(Throwable $erro): void
    {
        app()->bind(AgentHandler::class, function () use ($erro): never {
            throw $erro;
        });
    }

    /** @return list<string> */
    private function textosEnviados(FakeNutgram $bot): array
    {
        return array_values(array_map(
            fn (array $chamada): string => (string) $chamada[1]['text'],
            array_filter($this->chamadas($bot), fn (array $chamada): bool => $chamada[0] === 'sendMessage'),
        ));
    }

    /** O código de 6 caracteres que a frase traz. */
    private function codigoDe(string $frase): string
    {
        $this->assertSame(1, preg_match('/código ([0-9A-F]{6})\.$/', $frase, $achou), "a frase não traz o código: {$frase}");

        return $achou[1];
    }

    // ---------------------------------------------------------------------

    public function test_erro_inesperado_vira_uma_frase_com_codigo_e_o_mesmo_codigo_vai_para_o_log(): void
    {
        $this->quebrarOAgente(new RuntimeException('falha-inesperada-de-teste'));

        // O bot tem de existir antes do spy: o pacote do Nutgram pede o logger ao `Log` ao montar o bot.
        $bot = $this->bot();
        Log::spy();

        $this->digitar('texto-confidencial-123', bot: $bot);

        $textos = $this->textosEnviados($bot);

        $this->assertCount(1, $textos);
        // Mensagem comum: só a frase. Responder a um callback que não existe seria uma chamada errada ao Telegram.
        $this->assertSame(['sendMessage'], $this->metodos($bot));
        $this->assertStringStartsWith('Tive um problema para atender esse pedido. Tente de novo em instantes; se continuar, avise quem administra o bot e informe o código ', $textos[0]);

        $codigo = $this->codigoDe($textos[0]);
        $this->assertSame(ExceptionHandler::text($codigo), $textos[0]);

        Log::shouldHaveReceived('error')->once()->withArgs(function (string $mensagem, array $contexto) use ($codigo): bool {
            $semAExcecao = $contexto;
            unset($semAExcecao['exception']);

            return $mensagem === 'telegram.excecao'
                && $contexto['codigo'] === $codigo
                && $contexto['from_id'] === self::ADMIN
                && $contexto['exception'] instanceof RuntimeException
                && $contexto['exception']->getMessage() === 'falha-inesperada-de-teste'
                // O log leva ids e a exceção, nunca o que a pessoa escreveu.
                && ! str_contains((string) json_encode($semAExcecao), 'texto-confidencial-123');
        });
    }

    public function test_o_log_traz_o_id_do_update_para_achar_a_mensagem_no_journal(): void
    {
        $this->quebrarOAgente(new RuntimeException('falha'));

        $bot = $this->bot();
        Log::spy();

        $this->conversar($bot, self::ADMIN)->hearText('oi');

        // O bot falso não numera o update; o número vem de quem o recebe do Telegram. Aqui ele é posto à mão no update guardado.
        $modo = $bot->getContainer()->get(RunningMode::class);
        (new ReflectionProperty($modo, 'update'))->getValue($modo)->update_id = 987654;

        $bot->reply();

        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.excecao'
            && $contexto['update_id'] === 987654);
    }

    public function test_excecao_com_o_token_do_bot_na_mensagem_vai_para_o_log_sem_o_token(): void
    {
        // Falha de rede do cliente HTTP: a mensagem traz a URL da API, e a URL leva o token do bot (fictício aqui).
        $token = '123456789:AAFakeTokenParaTesteNaoEhReal_0123456789';
        $url = 'https://api.telegram.org/bot'.$token.'/sendMessage';

        $this->quebrarOAgente(new ConnectException('cURL error 6: Could not resolve host: api.telegram.org for '.$url, new Request('POST', $url)));

        $bot = $this->bot();
        Log::spy();

        $this->digitar('oi', bot: $bot);

        $textos = $this->textosEnviados($bot);

        $this->assertCount(1, $textos);
        $codigo = $this->codigoDe($textos[0]);
        $this->assertStringNotContainsString('AAFakeToken', $textos[0]);

        Log::shouldHaveReceived('error')->withArgs(function (string $mensagem, array $contexto) use ($codigo, $token): bool {
            $tudo = (string) json_encode($contexto);

            return $mensagem === 'telegram.excecao'
                && $contexto['codigo'] === $codigo
                && $contexto['from_id'] === self::ADMIN
                // Sem a exceção em si (o formatador escreveria a mensagem como está): a classe e a mensagem mascarada.
                && ! array_key_exists('exception', $contexto)
                && str_starts_with($contexto['excecoes'][0], ConnectException::class.': cURL error 6')
                && str_contains($contexto['excecoes'][0], 'https://api.telegram.org/bot<token-oculto>/sendMessage')
                && ! str_contains($tudo, 'AAFakeToken')
                && ! str_contains($tudo, $token);
        })->once();
    }

    public function test_cada_erro_tem_o_seu_codigo(): void
    {
        $this->quebrarOAgente(new RuntimeException('falha'));

        $bot = $this->bot();

        $primeiro = $this->codigoDe($this->textosEnviados($this->digitar('a', bot: $bot))[0]);
        $segundo = $this->codigoDe($this->textosEnviados($this->digitar('b', bot: $bot))[0]);

        $this->assertNotSame($primeiro, $segundo);
    }

    public function test_erro_do_proprio_telegram_tambem_e_pego_pelo_tratador_geral(): void
    {
        // Exceção do Telegram sem handler de API casa por outro caminho no Nutgram (pela mensagem, não pela classe).
        $this->quebrarOAgente(new TelegramException('Bad Request: algo do telegram'));

        $bot = $this->digitar('oi');

        $textos = $this->textosEnviados($bot);

        $this->assertCount(1, $textos);
        $this->codigoDe($textos[0]);
    }

    public function test_o_bot_segue_atendendo_depois_do_erro(): void
    {
        $this->quebrarOAgente(new RuntimeException('falha'));

        $bot = $this->bot();

        $this->digitar('oi', bot: $bot);
        $depois = $this->digitar('/ajuda', bot: $bot);

        $this->assertStringStartsWith('Comandos disponíveis', $this->textosEnviados($depois)[0]);
    }

    public function test_quem_so_le_tambem_recebe_o_aviso(): void
    {
        $this->quebrarOAgente(new RuntimeException('falha'));

        $textos = $this->textosEnviados($this->digitar('oi', self::VIEWER));

        $this->assertCount(1, $textos);
        $this->codigoDe($textos[0]);
    }

    public function test_estranho_continua_em_silencio_mesmo_quando_o_erro_vem_do_proprio_porteiro(): void
    {
        $bot = $this->bot();

        // O log de "acesso negado" quebra: a exceção sobe do porteiro, antes de qualquer handler, e quem escreveu é um estranho.
        $log = Log::partialMock();
        $log->shouldReceive('warning')->andThrow(new RuntimeException('log quebrado'));
        $log->shouldReceive('error')->once()->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.excecao'
            && $contexto['exception']->getMessage() === 'log quebrado'
            && $contexto['from_id'] === self::ESTRANHO);

        $this->digitar('oi', self::ESTRANHO, $bot);

        // Responder revelaria que o bot existe.
        $this->assertSame([], $this->chamadas($bot));
    }

    public function test_em_grupo_nao_responde_nem_para_quem_esta_na_lista(): void
    {
        $bot = $this->bot();

        // Quem está na lista escreve num GRUPO: o porteiro nega (e o log de negação quebra). Só chat privado recebe a frase.
        $log = Log::partialMock();
        $log->shouldReceive('warning')->andThrow(new RuntimeException('log quebrado'));
        $log->shouldReceive('error')->once()->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.excecao'
            && $contexto['from_id'] === self::ADMIN);

        $grupo = new Chat;
        $grupo->id = -1001234567890;
        $grupo->type = ChatType::GROUP;

        $user = new User;
        $user->id = self::ADMIN;
        $user->is_bot = false;
        $user->first_name = 'Teste';

        $bot->setCommonUser($user)->setCommonChat($grupo)->hearText('oi')->reply();

        $this->assertSame([], $this->chamadas($bot));
    }

    public function test_clique_que_estoura_responde_ao_callback_e_manda_a_frase_como_mensagem_nova(): void
    {
        app()->bind(PendingActionHandler::class, function (): never {
            throw new RuntimeException('falha-no-clique');
        });

        $bot = $this->clicar('a:'.Str::uuid().':ok');

        // O botão para de girar (callback respondido) e a frase chega como mensagem, que não some como um aviso rápido.
        $this->assertSame(['answerCallbackQuery', 'sendMessage'], $this->metodos($bot));
        $this->codigoDe($this->textosEnviados($bot)[0]);
    }

    public function test_telegram_recusando_o_aviso_vai_para_o_log_e_nao_derruba_o_bot(): void
    {
        $this->quebrarOAgente(new RuntimeException('falha'));

        $bot = $this->bot();
        Log::spy();
        $bot->willReceive(['error_code' => 400, 'description' => 'Bad Request: chat not found'], ok: false);

        $this->digitar('oi', bot: $bot);

        // Os dois registros: o erro de verdade e a falha em avisar sobre ele.
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $mensagem): bool => $mensagem === 'telegram.excecao');
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.chamada_falhou'
            && $contexto['metodo'] === 'sendMessage');
    }

    public function test_telegram_recusando_a_resposta_ao_clique_nao_impede_a_frase(): void
    {
        app()->bind(PendingActionHandler::class, function (): never {
            throw new RuntimeException('falha-no-clique');
        });

        $bot = $this->bot();
        Log::spy();
        // A 1ª chamada ao Telegram é a resposta ao callback: o Telegram a recusa (clique velho demais). A frase tem de sair assim mesmo.
        $bot->willReceive(['error_code' => 400, 'description' => 'Bad Request: query is too old'], ok: false);

        $this->clicar('a:'.Str::uuid().':ok', bot: $bot);

        $this->assertSame(['answerCallbackQuery', 'sendMessage'], $this->metodos($bot));
        $this->codigoDe($this->textosEnviados($bot)[0]);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.chamada_falhou'
            && $contexto['metodo'] === 'answerCallbackQuery');
        // Um só erro registrado: o do clique. A falha em avisar sobre ele não vira outro erro.
        Log::shouldHaveReceived('error')->once();
    }
}
