<?php

namespace Tests\Feature\Telegram;

use App\Models\AuditLog;
use App\Models\LlmUsage;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use App\Telegram\Handlers\CustoHandler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Feature\Telegram\Concerns\InspectsTelegramCalls;
use Tests\TestCase;

/**
 * F4-03: o comando `/custo` de ponta a ponta, com o bot falso do Nutgram e o banco `financeiro_test`. Nada sai para o
 * Telegram nem para a Anthropic; só IDs e valores fictícios. "Agora" = 11/12/2026 14:30.
 */
class CustoCommandTest extends TestCase
{
    use InspectsTelegramCalls;
    use RefreshDatabase;

    private const ADMIN = 111;

    private const VIEWER = 222;

    private const ESTRANHO = 333;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 14:30:00', config('app.timezone')));

        config([
            'financeiro.telegram.admin_ids' => [self::ADMIN],
            'financeiro.telegram.allowed_ids' => [self::VIEWER],
            'financeiro.telegram.enable_dev_commands' => false,
            'financeiro.ai.daily_budget_usd' => '1.00',
            'financeiro.ai.model' => 'claude-haiku-5-5',
        ]);

        // A IA nunca pode ser chamada por um comando fixo.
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

    private function resposta(FakeNutgram $bot): string
    {
        return $this->dadosDe($bot, 'sendMessage')['text'];
    }

    private function gastar(string $custo, string $quando = '2026-12-11 09:00:00'): LlmUsage
    {
        return LlmUsage::factory()->create([
            'telegram_user_id' => TelegramUser::factory()->create(['name' => 'Ana'])->id,
            'created_at' => $quando,
            'cost_usd' => $custo,
            'input_tokens' => 1_000,
            'cache_read_tokens' => 10_000,
            'cache_write_tokens' => 0,
            'output_tokens' => 100,
        ]);
    }

    // ---------------------------------------------------------------------
    // quem pode
    // ---------------------------------------------------------------------

    public function test_o_administrador_recebe_o_custo_de_hoje_com_o_gasto_e_o_que_falta(): void
    {
        $this->gastar('0.005000');

        $bot = $this->digitar('/custo');

        $this->assertSame(['sendMessage'], $this->metodos($bot));
        $texto = $this->resposta($bot);
        $this->assertStringContainsString('💰 Custo da IA · 11/12/2026 14:30', $texto);
        $this->assertStringContainsString('Gasto: US$ 0,0050 de US$ 1,00 (0,5%)', $texto);
        $this->assertStringContainsString('Falta: US$ 0,9950 · o dia vira em 9h 30min', $texto);
        $this->assertStringContainsString('Chamadas à API: 1 (a última às 09:00)', $texto);
        $this->assertStringContainsString('AINDA CABE HOJE', $texto);
        $this->assertStringContainsString('MÊS · dezembro de 2026', $texto);
        $this->assertStringContainsString('ÚLTIMOS 7 DIAS', $texto);
    }

    public function test_viewer_e_recusado_e_nao_ve_nenhum_valor(): void
    {
        $this->gastar('0.005000');

        $bot = $this->digitar('/custo', self::VIEWER);

        $this->assertSame(['sendMessage'], $this->metodos($bot));
        $this->assertSame(CustoHandler::ADMIN_ONLY, $this->resposta($bot));
        $this->assertStringNotContainsString('US$', $this->resposta($bot));
    }

    public function test_estranho_continua_sem_resposta_nenhuma(): void
    {
        $this->gastar('0.005000');
        $bot = $this->bot();
        Log::spy();

        $this->digitar('/custo', self::ESTRANHO, $bot);

        $this->assertSame([], $this->metodos($bot));
    }

    // ---------------------------------------------------------------------
    // o que o comando faz (e não faz)
    // ---------------------------------------------------------------------

    public function test_com_o_teto_estourado_o_custo_continua_respondendo_e_diz_quando_a_ia_volta(): void
    {
        $this->gastar('1.000000');

        $texto = $this->resposta($this->digitar('/custo'));

        $this->assertStringContainsString('⛔ Teto atingido: a IA só volta à meia-noite (em 9h 30min)', $texto);
        $this->assertStringNotContainsString('AINDA CABE HOJE', $texto);
    }

    public function test_sem_uso_nenhum_responde_com_zeros_e_nao_quebra(): void
    {
        $texto = $this->resposta($this->digitar('/custo'));

        $this->assertStringContainsString('Gasto: US$ 0,0000 de US$ 1,00 (0,0%)', $texto);
        $this->assertStringContainsString('Nenhuma chamada à API hoje.', $texto);
        $this->assertStringContainsString('Nenhuma chamada à API neste mês.', $texto);
        $this->assertStringContainsString('sem uso', $texto);
    }

    public function test_so_le_nao_chama_a_ia_nao_grava_uso_nem_proposta_nem_auditoria(): void
    {
        $this->gastar('0.005000');
        $usos = LlmUsage::query()->count();

        $this->digitar('/custo');
        $this->digitar('/custo');

        $this->assertSame($usos, LlmUsage::query()->count());
        $this->assertSame(0, PendingAction::query()->count());
        $this->assertSame(0, AuditLog::query()->count());
        Http::assertNothingSent();
    }

    public function test_o_ajuda_lista_o_custo(): void
    {
        $texto = $this->resposta($this->digitar('/ajuda'));

        $this->assertStringContainsString('/custo - mostra o gasto com IA de hoje e do mês (só quem administra)', $texto);
    }

    public function test_o_custo_funciona_com_os_comandos_de_desenvolvimento_desligados_e_ligados(): void
    {
        foreach ([false, true] as $ligado) {
            config(['financeiro.telegram.enable_dev_commands' => $ligado]);

            $this->assertStringContainsString('Custo da IA', $this->resposta($this->digitar('/custo')), 'dev='.var_export($ligado, true));
        }
    }

    // ---------------------------------------------------------------------
    // robustez
    // ---------------------------------------------------------------------

    public function test_falha_ao_calcular_e_reportada_e_o_usuario_recebe_um_aviso_sem_derrubar_o_bot(): void
    {
        Exceptions::fake();

        // Só a consulta por dia do /custo falha (o porteiro e o resto seguem).
        DB::listen(function ($consulta): void {
            if (str_contains($consulta->sql, 'DATE(created_at)')) {
                throw new RuntimeException('banco fora do ar');
            }
        });

        $bot = $this->digitar('/custo');

        $this->assertSame(CustoHandler::FAILED, $this->resposta($bot));
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'banco fora do ar');
    }

    public function test_telegram_recusando_o_envio_vai_para_o_log_e_nao_derruba_o_bot(): void
    {
        $this->gastar('0.005000');
        // O bot tem de existir antes do spy: o pacote do Nutgram pede o logger ao `Log` ao montar o bot.
        $bot = $this->bot();
        Log::spy();
        $bot->willReceive(['error_code' => 400, 'description' => 'Bad Request: chat not found'], ok: false);

        $this->digitar('/custo', bot: $bot);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.chamada_falhou'
                && $contexto['metodo'] === 'sendMessage');
    }
}
