<?php

namespace Tests\Feature\Ai;

use App\Ai\Usage\DailyBudget;
use App\Ai\Usage\UsageReport;
use App\Ai\Usage\UsageSummary;
use App\Ai\Usage\UsageTotals;
use App\Models\LlmUsage;
use App\Models\TelegramUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * F4-03: os números do `/custo` ({@see UsageReport}), com `llm_usage` montado à mão para cada conta ter resposta conhecida.
 * Banco `financeiro_test`, só dados fictícios. "Agora" = 11/12/2026 14:30, no fuso do app.
 *
 * O cenário (custo em US$; "ana" e "beto" são quem pediu):
 *
 *   30/11 23:59:59  0,500  ana   fora do mês e dos 7 dias
 *   01/12 00:00:00  0,001  ana   1º segundo do mês
 *   04/12 10:00:00  0,020  beto  no mês, fora dos 7 dias
 *   05/12 08:00:00  0,010  ana   dia mais antigo dos 7 dias
 *   05/12 20:00:00  0,003  beto
 *   10/12 23:59:59  0,004  ana   ontem, último segundo
 *   11/12 00:00:00  0,001  ana   hoje, 1º segundo (1.000 entrada, 10.000 lidos do cache, 200 saída)
 *   11/12 13:45:00  0,002  beto  hoje, modelo sem tarifa (500 entrada, 12.000 gravados no cache, 100 saída)
 */
class UsageReportTest extends TestCase
{
    use RefreshDatabase;

    private TelegramUser $ana;

    private TelegramUser $beto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 14:30:00', config('app.timezone')));

        config([
            'financeiro.ai.daily_budget_usd' => '1.00',
            'financeiro.ai.model' => 'claude-haiku-5-5',
        ]);

        $this->ana = TelegramUser::factory()->create(['name' => 'Ana']);
        $this->beto = TelegramUser::factory()->create(['name' => 'Beto']);
    }

    /** @param array<string, mixed> $extra */
    private function uso(string $quando, string $custo, TelegramUser $quem, array $extra = []): LlmUsage
    {
        return LlmUsage::factory()->create(array_merge([
            'telegram_user_id' => $quem->id,
            'created_at' => $quando,
            'cost_usd' => $custo,
            'input_tokens' => 1_000,
            'cache_read_tokens' => 0,
            'cache_write_tokens' => 0,
            'output_tokens' => 100,
        ], $extra));
    }

    private function cenario(): void
    {
        $this->uso('2026-11-30 23:59:59', '0.500000', $this->ana);
        $this->uso('2026-12-01 00:00:00', '0.001000', $this->ana);
        $this->uso('2026-12-04 10:00:00', '0.020000', $this->beto);
        $this->uso('2026-12-05 08:00:00', '0.010000', $this->ana);
        $this->uso('2026-12-05 20:00:00', '0.003000', $this->beto);
        $this->uso('2026-12-10 23:59:59', '0.004000', $this->ana);
        $this->uso('2026-12-11 00:00:00', '0.001000', $this->ana, ['input_tokens' => 1_000, 'cache_read_tokens' => 10_000, 'output_tokens' => 200]);
        $this->uso('2026-12-11 13:45:00', '0.002000', $this->beto, ['model' => 'modelo-sem-tarifa', 'input_tokens' => 500, 'cache_write_tokens' => 12_000, 'output_tokens' => 100]);
    }

    private function resumo(): UsageSummary
    {
        return app(UsageReport::class)->summary();
    }

    // ---------------------------------------------------------------------
    // hoje, mês e 7 dias
    // ---------------------------------------------------------------------

    public function test_hoje_soma_so_do_primeiro_segundo_do_dia_em_diante(): void
    {
        $this->cenario();

        $hoje = $this->resumo()->today;

        $this->assertSame(2, $hoje->calls);
        $this->assertSame('0.003000', $hoje->costUsd);
        $this->assertSame(1_500, $hoje->inputTokens);
        $this->assertSame(10_000, $hoje->cacheReadTokens);
        $this->assertSame(12_000, $hoje->cacheWriteTokens);
        $this->assertSame(300, $hoje->outputTokens);
        $this->assertSame('13:45', $hoje->lastAt?->format('H:i'));
    }

    public function test_o_mes_vai_do_primeiro_segundo_do_dia_1_e_deixa_o_mes_anterior_de_fora(): void
    {
        $this->cenario();

        $mes = $this->resumo()->month;

        $this->assertSame(7, $mes->calls);
        $this->assertSame('0.041000', $mes->costUsd);
    }

    public function test_os_ultimos_7_dias_contam_hoje_e_os_6_anteriores(): void
    {
        $this->cenario();

        $semana = $this->resumo()->last7Days;

        // 05/12 (2 chamadas), 10/12 (1) e 11/12 (2); o 04/12 já fica de fora.
        $this->assertSame(5, $semana->calls);
        $this->assertSame('0.020000', $semana->costUsd);
        $this->assertSame(4_500, $semana->inputTokens);
        $this->assertSame(10_000, $semana->cacheReadTokens);
        $this->assertSame(12_000, $semana->cacheWriteTokens);
        $this->assertSame(600, $semana->outputTokens);
    }

    public function test_a_lista_de_dias_tem_7_entradas_da_mais_nova_para_a_mais_antiga_e_dia_sem_uso_vem_zerado(): void
    {
        $this->cenario();

        $dias = $this->resumo()->days;

        $this->assertCount(7, $dias);
        $this->assertSame(
            ['11/12', '10/12', '09/12', '08/12', '07/12', '06/12', '05/12'],
            array_map(fn ($d): string => $d->date->format('d/m'), $dias),
        );
        $this->assertSame([2, 1, 0, 0, 0, 0, 2], array_map(fn ($d): int => $d->totals->calls, $dias));
        $this->assertSame('0.000000', $dias[2]->totals->costUsd);
        $this->assertTrue($dias[3]->totals->isEmpty());
    }

    public function test_dia_de_ontem_a_meia_noite_menos_um_segundo_nao_entra_em_hoje(): void
    {
        $this->cenario();

        $resumo = $this->resumo();

        $this->assertSame('0.004000', $resumo->days[1]->totals->costUsd);
        $this->assertSame('0.003000', $resumo->today->costUsd);
    }

    public function test_no_comeco_do_mes_os_7_dias_entram_no_mes_anterior_mas_o_mes_nao(): void
    {
        $this->cenario();
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00:00', config('app.timezone')));

        $resumo = $this->resumo();

        // 30/11 (0,500) está nos 7 dias, e não no mês; 01/12 está nos dois.
        $this->assertSame('0.501000', $resumo->last7Days->costUsd);
        $this->assertSame('0.001000', $resumo->month->costUsd);
        $this->assertSame(1, $resumo->month->calls);
        $this->assertSame(['02/12', '01/12', '30/11', '29/11', '28/11', '27/11', '26/11'], array_map(fn ($d): string => $d->date->format('d/m'), $resumo->days));
    }

    public function test_o_dia_mais_antigo_dos_7_dias_entra_no_primeiro_segundo_e_o_anterior_fica_de_fora(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00:00', config('app.timezone')));
        $this->uso('2026-11-25 23:59:59', '0.100000', $this->ana);
        $this->uso('2026-11-26 00:00:00', '0.010000', $this->ana);

        $resumo = $this->resumo();

        // Hoje (02/12) e os 6 dias anteriores: o 26/11 é o sétimo e o 25/11 já não conta.
        $this->assertSame('26/11', $resumo->days[6]->date->format('d/m'));
        $this->assertSame(1, $resumo->days[6]->totals->calls);
        $this->assertSame('0.010000', $resumo->last7Days->costUsd);
        $this->assertSame(1, $resumo->last7Days->calls);
    }

    public function test_o_que_e_do_futuro_nao_entra_em_nada(): void
    {
        $this->cenario();
        $this->uso('2026-12-12 00:00:00', '0.900000', $this->ana, ['model' => 'modelo-do-futuro']);

        $resumo = $this->resumo();

        // O limite de cima (amanhã 00:00) é exclusivo: a 1ª chamada de amanhã não é do mês nem de nenhum grupo.
        $this->assertSame(7, $resumo->month->calls);
        $this->assertSame('0.041000', $resumo->month->costUsd);
        $this->assertSame(['claude-haiku-5-5', 'modelo-sem-tarifa'], array_map(fn ($g): string => $g->label, $resumo->byModel));
        $this->assertSame('0.025000', $resumo->byUser[0]->totals->costUsd);
        $this->assertSame('0.016000', $resumo->byUser[1]->totals->costUsd);
    }

    public function test_sem_nenhum_uso_tudo_vem_zerado_e_sem_ritmo_para_estimar(): void
    {
        $resumo = $this->resumo();

        $this->assertTrue($resumo->today->isEmpty());
        $this->assertTrue($resumo->month->isEmpty());
        $this->assertTrue($resumo->last7Days->isEmpty());
        $this->assertNull($resumo->priciestDay);
        $this->assertSame([], $resumo->byModel);
        $this->assertSame([], $resumo->byUser);
        $this->assertNull($resumo->callsLeftAtRecentPace());
        $this->assertNull($resumo->tokensLeftAtRecentPace());
        $this->assertSame('0.000000', $resumo->spentTodayUsd);
        $this->assertSame('0.000000', $resumo->averagePerDay());
        $this->assertSame('0.000000', $resumo->projectedMonth());
    }

    // ---------------------------------------------------------------------
    // o gasto de hoje e o teto
    // ---------------------------------------------------------------------

    public function test_o_gasto_de_hoje_e_exatamente_o_que_o_teto_diario_enxerga(): void
    {
        $this->cenario();

        $resumo = $this->resumo();

        $this->assertSame((new DailyBudget)->spent(), $resumo->spentTodayUsd);
        $this->assertSame($resumo->today->costUsd, $resumo->spentTodayUsd);
        $this->assertSame('1.000000', $resumo->limitUsd);
    }

    public function test_quanto_falta_do_teto_e_quanto_ja_foi(): void
    {
        $this->cenario();

        $resumo = $this->resumo();

        $this->assertSame('0.997000', $resumo->remainingUsd());
        $this->assertSame('0.3', $resumo->percentUsed());
        $this->assertFalse($resumo->exceeded());
        $this->assertFalse($resumo->isOff());
    }

    public function test_a_porcentagem_do_teto_arredonda_para_o_decimo_mais_proximo(): void
    {
        // 0,5817% → 0,6 (e não 0,5, que seria só cortar); 0,54% → 0,5; 0,55% → 0,6.
        foreach ([['0.005817', '0.6'], ['0.005400', '0.5'], ['0.005500', '0.6'], ['0.990000', '99.0'], ['0.999000', '99.9']] as [$gasto, $esperado]) {
            LlmUsage::query()->delete();
            $this->uso('2026-12-11 10:00:00', $gasto, $this->ana);

            $this->assertSame($esperado, $this->resumo()->percentUsed(), "gasto de US$ {$gasto}");
        }
    }

    public function test_chegar_exatamente_no_teto_conta_como_estourado_e_nao_sobra_nada(): void
    {
        config(['financeiro.ai.daily_budget_usd' => '0.003']);
        $this->cenario();

        $resumo = $this->resumo();

        $this->assertTrue($resumo->exceeded());
        $this->assertSame('0.000000', $resumo->remainingUsd());
        $this->assertSame('100.0', $resumo->percentUsed());
    }

    public function test_passar_do_teto_nunca_da_falta_negativa_e_a_porcentagem_passa_de_100(): void
    {
        config(['financeiro.ai.daily_budget_usd' => '0.002']);
        $this->cenario();

        $resumo = $this->resumo();

        $this->assertTrue($resumo->exceeded());
        $this->assertSame('0.000000', $resumo->remainingUsd());
        $this->assertSame('150.0', $resumo->percentUsed());
    }

    public function test_teto_zero_desliga_a_ia_e_nao_tem_porcentagem(): void
    {
        config(['financeiro.ai.daily_budget_usd' => '0']);
        $this->cenario();

        $resumo = $this->resumo();

        $this->assertTrue($resumo->isOff());
        $this->assertNull($resumo->percentUsed());
        $this->assertSame('0.000000', $resumo->remainingUsd());
    }

    public function test_o_teto_invalido_conta_como_zero_igual_ao_do_bot(): void
    {
        config(['financeiro.ai.daily_budget_usd' => 'abc']);

        $resumo = $this->resumo();

        $this->assertTrue($resumo->isOff());
        $this->assertSame('0.000000', $resumo->limitUsd);
    }

    public function test_segundos_ate_a_virada_do_dia(): void
    {
        $this->assertSame(9 * 3600 + 30 * 60, $this->resumo()->secondsToMidnight());

        $this->travelTo(CarbonImmutable::parse('2026-12-11 23:59:59', config('app.timezone')));
        $this->assertSame(1, $this->resumo()->secondsToMidnight());

        $this->travelTo(CarbonImmutable::parse('2026-12-11 00:00:00', config('app.timezone')));
        $this->assertSame(86_400, $this->resumo()->secondsToMidnight());
    }

    // ---------------------------------------------------------------------
    // o que ainda cabe
    // ---------------------------------------------------------------------

    public function test_tokens_que_cabem_no_que_falta_do_teto_em_cada_faixa(): void
    {
        $this->cenario();

        // Falta US$ 0,997: ÷ 0,10 (entrada), ÷ 0,01 (leitura de cache) e ÷ 0,50 (saída), por milhão de tokens.
        $this->assertSame(
            ['input' => 9_970_000, 'cache_read' => 99_700_000, 'output' => 1_994_000],
            $this->resumo()->headroomTokens(),
        );
    }

    public function test_tokens_que_cabem_usam_as_tarifas_do_modelo_configurado(): void
    {
        config(['financeiro.ai.model' => 'claude-sonnet-5-5']);
        $this->cenario();

        // Sonnet 5.5: 2,00 / 0,10 / 10,00.
        $this->assertSame(
            ['input' => 498_500, 'cache_read' => 9_970_000, 'output' => 99_700],
            $this->resumo()->headroomTokens(),
        );
    }

    public function test_faixa_sem_tarifa_nao_vira_divisao_por_zero(): void
    {
        config(['financeiro.ai.pricing.claude-haiku-5-5.cache_read' => '0']);

        $faixas = $this->resumo()->headroomTokens();

        $this->assertNull($faixas['cache_read']);
        $this->assertSame(10_000_000, $faixas['input']);
    }

    public function test_ritmo_dos_ultimos_7_dias_vira_chamadas_e_tokens_que_ainda_cabem(): void
    {
        $this->cenario();

        $resumo = $this->resumo();

        // Custo médio por chamada nos 7 dias: 0,020 ÷ 5 = 0,004. Cabe 0,997 ÷ 0,004 = 249 chamadas (249,25 para baixo).
        $this->assertSame('0.004000', $resumo->last7Days->averageCostPerCall());
        $this->assertSame(249, $resumo->callsLeftAtRecentPace());
        // 27.100 tokens em 5 chamadas = 5.420 por chamada.
        $this->assertSame(5_420, $resumo->last7Days->averageTokensPerCall());
        $this->assertSame(249 * 5_420, $resumo->tokensLeftAtRecentPace());
    }

    public function test_chamada_de_custo_zero_nao_gera_estimativa_de_ritmo(): void
    {
        $this->uso('2026-12-10 10:00:00', '0.000000', $this->ana);

        $resumo = $this->resumo();

        $this->assertNull($resumo->callsLeftAtRecentPace());
        // Há tokens por chamada para multiplicar, mas sem número de chamadas não há estimativa (e não "0").
        $this->assertSame(1_100, $resumo->last7Days->averageTokensPerCall());
        $this->assertNull($resumo->tokensLeftAtRecentPace());
    }

    // ---------------------------------------------------------------------
    // o mês: média, projeção e dia mais caro
    // ---------------------------------------------------------------------

    public function test_media_por_dia_e_projecao_do_mes(): void
    {
        $this->cenario();

        $resumo = $this->resumo();

        // 0,041 ÷ 11 (o dia de hoje conta inteiro) = 0,003727; × 31 dias de dezembro = 0,115537.
        $this->assertSame('0.003727', $resumo->averagePerDay());
        $this->assertSame('0.115537', $resumo->projectedMonth());
    }

    public function test_o_dia_mais_caro_do_mes(): void
    {
        $this->cenario();

        $dia = $this->resumo()->priciestDay;

        $this->assertSame('04/12', $dia?->date->format('d/m'));
        $this->assertSame('0.020000', $dia->totals->costUsd);
    }

    public function test_o_dia_mais_caro_soma_o_dia_inteiro_e_nao_olha_so_uma_chamada(): void
    {
        $this->uso('2026-12-03 10:00:00', '0.015000', $this->ana);
        $this->uso('2026-12-06 10:00:00', '0.010000', $this->ana);
        $this->uso('2026-12-06 11:00:00', '0.010000', $this->ana);

        // A maior chamada é a de 03/12 (0,015), mas o dia mais caro é 06/12 (0,020).
        $this->assertSame('06/12', $this->resumo()->priciestDay?->date->format('d/m'));
    }

    public function test_empate_no_dia_mais_caro_fica_com_o_mais_antigo(): void
    {
        $this->uso('2026-12-08 10:00:00', '0.010000', $this->ana);
        $this->uso('2026-12-03 10:00:00', '0.010000', $this->ana);
        $this->uso('2026-12-09 10:00:00', '0.010000', $this->ana);

        $this->assertSame('03/12', $this->resumo()->priciestDay?->date->format('d/m'));
    }

    public function test_o_dia_mais_caro_nunca_e_do_mes_anterior(): void
    {
        $this->cenario();

        // 30/11 custou 0,500, o dobro de qualquer dia de dezembro, e não pode aparecer.
        $this->assertNotSame('30/11', $this->resumo()->priciestDay?->date->format('d/m'));
    }

    // ---------------------------------------------------------------------
    // por modelo e por pessoa
    // ---------------------------------------------------------------------

    public function test_por_modelo_no_mes_do_mais_caro_ao_mais_barato_e_avisa_o_que_nao_tem_tarifa(): void
    {
        $this->cenario();

        $modelos = $this->resumo()->byModel;

        $this->assertCount(2, $modelos);
        $this->assertSame('claude-haiku-5-5', $modelos[0]->label);
        $this->assertSame('0.039000', $modelos[0]->totals->costUsd);
        $this->assertSame(6, $modelos[0]->totals->calls);
        $this->assertTrue($modelos[0]->hasRates);

        $this->assertSame('modelo-sem-tarifa', $modelos[1]->label);
        $this->assertSame('0.002000', $modelos[1]->totals->costUsd);
        $this->assertFalse($modelos[1]->hasRates);
    }

    public function test_por_pessoa_no_mes_do_que_mais_gastou_ao_que_menos_gastou(): void
    {
        $this->cenario();

        $pessoas = $this->resumo()->byUser;

        $this->assertSame(['Beto', 'Ana'], array_map(fn ($g): string => $g->label, $pessoas));
        $this->assertSame('0.025000', $pessoas[0]->totals->costUsd);
        $this->assertSame(3, $pessoas[0]->totals->calls);
        $this->assertSame('0.016000', $pessoas[1]->totals->costUsd);
        $this->assertSame(4, $pessoas[1]->totals->calls);
    }

    public function test_por_pessoa_os_tokens_de_cada_faixa_ficam_na_faixa_certa(): void
    {
        $this->cenario();

        [$beto, $ana] = $this->resumo()->byUser;

        // Beto: 04/12, 05/12 20:00 e hoje 13:45 (500 de entrada, 12.000 gravados no cache, 100 de saída).
        $this->assertSame(2_500, $beto->totals->inputTokens);
        $this->assertSame(0, $beto->totals->cacheReadTokens);
        $this->assertSame(12_000, $beto->totals->cacheWriteTokens);
        $this->assertSame(300, $beto->totals->outputTokens);

        // Ana: 01/12, 05/12, 10/12 e hoje 00:00 (10.000 lidos do cache, 200 de saída).
        $this->assertSame(4_000, $ana->totals->inputTokens);
        $this->assertSame(10_000, $ana->totals->cacheReadTokens);
        $this->assertSame(0, $ana->totals->cacheWriteTokens);
        $this->assertSame(500, $ana->totals->outputTokens);
        $this->assertSame('11/12 00:00', $ana->totals->lastAt?->format('d/m H:i'));
    }

    public function test_empate_de_custo_por_modelo_fica_em_ordem_alfabetica(): void
    {
        // O "z" entra primeiro de propósito: sem desempate a ordem seria a de chegada.
        $this->uso('2026-12-09 10:00:00', '0.010000', $this->ana, ['model' => 'zeta-modelo']);
        $this->uso('2026-12-09 11:00:00', '0.010000', $this->ana, ['model' => 'alfa-modelo']);
        $this->uso('2026-12-09 12:00:00', '0.010000', $this->ana, ['model' => 'meio-modelo']);

        $this->assertSame(
            ['alfa-modelo', 'meio-modelo', 'zeta-modelo'],
            array_map(fn ($g): string => $g->label, $this->resumo()->byModel),
        );
    }

    public function test_empate_de_custo_por_pessoa_fica_na_ordem_do_cadastro(): void
    {
        // O Beto (cadastrado depois) gasta primeiro; sem desempate ele sairia na frente da Ana.
        $this->uso('2026-12-09 10:00:00', '0.010000', $this->beto);
        $this->uso('2026-12-09 11:00:00', '0.010000', $this->ana);

        $this->assertSame(['Ana', 'Beto'], array_map(fn ($g): string => $g->label, $this->resumo()->byUser));
    }

    public function test_pessoa_sem_nome_aparece_pelo_numero_do_usuario(): void
    {
        $anonimo = TelegramUser::factory()->create(['name' => null]);
        $this->uso('2026-12-09 10:00:00', '0.001000', $anonimo);

        $pessoas = $this->resumo()->byUser;

        $this->assertCount(1, $pessoas);
        $this->assertSame('Usuário '.$anonimo->id, $pessoas[0]->label);
    }

    public function test_nome_so_com_espacos_vale_como_sem_nome_e_nome_com_espacos_nas_pontas_sai_limpo(): void
    {
        $branco = TelegramUser::factory()->create(['name' => '   ']);
        $carla = TelegramUser::factory()->create(['name' => '  Carla  ']);
        $this->uso('2026-12-09 10:00:00', '0.002000', $branco);
        $this->uso('2026-12-09 11:00:00', '0.001000', $carla);

        $this->assertSame(
            ['Usuário '.$branco->id, 'Carla'],
            array_map(fn ($g): string => $g->label, $this->resumo()->byUser),
        );
    }

    public function test_somar_totais_soma_tudo_e_guarda_a_chamada_mais_recente(): void
    {
        $zona = config('app.timezone');
        $a = new UsageTotals(1, '0.001000', 10, 20, 30, 40, CarbonImmutable::parse('2026-12-11 10:00:00', $zona));
        $b = new UsageTotals(2, '0.002500', 1, 2, 3, 4, CarbonImmutable::parse('2026-12-11 12:00:00', $zona));

        foreach ([$a->plus($b), $b->plus($a)] as $soma) {
            $this->assertSame(3, $soma->calls);
            $this->assertSame('0.003500', $soma->costUsd);
            $this->assertSame(11, $soma->inputTokens);
            $this->assertSame(22, $soma->cacheReadTokens);
            $this->assertSame(33, $soma->cacheWriteTokens);
            $this->assertSame(44, $soma->outputTokens);
            $this->assertSame('12:00', $soma->lastAt?->format('H:i'), 'vale a chamada mais recente, em qualquer ordem');
        }

        // Somar com um total vazio (de um dia sem uso) não apaga nem inventa a hora.
        $this->assertSame('10:00', UsageTotals::empty()->plus($a)->lastAt?->format('H:i'));
        $this->assertSame('10:00', $a->plus(UsageTotals::empty())->lastAt?->format('H:i'));
        $this->assertNull(UsageTotals::empty()->plus(UsageTotals::empty())->lastAt);
    }

    public function test_tarifa_do_modelo_configurado_e_se_ele_esta_na_tabela(): void
    {
        $resumo = $this->resumo();

        $this->assertTrue($resumo->modelHasRates);
        $this->assertSame('claude-haiku-5-5', $resumo->model);
        $this->assertSame('0.10', $resumo->rates['input']);
        $this->assertSame('0.50', $resumo->rates['output']);

        config(['financeiro.ai.model' => 'modelo-inventado']);

        $outro = $this->resumo();

        $this->assertFalse($outro->modelHasRates);
        // Sem linha própria, vale a tarifa mais alta do catálogo (a conservadora).
        $this->assertSame('8.00', $outro->rates['input']);
    }

    // ---------------------------------------------------------------------
    // poucas consultas
    // ---------------------------------------------------------------------

    public function test_monta_tudo_com_poucas_consultas_agrupadas(): void
    {
        $this->cenario();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->resumo();

        // Por dia, por modelo, por pessoa e o gasto de hoje do teto: 4, não uma por número mostrado.
        $this->assertCount(4, DB::getQueryLog());
    }

    public function test_so_le_nunca_grava(): void
    {
        $this->cenario();
        $antes = LlmUsage::query()->count();

        $this->resumo();

        $this->assertSame($antes, LlmUsage::query()->count());
    }
}
