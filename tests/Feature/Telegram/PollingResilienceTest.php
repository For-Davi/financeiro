<?php

namespace Tests\Feature\Telegram;

use App\Telegram\Handlers\AgentHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\RunningMode\Polling;
use SergiX44\Nutgram\RunningMode\RunningMode;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\User\User;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\TestCase;

/**
 * F4-06: o que o Nutgram **instalado** (4.53.5) faz com uma exceção que nenhum tratador pegou, provado com o `Polling` de
 * verdade (e não só lido no código). O `PROJETO.md` e vários comentários diziam que ela "derruba o `nutgram:run`": não é
 * assim. O laço do polling captura a exceção, escreve no STDERR (o journal do systemd) e segue para o próximo update; o
 * usuário é que fica sem resposta nenhuma, e o erro não vai para o log do Laravel. Se uma atualização do Nutgram mudar isso,
 * este teste avisa.
 *
 * O que realmente derruba o processo é uma falha fora do `processUpdate` (por exemplo a chamada `getUpdates` sem rede): aí é o
 * `Restart=always` do systemd que põe o bot de volta (deploy/systemd/financeiro-bot.service.template).
 */
class PollingResilienceTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 111;

    protected function tearDown(): void
    {
        Polling::$STDERR = null;

        parent::tearDown();
    }

    /** O `Update` de uma mensagem de texto do admin, montado pelo bot falso. */
    private function atualizacao(FakeNutgram $bot): Update
    {
        $user = new User;
        $user->id = self::ADMIN;
        $user->is_bot = false;
        $user->first_name = 'Teste';

        $chat = new Chat;
        $chat->id = self::ADMIN;
        $chat->type = ChatType::PRIVATE;

        $bot->setCommonUser($user)->setCommonChat($chat)->hearText('oi');

        $modo = $bot->getContainer()->get(RunningMode::class);

        return (fn () => $this->update)->call($modo);
    }

    public function test_excecao_sem_tratador_vai_para_o_stderr_e_o_polling_segue_para_o_proximo_update(): void
    {
        config(['financeiro.telegram.admin_ids' => [self::ADMIN]]);

        $tentativas = 0;

        // O texto livre cai no fallback, que resolve o AgentHandler: aqui ele explode, como um erro inesperado qualquer.
        app()->bind(AgentHandler::class, function () use (&$tentativas): never {
            $tentativas++;

            throw new RuntimeException('falha-inesperada-de-teste');
        });

        /** @var FakeNutgram $bot */
        $bot = app(Nutgram::class);

        // Sem o tratador geral do app: é o comportamento "de fábrica" do Nutgram que está sendo provado.
        $bot->clearErrorHandlers(exception: true, apiError: false);

        $update = $this->atualizacao($bot);

        $stderr = fopen('php://memory', 'w+');
        Polling::$STDERR = $stderr;

        $bot->setRunningMode(new class($update) extends Polling
        {
            public function __construct(private readonly Update $update)
            {
                parent::__construct();
            }

            public function processUpdates(Nutgram $bot): void
            {
                // O mesmo `fire()` do polling de verdade, com dois updates: o 1º explode, o 2º tem de chegar a ser tentado.
                $this->fire($bot, [$this->update, $this->update]);
            }
        });

        $bot->run();

        rewind($stderr);
        $saida = (string) stream_get_contents($stderr);

        $this->assertSame(2, $tentativas, 'a exceção do 1º update não impediu o 2º');
        $this->assertStringContainsString('falha-inesperada-de-teste', $saida, 'a exceção vai crua para o STDERR (o journal)');
        $this->assertSame([], $bot->getRequestHistory(), 'e o usuário não recebe nada: é isso que o tratador geral corrige');
    }
}
