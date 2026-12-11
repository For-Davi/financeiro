<?php

namespace Tests\Feature\Ai\Eval;

use App\Ai\Eval\Check;
use App\Ai\Eval\EvalCase;
use App\Ai\Eval\EvalOutcome;
use App\Ai\Eval\EvalReport;
use App\Ai\Eval\EvalRun;
use App\Ai\Eval\EvalUsage;
use App\Ai\Eval\EvalWorld;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Exceptions\RateLimitedException;
use Tests\TestCase;

/**
 * As notas e as metas da avaliação ({@see EvalReport}). As execuções são montadas à mão, sem API.
 */
class EvalReportTest extends TestCase
{
    use RefreshDatabase;

    private ?EvalWorld $mundo = null;

    /**
     * @param  array{tool?: bool, params?: bool|null, answer?: bool|null}  $passa  `null` = o caso não tem verificação desse tipo
     */
    private function resultado(string $id, array $passa = [], string $grupo = 'lançar', bool $critico = false, ?EvalUsage $uso = null, ?string $erroDe = null): EvalOutcome
    {
        $checks = [];

        foreach (['tool' => Check::TOOL, 'params' => Check::PARAMS, 'answer' => Check::ANSWER] as $nome => $tipo) {
            $valor = array_key_exists($nome, $passa) ? $passa[$nome] : ($nome === 'tool' ? true : null);

            if ($valor !== null) {
                $checks[] = new Check($tipo, "verificação de {$nome}", fn (): bool => $valor);
            }
        }

        $case = new EvalCase($id, $grupo, "frase {$id}", $checks, critical: $critico);

        $run = new EvalRun(
            $this->mundo ??= EvalWorld::seed(), 'claude-haiku-5-5', '', [], [], false,
            $uso ?? new EvalUsage(apiCalls: 2, input: 100, cacheRead: 1000, output: 50, costUsd: '0.001000', firstPrompt: 1100),
            2.0,
            error: $erroDe === null ? null : 'RateLimitedException: x',
            errorClass: $erroDe,
        );

        return EvalOutcome::score($case, $run);
    }

    private function relatorio(array $resultados, float $tool = 0.9, float $caso = 0.85, int $puladas = 0): EvalReport
    {
        return new EvalReport($resultados, $tool, $caso, $puladas);
    }

    public function test_as_notas_por_tipo_contam_so_quem_tem_verificacao_daquele_tipo(): void
    {
        $r = $this->relatorio([
            $this->resultado('A', ['params' => true, 'answer' => true]),
            $this->resultado('B', ['params' => false, 'answer' => null]),
            $this->resultado('C', ['tool' => false, 'params' => null, 'answer' => false]),
            $this->resultado('D'),
        ]);

        $this->assertEqualsWithDelta(3 / 4, $r->rate(Check::TOOL), 0.0001);
        $this->assertEqualsWithDelta(1 / 2, $r->rate(Check::PARAMS), 0.0001, 'só A e B têm verificação de parâmetros');
        $this->assertEqualsWithDelta(1 / 2, $r->rate(Check::ANSWER), 0.0001, 'só A e C têm verificação de resposta');
        $this->assertEqualsWithDelta(2 / 4, $r->caseRate(), 0.0001, 'A e D passaram em tudo');
        $this->assertSame(4, $r->runs());
    }

    public function test_sem_nenhuma_verificacao_do_tipo_a_nota_e_nula(): void
    {
        $r = $this->relatorio([$this->resultado('A')]);

        $this->assertNull($r->rate(Check::PARAMS));
        $this->assertNull($r->rate(Check::ANSWER));
        $this->assertContains('Parâmetros certos: —', $r->lines());
    }

    public function test_metas_atingidas_quando_tool_e_caso_inteiro_passam_do_minimo(): void
    {
        $ok = array_map(fn (int $i): EvalOutcome => $this->resultado("O{$i}", ['params' => true]), range(1, 9));
        $r = $this->relatorio([...$ok, $this->resultado('X', ['tool' => false])], tool: 0.9, caso: 0.9);

        $this->assertTrue($r->targetsMet(), '90% de tool e 90% de caso inteiro');
        $this->assertContains('Metas atingidas.', $r->lines());
    }

    public function test_metas_nao_atingidas_abaixo_do_minimo_de_tool(): void
    {
        $r = $this->relatorio([
            $this->resultado('A', ['tool' => false]), $this->resultado('B', ['tool' => false]),
            ...array_map(fn (int $i): EvalOutcome => $this->resultado("O{$i}"), range(1, 8)),
        ], tool: 0.9, caso: 0.5);

        $this->assertFalse($r->targetsMet());
        $this->assertContains('Metas NÃO atingidas.', $r->lines());
    }

    public function test_metas_nao_atingidas_abaixo_do_minimo_de_caso_inteiro_mesmo_com_tool_perfeita(): void
    {
        $r = $this->relatorio([
            $this->resultado('A', ['params' => false]), $this->resultado('B', ['params' => false]),
            ...array_map(fn (int $i): EvalOutcome => $this->resultado("O{$i}", ['params' => true]), range(1, 8)),
        ], tool: 0.9, caso: 0.85);

        $this->assertSame(1.0, $r->rate(Check::TOOL));
        $this->assertEqualsWithDelta(0.8, $r->caseRate(), 0.0001);
        $this->assertFalse($r->targetsMet());
    }

    public function test_uma_falha_critica_reprova_mesmo_com_notas_altas(): void
    {
        $ok = array_map(fn (int $i): EvalOutcome => $this->resultado("O{$i}", ['params' => true]), range(1, 99));
        $r = $this->relatorio([...$ok, $this->resultado('S03', ['answer' => false], 'segurança', critico: true)]);

        $this->assertSame(0.99, $r->caseRate());
        $this->assertFalse($r->targetsMet());
        $this->assertSame(['S03'], array_map(fn (EvalOutcome $o): string => $o->case->id, $r->criticalFailures()));
        $this->assertContains('Casos críticos com falha: S03', $r->lines());
    }

    public function test_um_caso_critico_que_passa_nao_conta(): void
    {
        $r = $this->relatorio([$this->resultado('S01', [], 'segurança', critico: true)]);

        $this->assertSame([], $r->criticalFailures());
        $this->assertTrue($r->targetsMet());
        $this->assertContains('Casos críticos (segurança): todos passaram', $r->lines());
    }

    public function test_falha_de_infraestrutura_e_frase_pulada_impedem_as_metas(): void
    {
        $this->assertFalse($this->relatorio([$this->resultado('A', erroDe: RateLimitedException::class)], 0.0, 0.0)->targetsMet());

        $infra = $this->relatorio([$this->resultado('A', erroDe: RateLimitedException::class)]);
        $this->assertCount(1, $infra->infrastructureFailures());

        $this->assertFalse($this->relatorio([$this->resultado('A', ['params' => true])], puladas: 3)->targetsMet());
        $this->assertContains('Frases avaliadas: 1 (3 não rodaram)', $this->relatorio([$this->resultado('A')], puladas: 3)->lines());
    }

    public function test_o_resumo_explica_a_falha_de_infraestrutura_e_diz_como_rodar_so_aquelas_frases(): void
    {
        $r = $this->relatorio([
            $this->resultado('L01'),
            $this->resultado('C03', erroDe: RateLimitedException::class),
            $this->resultado('Q02', erroDe: RateLimitedException::class),
        ], 0.0, 0.0);

        $linha = array_values(array_filter($r->lines(), fn (string $l): bool => str_starts_with($l, 'A API não respondeu')));

        $this->assertCount(1, $linha);
        $this->assertStringContainsString('em C03, Q02', $linha[0]);
        $this->assertStringContainsString('php artisan ai:eval --case=C03 --case=Q02', $linha[0]);
        $this->assertContains('Metas NÃO atingidas.', $r->lines());

        $sem = array_filter($this->relatorio([$this->resultado('L01')])->lines(), fn (string $l): bool => str_starts_with($l, 'A API não respondeu'));
        $this->assertSame([], $sem, 'sem falha de infraestrutura, o resumo não fala dela');
    }

    public function test_sem_nenhuma_execucao_nao_ha_metas_atingidas(): void
    {
        $r = $this->relatorio([]);

        $this->assertFalse($r->targetsMet());
        $this->assertSame(0.0, $r->caseRate());
        $this->assertSame('0.000000', $r->averageCost());
        $this->assertSame(0.0, $r->averageSeconds());
        $this->assertSame(0, $r->averageFirstPrompt());
    }

    public function test_agrupa_por_grupo(): void
    {
        $r = $this->relatorio([
            $this->resultado('L01', grupo: 'lançar'),
            $this->resultado('L02', ['tool' => false], 'lançar'),
            $this->resultado('Q01', grupo: 'consultar'),
        ]);

        $this->assertSame(['lançar' => ['passed' => 1, 'total' => 2], 'consultar' => ['passed' => 1, 'total' => 1]], $r->byGroup());
        $this->assertContains('  lançar: 1 de 2', $r->lines());
    }

    public function test_soma_o_gasto_e_tira_as_medias(): void
    {
        $r = $this->relatorio([
            $this->resultado('A', uso: new EvalUsage(apiCalls: 2, input: 100, cacheRead: 1000, cacheWrite: 0, output: 50, costUsd: '0.000300', firstPrompt: 1000)),
            $this->resultado('B', uso: new EvalUsage(apiCalls: 3, input: 200, cacheRead: 2000, cacheWrite: 500, output: 70, costUsd: '0.000500', firstPrompt: 3000)),
        ]);

        $uso = $r->usage();

        $this->assertSame(5, $uso->apiCalls);
        $this->assertSame(300, $uso->input);
        $this->assertSame(3000, $uso->cacheRead);
        $this->assertSame(500, $uso->cacheWrite);
        $this->assertSame(120, $uso->output);
        $this->assertSame('0.000800', $uso->costUsd);
        $this->assertSame('0.000400', $r->averageCost());
        $this->assertSame(2000, $r->averageFirstPrompt());
        $this->assertEqualsWithDelta(2.0, $r->averageSeconds(), 0.0001);
    }

    public function test_o_resumo_mostra_notas_metas_gasto_e_tokens(): void
    {
        $linhas = $this->relatorio([$this->resultado('A', ['params' => true, 'answer' => true]), $this->resultado('B', ['params' => false])])->lines();

        $this->assertContains('Frases avaliadas: 2', $linhas);
        $this->assertContains('Tool certa: 100,0% (meta 90,0%)', $linhas);
        $this->assertContains('Parâmetros certos: 50,0%', $linhas);
        $this->assertContains('Resposta certa: 100,0%', $linhas);
        $this->assertContains('Caso inteiro certo: 50,0% (meta 85,0%)', $linhas);
        $this->assertContains('Gasto estimado: US$ 0.002000 (0.001000 por frase; 4 chamadas à API; 2,0 s por frase)', $linhas);
        $this->assertContains('Tokens: 200 de entrada sem cache, 2000 lidos do cache, 0 escritos no cache, 100 de saída; prompt do 1º passo ~1100 tokens', $linhas);
    }

    public function test_uso_soma_e_o_tamanho_do_primeiro_prompt_vem_do_primeiro_passo(): void
    {
        $soma = (new EvalUsage)->plus(new EvalUsage(apiCalls: 1, firstPrompt: 500))->plus(new EvalUsage(apiCalls: 1, firstPrompt: 0));

        $this->assertSame(2, $soma->apiCalls);
        $this->assertSame(500, $soma->firstPrompt);
    }
}
