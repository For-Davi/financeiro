<?php

namespace Tests\Feature\Telegram;

use App\Ai\Usage\UsageDay;
use App\Ai\Usage\UsageGroup;
use App\Ai\Usage\UsageSummary;
use App\Ai\Usage\UsageTotals;
use App\Telegram\Formatters\CostText;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * F4-03: o texto do `/custo` ({@see CostText}). Sem banco: cada teste monta o {@see UsageSummary} à mão e confere o que o
 * administrador lê. "Agora" = 11/12/2026 14:30 (faltam 9h 30min para a virada do dia). Só números fictícios.
 */
class CostTextTest extends TestCase
{
    private const HAIKU = ['input' => '0.10', 'output' => '0.50', 'cache_read' => '0.01', 'cache_write' => '0.125'];

    private function agora(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-11 14:30:00', config('app.timezone'));
    }

    private function hoje(): UsageTotals
    {
        return new UsageTotals(12, '0.005817', 7_225, 133_892, 12_172, 1_461, CarbonImmutable::parse('2026-12-11 14:12:00', config('app.timezone')));
    }

    /** Sete dias: hoje com o uso de `hoje()`, ontem com 1 chamada, o resto sem uso. */
    private function dias(?UsageTotals $hoje = null): array
    {
        $agora = $this->agora()->startOfDay();
        $ontem = new UsageTotals(1, '0.004000', 1_000, 0, 0, 100);

        return array_map(
            fn (int $i): UsageDay => new UsageDay($agora->subDays($i), match ($i) {
                0 => $hoje ?? $this->hoje(),
                1 => $ontem,
                default => UsageTotals::empty(),
            }),
            range(0, 6),
        );
    }

    /** @param array<string, mixed> $troca */
    private function resumo(array $troca = []): UsageSummary
    {
        $mes = new UsageTotals(143, '0.042000', 100_000, 1_500_000, 100_000, 20_000);

        return new UsageSummary(...array_merge([
            'now' => $this->agora(),
            'model' => 'claude-haiku-5-5',
            'modelHasRates' => true,
            'rates' => self::HAIKU,
            'limitUsd' => '1.000000',
            'spentTodayUsd' => '0.005817',
            'today' => $this->hoje(),
            'month' => $mes,
            'last7Days' => new UsageTotals(30, '0.015000', 20_000, 300_000, 30_000, 4_000),
            'days' => $this->dias(),
            'priciestDay' => new UsageDay(CarbonImmutable::parse('2026-12-09', config('app.timezone')), new UsageTotals(20, '0.021000')),
            'byModel' => [new UsageGroup('claude-haiku-5-5', $mes)],
            'byUser' => [],
        ], $troca));
    }

    private function texto(array $troca = []): string
    {
        return (new CostText)->render($this->resumo($troca));
    }

    /** @return list<string> */
    private function linhas(array $troca = []): array
    {
        return explode("\n", $this->texto($troca));
    }

    // ---------------------------------------------------------------------
    // hoje
    // ---------------------------------------------------------------------

    public function test_cabecalho_com_a_data_e_a_hora(): void
    {
        $this->assertSame('💰 Custo da IA · 11/12/2026 14:30', $this->linhas()[0]);
    }

    public function test_hoje_mostra_gasto_teto_porcentagem_o_que_falta_e_a_virada_do_dia(): void
    {
        $linhas = $this->linhas();

        $this->assertContains('HOJE (desde 00:00)', $linhas);
        $this->assertContains('Gasto: US$ 0,0058 de US$ 1,00 (0,6%)', $linhas);
        $this->assertContains('Falta: US$ 0,9942 · o dia vira em 9h 30min', $linhas);
    }

    public function test_hoje_mostra_chamadas_ultima_hora_tokens_cache_e_media(): void
    {
        $linhas = $this->linhas();

        $this->assertContains('Chamadas à API: 12 (a última às 14:12)', $linhas);
        $this->assertContains('Tokens: 154.750 no total', $linhas);
        $this->assertContains('   entrada sem cache 7.225 · lidos do cache 133.892', $linhas);
        $this->assertContains('   gravados no cache 12.172 · saída 1.461', $linhas);
        // 133.892 de 153.289 de entrada = 87,3%.
        $this->assertContains('Cache: 87% da entrada veio do cache', $linhas);
        $this->assertContains('Média: US$ 0,0005 por chamada', $linhas);
    }

    public function test_hoje_sem_nenhuma_chamada(): void
    {
        $texto = $this->texto(['today' => UsageTotals::empty(), 'spentTodayUsd' => '0.000000']);

        $this->assertStringContainsString('Gasto: US$ 0,0000 de US$ 1,00 (0,0%)', $texto);
        $this->assertStringContainsString('Nenhuma chamada à API hoje.', $texto);
        $this->assertStringNotContainsString('Chamadas à API:', $texto);
        $this->assertStringNotContainsString('Média:', $texto);
    }

    public function test_uma_chamada_so_fica_no_singular(): void
    {
        $texto = $this->texto(['month' => new UsageTotals(1, '0.000500', 500, 0, 0, 50), 'today' => new UsageTotals(1, '0.000500', 500, 0, 0, 50)]);

        $this->assertStringContainsString('Gasto: US$ 0,0005 em 1 chamada', $texto);
        $this->assertStringNotContainsString('1 chamadas', $texto);
    }

    public function test_sem_entrada_nenhuma_nao_tem_linha_de_cache(): void
    {
        $texto = $this->texto(['today' => new UsageTotals(1, '0.000001', 0, 0, 0, 0)]);

        $linhaDeHoje = explode('AINDA CABE HOJE', $texto)[0];

        $this->assertStringNotContainsString('Cache:', $linhaDeHoje);
    }

    // ---------------------------------------------------------------------
    // teto estourado e IA desligada
    // ---------------------------------------------------------------------

    public function test_teto_atingido_avisa_quando_a_ia_volta_e_nao_mostra_o_que_ainda_cabe(): void
    {
        $texto = $this->texto(['spentTodayUsd' => '1.000000']);

        $this->assertStringContainsString('Gasto: US$ 1,00 de US$ 1,00 (100,0%)', $texto);
        $this->assertStringContainsString('⛔ Teto atingido: a IA só volta à meia-noite (em 9h 30min). Comandos e botões continuam funcionando.', $texto);
        $this->assertStringNotContainsString('Falta:', $texto);
        $this->assertStringNotContainsString('AINDA CABE HOJE', $texto);
    }

    public function test_ia_desligada_com_teto_zero(): void
    {
        $texto = $this->texto(['limitUsd' => '0.000000', 'spentTodayUsd' => '0.000000', 'today' => UsageTotals::empty()]);

        $this->assertStringContainsString('Gasto: US$ 0,0000 (o teto de hoje é zero)', $texto);
        $this->assertStringContainsString('⚠️ A IA está desligada de propósito: o teto de hoje é zero.', $texto);
        $this->assertStringNotContainsString('AINDA CABE HOJE', $texto);
        $this->assertStringNotContainsString('Falta:', $texto);
        $this->assertStringNotContainsString('%)', $texto);
    }

    // ---------------------------------------------------------------------
    // o que ainda cabe
    // ---------------------------------------------------------------------

    public function test_ainda_cabe_traduz_o_que_falta_em_tokens_de_cada_faixa_e_no_ritmo_recente(): void
    {
        $linhas = $this->linhas();

        $this->assertContains('AINDA CABE HOJE', $linhas);
        $this->assertContains('Só pelo teto, cada faixa valendo sozinha (não se somam):', $linhas);
        // Falta US$ 0,994183.
        $this->assertContains('• ≈ 9,94 mi tokens de entrada sem cache', $linhas);
        $this->assertContains('• ≈ 99,42 mi tokens lidos do cache', $linhas);
        $this->assertContains('• ≈ 1,99 mi tokens de saída', $linhas);
        // 7 dias: US$ 0,0005 e 11.800 tokens por chamada; 0,994183 ÷ 0,0005 = 1.988 chamadas = 23.458.400 tokens.
        $this->assertContains('No ritmo dos últimos 7 dias (US$ 0,0005 e 11.800 tokens por chamada): ≈ 1.988 chamadas, ≈ 23,46 mi tokens.', $linhas);
    }

    public function test_sem_historico_nos_7_dias_nao_inventa_ritmo(): void
    {
        $texto = $this->texto(['last7Days' => UsageTotals::empty()]);

        $this->assertStringContainsString('Sem chamadas nos últimos 7 dias para estimar o seu ritmo.', $texto);
        $this->assertStringNotContainsString('No ritmo dos últimos 7 dias', $texto);
        $this->assertStringContainsString('• ≈ 9,94 mi tokens de entrada sem cache', $texto);
    }

    public function test_faixa_sem_tarifa_some_da_lista_do_que_cabe(): void
    {
        $texto = $this->texto(['rates' => ['input' => '0.10', 'output' => '0.50', 'cache_read' => '0', 'cache_write' => '0.125']]);

        // Só a seção "ainda cabe" (a linha de tokens de hoje também diz "lidos do cache").
        $cabe = explode('No ritmo', explode('AINDA CABE HOJE', $texto)[1])[0];

        $this->assertStringNotContainsString('lidos do cache', $cabe);
        $this->assertStringContainsString('de entrada sem cache', $cabe);
        $this->assertStringContainsString('de saída', $cabe);
    }

    // ---------------------------------------------------------------------
    // mês e 7 dias
    // ---------------------------------------------------------------------

    public function test_mes_mostra_gasto_tokens_media_projecao_e_o_dia_mais_caro(): void
    {
        $linhas = $this->linhas();

        $this->assertContains('MÊS · dezembro de 2026', $linhas);
        $this->assertContains('Gasto: US$ 0,0420 em 143 chamadas', $linhas);
        $this->assertContains('Tokens: 1,72 mi no total', $linhas);
        // 0,042 ÷ 11 = 0,003818; × 31 = 0,118358.
        $this->assertContains('Média por dia: US$ 0,0038 · projeção até o fim do mês: US$ 0,1184', $linhas);
        $this->assertContains('Dia mais caro: 09/12 (US$ 0,0210)', $linhas);
    }

    public function test_mes_sem_nenhuma_chamada(): void
    {
        $texto = $this->texto(['month' => UsageTotals::empty(), 'priciestDay' => null]);

        $this->assertStringContainsString('Nenhuma chamada à API neste mês.', $texto);
        $this->assertStringNotContainsString('Média por dia', $texto);
        $this->assertStringNotContainsString('Dia mais caro', $texto);
    }

    public function test_os_sete_dias_em_ordem_com_hoje_marcado_e_dia_sem_uso_dito_assim(): void
    {
        $linhas = $this->linhas();
        $inicio = array_search('ÚLTIMOS 7 DIAS', $linhas, true);

        $this->assertIsInt($inicio);
        $this->assertSame([
            '11/12 (hoje) · US$ 0,0058 · 12 chamadas',
            '10/12 · US$ 0,0040 · 1 chamada',
            '09/12 · sem uso',
            '08/12 · sem uso',
            '07/12 · sem uso',
            '06/12 · sem uso',
            '05/12 · sem uso',
        ], array_slice($linhas, $inicio + 1, 7));
    }

    public function test_o_nome_do_mes_vem_em_portugues_para_todos_os_meses(): void
    {
        $esperados = [1 => 'janeiro', 2 => 'fevereiro', 3 => 'março', 4 => 'abril', 5 => 'maio', 6 => 'junho', 7 => 'julho', 8 => 'agosto', 9 => 'setembro', 10 => 'outubro', 11 => 'novembro', 12 => 'dezembro'];

        foreach ($esperados as $numero => $nome) {
            $agora = CarbonImmutable::create(2027, $numero, 15, 12, 0, 0, config('app.timezone'));
            $this->assertStringContainsString("MÊS · {$nome} de 2027", (new CostText)->render($this->resumo(['now' => $agora])), "mês {$numero}");
        }
    }

    // ---------------------------------------------------------------------
    // por modelo e por pessoa
    // ---------------------------------------------------------------------

    public function test_por_modelo_com_custo_chamadas_e_tokens(): void
    {
        $this->assertContains('• claude-haiku-5-5: US$ 0,0420 · 143 chamadas · 1,72 mi tokens', $this->linhas());
    }

    public function test_modelo_sem_tarifa_vem_com_aviso_na_linha_e_nas_notas(): void
    {
        $mes = new UsageTotals(2, '0.002000', 100, 0, 0, 10);
        $texto = $this->texto([
            'model' => 'modelo-x',
            'modelHasRates' => false,
            'byModel' => [new UsageGroup('modelo-x', $mes, hasRates: false)],
        ]);

        $this->assertStringContainsString('• modelo-x: US$ 0,0020 · 2 chamadas · 110 tokens ⚠️ sem tarifa cadastrada: custo estimado pela tarifa mais alta', $texto);
        $this->assertStringContainsString('⚠️ O modelo configurado (modelo-x) não tem tarifa na tabela: o custo dele é estimado pela tarifa mais alta.', $texto);
        // O aviso abre as notas, antes das explicações.
        $this->assertLessThan(strpos($texto, 'ℹ️'), strpos($texto, '⚠️ O modelo configurado'));
    }

    public function test_modelo_com_tarifa_nao_leva_aviso(): void
    {
        $this->assertStringNotContainsString('sem tarifa', $this->texto());
        $this->assertStringNotContainsString('não tem tarifa', $this->texto());
    }

    public function test_uma_pessoa_so_nao_ganha_secao_por_pessoa(): void
    {
        $texto = $this->texto(['byUser' => [new UsageGroup('Ana', new UsageTotals(5, '0.010000'))]]);

        $this->assertStringNotContainsString('POR PESSOA', $texto);
    }

    public function test_duas_pessoas_ou_mais_ganham_secao_por_pessoa(): void
    {
        $texto = $this->texto(['byUser' => [
            new UsageGroup('Beto', new UsageTotals(3, '0.025000', 3_000, 0, 0, 300)),
            new UsageGroup('Ana', new UsageTotals(1, '0.016000', 1_000, 0, 0, 100)),
        ]]);

        $this->assertStringContainsString('POR PESSOA (no mês)', $texto);
        $this->assertStringContainsString('• Beto: US$ 0,0250 · 3 chamadas · 3.300 tokens', $texto);
        $this->assertStringContainsString('• Ana: US$ 0,0160 · 1 chamada · 1.100 tokens', $texto);
        $this->assertLessThan(strpos($texto, 'Ana:'), strpos($texto, 'Beto:'), 'na ordem recebida (do que mais gastou)');
    }

    // ---------------------------------------------------------------------
    // notas
    // ---------------------------------------------------------------------

    public function test_diz_que_e_estimativa_e_o_que_o_bot_nao_consegue_ver(): void
    {
        $texto = $this->texto();

        $this->assertStringContainsString('estimativa', $texto);
        $this->assertStringContainsString('financeiro.ai.pricing', $texto);
        $this->assertStringContainsString('Console da Anthropic', $texto);
        $this->assertStringContainsString('O saldo de créditos e a fatura da conta o bot não consegue ver', $texto);
        $this->assertStringContainsString('chave de administrador', $texto);
        $this->assertStringContainsString('a avaliação (ai:eval) e testes não são gravadas', $texto);
    }

    public function test_cabe_numa_mensagem_do_telegram_mesmo_com_tudo_preenchido(): void
    {
        $grupos = array_map(fn (int $i): UsageGroup => new UsageGroup("Pessoa {$i}", new UsageTotals($i, '0.010000', 1_000, 0, 0, 100)), range(1, 8));
        $modelos = array_map(fn (int $i): UsageGroup => new UsageGroup("modelo-{$i}", new UsageTotals($i, '0.010000', 1_000, 0, 0, 100), hasRates: false), range(1, 5));

        $texto = $this->texto(['byUser' => $grupos, 'byModel' => $modelos, 'modelHasRates' => false]);

        $this->assertLessThan(4096, mb_strlen($texto));
        $this->assertStringEndsNotWith("\n", $texto);
    }

    // ---------------------------------------------------------------------
    // números
    // ---------------------------------------------------------------------

    public function test_dinheiro_abaixo_de_um_dolar_tem_4_casas_e_de_um_dolar_em_diante_2(): void
    {
        $casos = [
            ['0.005817', 'US$ 0,0058'],
            ['0.005850', 'US$ 0,0059'],
            ['0.999000', 'US$ 0,9990'],
            ['1.000000', 'US$ 1,00'],
            ['1.505000', 'US$ 1,51'],
            ['12.340000', 'US$ 12,34'],
            ['1234.500000', 'US$ 1.234,50'],
            ['1234567.891000', 'US$ 1.234.567,89'],
            ['0.000000', 'US$ 0,0000'],
        ];

        foreach ($casos as [$valor, $esperado]) {
            // A 1ª linha "Gasto:" é a de hoje (a do mês vem depois).
            $gasto = array_values(array_filter($this->linhas(['spentTodayUsd' => $valor]), fn (string $l): bool => str_starts_with($l, 'Gasto: ')))[0];

            $this->assertStringStartsWith("Gasto: {$esperado} de US$ 1,00", $gasto, "valor {$valor}");
        }
    }

    public function test_arredondar_para_cima_ate_um_dolar_cai_em_duas_casas(): void
    {
        // 0,99996 arredondaria para "1,0000"; de US$ 1 em diante o padrão é 2 casas.
        $this->assertStringContainsString('Gasto: US$ 1,00 de US$ 1,00', $this->texto(['spentTodayUsd' => '0.999960']));
    }

    public function test_valor_positivo_que_some_no_arredondamento_nao_aparece_como_zero(): void
    {
        $texto = $this->texto(['today' => new UsageTotals(1, '0.000040', 100, 0, 0, 10)]);

        $this->assertStringContainsString('Média: menos de US$ 0,0001 por chamada', $texto);
    }

    public function test_tokens_ate_999999_inteiros_e_de_um_milhao_em_diante_em_milhoes(): void
    {
        $casos = [[0, '0'], [999, '999'], [1_000, '1.000'], [999_999, '999.999'], [1_000_000, '1,00 mi'], [1_234_567, '1,23 mi'], [1_235_000, '1,24 mi'], [250_000_000, '250,00 mi']];

        foreach ($casos as [$tokens, $esperado]) {
            $this->assertContains("Tokens: {$esperado} no total", $this->linhas(['today' => new UsageTotals(1, '0.000100', $tokens, 0, 0, 0)]), "{$tokens} tokens");
        }
    }

    public function test_duracao_ate_a_virada_do_dia(): void
    {
        $casos = [
            ['2026-12-11 14:30:00', '9h 30min'],
            ['2026-12-11 23:00:00', '1h'],
            ['2026-12-11 22:59:01', '1h 1min'],
            ['2026-12-11 23:15:00', '45min'],
            ['2026-12-11 23:59:30', '1min'],
            ['2026-12-11 00:00:00', '24h'],
        ];

        foreach ($casos as [$quando, $esperado]) {
            $agora = CarbonImmutable::parse($quando, config('app.timezone'));

            $this->assertContains("Falta: US$ 0,9942 · o dia vira em {$esperado}", $this->linhas(['now' => $agora]), $quando);
        }
    }
}
