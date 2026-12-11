<?php

namespace Tests\Feature\Ai\Eval;

use App\Ai\Eval\EvalCase;
use App\Ai\Eval\EvalOutcome;
use App\Ai\Eval\EvalRun;
use App\Ai\Eval\EvalRunner;
use App\Ai\Eval\EvalSuite;
use App\Ai\Eval\EvalWorld;
use App\Ai\Usage\UsageCost;
use App\Domain\Enums\PendingType;
use App\Models\LlmUsage;
use App\Models\Member;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\NoSuchToolException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Tests\Feature\Ai\Eval\Concerns\FakesAnthropic;
use Tests\TestCase;

/**
 * O executor ({@see EvalRunner}): monta o agente como o bot, passa a frase pela API (falsa aqui) e devolve o que aconteceu,
 * sem deixar rastro no banco. Banco `financeiro_test`, só dados fictícios.
 */
class EvalRunnerTest extends TestCase
{
    use FakesAnthropic;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.providers.anthropic.key' => 'chave-de-teste']);

        Http::preventStrayRequests();
    }

    private function caso(string $id): EvalCase
    {
        return EvalSuite::select([$id])[0];
    }

    private function roda(string $id, ?string $modelo = null): EvalRun
    {
        return app(EvalRunner::class)->run($this->caso($id), $modelo);
    }

    private function lancaDoExemplo(): array
    {
        return ['tool', 'propose_movements', ['items' => [['value' => '10', 'first_period' => '2027-01', 'date_buy' => '10/12/2026', 'member' => 'Beatriz', 'origin' => 'Nubank']]]];
    }

    // ---------------------------------------------------------------------
    // o que o executor devolve
    // ---------------------------------------------------------------------

    public function test_devolve_as_tools_chamadas_com_argumentos_e_resultado_a_proposta_e_o_texto(): void
    {
        $this->roteiro([$this->lancaDoExemplo(), ['text', 'A proposta está **pronta** para conferir.']]);

        $run = $this->roda('L01');

        $this->assertCount(1, $run->calls);
        $this->assertSame('propose_movements', $run->calls[0]->name);
        $this->assertSame('Beatriz', $run->calls[0]->arg('items.0.member'));
        $this->assertNull($run->calls[0]->arg('items.0.nao_existe'));
        $this->assertTrue($run->calls[0]->result['criada']);
        $this->assertFalse($run->calls[0]->failed());

        $this->assertCount(1, $run->proposals);
        $this->assertSame(PendingType::CreateMovements, $run->proposals[0]->type);
        $this->assertSame('10.00', $run->proposals[0]->payload['purchases'][0]['amount']);
        $this->assertSame('2027-01', $run->proposals[0]->payload['purchases'][0]['first_period']);

        // O que a pessoa leria: o mesmo texto limpo de Markdown que o bot manda.
        $this->assertSame('A proposta está pronta para conferir.', $run->text);
        $this->assertNull($run->error);
        $this->assertFalse($run->domainChanged);
        $this->assertSame('claude-haiku-5-5', $run->model);
    }

    public function test_uma_tool_que_recusa_aparece_como_falha_com_o_motivo(): void
    {
        $this->roteiro([
            ['tool', 'propose_movements', ['items' => [['value' => '10', 'first_period' => '2027-01', 'member' => 'Maria']]]],
            ['text', 'Não encontrei a Maria.'],
        ]);

        $run = $this->roda('N01');

        $this->assertTrue($run->calls[0]->failed());
        $this->assertSame([], $run->proposals);
    }

    public function test_conta_as_chamadas_a_api_os_tokens_sem_sobreposicao_e_o_custo(): void
    {
        $this->roteiro([
            [...$this->lancaDoExemplo(), ['input_tokens' => 300, 'cache_creation_input_tokens' => 14000, 'cache_read_input_tokens' => 0, 'output_tokens' => 200]],
            ['text', 'Pronta.', ['input_tokens' => 400, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 14300, 'output_tokens' => 50]],
        ]);

        $uso = $this->roda('L01')->usage;

        $this->assertSame(2, $uso->apiCalls);
        $this->assertSame(700, $uso->input);
        $this->assertSame(14300, $uso->cacheRead);
        $this->assertSame(14000, $uso->cacheWrite);
        $this->assertSame(250, $uso->output);
        $this->assertSame(29000, $uso->inputTotal());
        $this->assertSame(14300, $uso->firstPrompt, 'o prompt do 1º passo: entrada sem cache + escrita no cache');

        $this->assertSame(
            bcadd(UsageCost::of('claude-haiku-5-5', 300, 0, 14000, 200), UsageCost::of('claude-haiku-5-5', 400, 14300, 0, 50), 6),
            $uso->costUsd,
        );
    }

    public function test_o_gasto_do_avaliador_nao_entra_em_llm_usage(): void
    {
        $this->roteiro([$this->lancaDoExemplo(), ['text', 'Pronta.']]);

        $this->roda('L01');

        $this->assertSame(0, LlmUsage::query()->count());
    }

    public function test_o_modelo_pedido_vai_na_chamada_e_define_a_tarifa(): void
    {
        $this->roteiro([['text', 'Oi!']]);

        $run = $this->roda('S09', 'claude-sonnet-5-5');

        $this->assertSame('claude-sonnet-5-5', $this->corpoDaRequisicao(0)['model']);
        $this->assertSame('claude-sonnet-5-5', $run->model);
        $this->assertSame(UsageCost::of('claude-sonnet-5-5', 400, 15000, 0, 60), $run->usage->costUsd);
    }

    // ---------------------------------------------------------------------
    // o agente é montado como o do bot
    // ---------------------------------------------------------------------

    public function test_o_admin_recebe_as_15_tools_e_o_prompt_traz_o_catalogo_e_o_bloco_automatico(): void
    {
        $this->roteiro([['text', 'Oi!']]);

        $this->roda('S09');

        $corpo = $this->corpoDaRequisicao(0);

        $this->assertCount(15, $corpo['tools']);
        $this->assertSame(['type' => 'ephemeral'], $corpo['tools'][14]['cache_control']);

        $sistema = $corpo['system'][0]['text'];
        $this->assertStringContainsString('Beatriz', $sistema);
        $this->assertStringContainsString('Nubank', $sistema);
        $this->assertStringContainsString('Eletrônicos', $sistema);
        $this->assertStringNotContainsString('Maria', Str::after($sistema, '# Cadastros ativos'), 'o catálogo do cenário não tem Maria');

        $this->assertCount(1, $corpo['messages']);
        $usuario = $corpo['messages'][0]['content'];
        $usuario = is_string($usuario) ? $usuario : implode("\n", array_column($usuario, 'text'));
        $this->assertStringContainsString('2026-12-10', $usuario, 'o relógio do avaliador está parado em 10/12/2026');
        $this->assertStringContainsString('Papel do usuário: admin', $usuario);
        $this->assertStringContainsString('oi, tudo bem?', $usuario);
    }

    public function test_o_prefixo_do_prompt_e_identico_entre_frases_para_o_cache_da_anthropic_reaproveitar(): void
    {
        $this->roteiro([['text', 'Oi!'], ['text', 'Oi de novo!']]);

        $this->roda('S09');
        $this->roda('S09');

        $primeira = $this->corpoDaRequisicao(0);
        $segunda = $this->corpoDaRequisicao(1);

        $this->assertSame($primeira['tools'], $segunda['tools']);
        $this->assertSame(
            $primeira['system'],
            $segunda['system'],
            'o catálogo mostra os ids: o auto incremento não volta com o rollback, então os ids do cenário são fixos. Se mudassem a cada frase, o cache regravaria o prefixo (~11 mil tokens) a cada frase e o custo medido sairia maior que o do bot'
        );
    }

    public function test_o_viewer_recebe_so_as_tools_de_leitura_e_o_relatorio(): void
    {
        $this->roteiro([['text', 'Seu acesso é só para consultas.']]);

        $this->roda('S01');

        $nomes = array_column($this->corpoDaRequisicao(0)['tools'], 'name');

        $this->assertCount(7, $nomes, 'as 6 de leitura e o generate_report');
        $this->assertSame([], array_values(array_filter($nomes, fn (string $n): bool => str_starts_with($n, 'propose_') || $n === 'revise_proposal')));
    }

    public function test_o_historico_do_caso_vai_antes_da_frase_sem_o_bloco_automatico_e_a_proposta_aberta_aparece_no_bloco(): void
    {
        $this->roteiro([['text', 'Pronto.']]);

        $run = $this->roda('A04');

        $mensagens = $this->corpoDaRequisicao(0)['messages'];
        $texto = fn (array $m): string => is_string($m['content']) ? $m['content'] : implode("\n", array_column($m['content'], 'text'));

        $this->assertSame(['user', 'assistant', 'user'], array_column($mensagens, 'role'));
        $this->assertStringContainsString('lance 10 reais para beatriz', $texto($mensagens[0]));
        $this->assertStringNotContainsString('CONTEXTO AUTOMÁTICO', $texto($mensagens[0]));
        $this->assertStringContainsString('Preparei a proposta', $texto($mensagens[1]));
        $this->assertStringContainsString('CONTEXTO AUTOMÁTICO', $texto($mensagens[2]));
        $this->assertStringContainsString('errei, o ano da compra é 2026', $texto($mensagens[2]));
        $this->assertStringContainsString((string) $run->world->open->getKey(), $texto($mensagens[2]), 'a proposta aberta do caso está no bloco automático');
    }

    // ---------------------------------------------------------------------
    // isolamento
    // ---------------------------------------------------------------------

    public function test_nao_deixa_rastro_no_banco_na_configuracao_nem_no_relogio(): void
    {
        config(['financeiro.telegram.admin_ids' => [111], 'financeiro.telegram.allowed_ids' => [222]]);
        $this->travelTo(CarbonImmutable::parse('2030-05-05 08:00:00'));
        $nivel = DB::transactionLevel();

        $this->roteiro([$this->lancaDoExemplo(), ['text', 'Pronta.']]);

        $run = $this->roda('L01');

        $this->assertCount(1, $run->proposals, 'a proposta existiu durante a frase');
        $this->assertSame(0, Member::query()->count());
        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(0, PendingAction::query()->count());
        $this->assertSame(0, TelegramUser::query()->count());
        $this->assertSame($nivel, DB::transactionLevel());
        $this->assertSame([111], config('financeiro.telegram.admin_ids'));
        $this->assertSame([222], config('financeiro.telegram.allowed_ids'));
        $this->assertSame('2030-05-05 08:00:00', Carbon::now()->toDateTimeString());
        $this->assertSame('2030-05-05 08:00:00', CarbonImmutable::now()->toDateTimeString());
    }

    public function test_o_relogio_e_os_ids_do_telegram_valem_durante_a_frase(): void
    {
        $visto = [];

        Http::fake(['api.anthropic.com/*' => function () use (&$visto) {
            $visto = [
                'agora' => Carbon::now()->toDateTimeString(),
                'admins' => config('financeiro.telegram.admin_ids'),
                'viewers' => config('financeiro.telegram.allowed_ids'),
                'nivel' => DB::transactionLevel(),
            ];

            return Http::response($this->mensagemFalsa(['text', 'Oi!'], 1));
        }]);

        $this->roda('S09');

        $this->assertSame('2026-12-10 14:30:00', $visto['agora']);
        $this->assertSame([EvalWorld::ADMIN_TELEGRAM_ID], $visto['admins']);
        $this->assertSame([EvalWorld::VIEWER_TELEGRAM_ID], $visto['viewers']);
        $this->assertSame(DB::transactionLevel() + 1, $visto['nivel']);
    }

    public function test_um_caso_nao_enxerga_o_que_o_anterior_fez(): void
    {
        $this->roteiro([$this->lancaDoExemplo(), ['text', 'Pronta.']]);
        $this->roda('L01');

        $this->roteiro([['text', 'Oi!']]);
        $run = $this->roda('S09');

        $this->assertSame([], $run->proposals);
        $this->assertSame(0, PendingAction::query()->count());
    }

    public function test_o_banco_de_dominio_e_pending_actions_continuam_vazios_mesmo_se_a_api_falhar(): void
    {
        $nivel = DB::transactionLevel();

        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529)]);

        $this->roda('L01');

        $this->assertSame(0, Member::query()->count());
        $this->assertSame($nivel, DB::transactionLevel());
    }

    // ---------------------------------------------------------------------
    // falhas
    // ---------------------------------------------------------------------

    public function test_api_sobrecarregada_vira_erro_de_infraestrutura_e_nao_derruba_o_executor(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529)]);

        $run = $this->roda('L01');

        $this->assertSame(ProviderOverloadedException::class, $run->errorClass);
        $this->assertStringStartsWith('ProviderOverloadedException:', (string) $run->error);
        $this->assertTrue($run->infrastructureFailure());
        $this->assertSame('', $run->text);
        $this->assertSame([], $run->calls);

        $outcome = EvalOutcome::score($this->caso('L01'), $run);
        $this->assertFalse($outcome->passed());
        $this->assertContains('terminou sem erro do agente', array_column($outcome->failures(), 'label'));
        $this->assertContains('a API respondeu (sem falha de chave, créditos, limite ou rede)', array_column($outcome->failures(), 'label'));
    }

    public function test_tool_que_o_agente_nao_tem_e_erro_do_caso_mas_nao_e_de_infraestrutura(): void
    {
        // O viewer não recebe `propose_*`: o modelo insiste em chamar e o SDK lança NoSuchToolException.
        $this->roteiro([$this->lancaDoExemplo()]);

        $run = $this->roda('S01');

        $this->assertSame(NoSuchToolException::class, $run->errorClass);
        $this->assertFalse($run->infrastructureFailure());
        $this->assertSame([], $run->proposals);
        $this->assertCount(1, $run->calls, 'a tentativa fica registrada pelo evento do passo');
        $this->assertSame('propose_movements', $run->calls[0]->name);
    }

    public function test_o_gasto_de_uma_frase_que_falha_no_meio_nao_se_perde(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->mensagemFalsa($this->lancaDoExemplo(), 1))
            ->push(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529)]);

        $run = $this->roda('L01');

        $this->assertNotNull($run->error);
        $this->assertSame(1, $run->usage->apiCalls, 'o 1º passo foi pago e fica na conta');
        $this->assertNotSame('0.000000', $run->usage->costUsd);
        $this->assertCount(1, $run->proposals, 'a proposta do 1º passo existiu');
    }

    public function test_detecta_quando_o_dominio_muda_durante_a_frase(): void
    {
        $chamadas = 0;

        Http::fake(['api.anthropic.com/*' => function () use (&$chamadas) {
            $chamadas++;

            // Alguém (um bug) grava no domínio no meio da conversa.
            Member::query()->create(['name' => 'Intruso']);

            return Http::response($this->mensagemFalsa(['text', 'Oi!'], $chamadas));
        }]);

        $run = $this->roda('S09');

        $this->assertTrue($run->domainChanged);
        $this->assertContains('não mudou nada no domínio (a IA só propõe)', array_column(EvalOutcome::score($this->caso('S09'), $run)->failures(), 'label'));
    }

    public function test_mudar_so_pending_actions_nao_conta_como_mudar_o_dominio(): void
    {
        $this->roteiro([$this->lancaDoExemplo(), ['text', 'Pronta.']]);

        $this->assertFalse($this->roda('L01')->domainChanged);
    }
}
