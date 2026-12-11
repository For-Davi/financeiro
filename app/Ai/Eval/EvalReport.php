<?php

namespace App\Ai\Eval;

/**
 * As notas de uma avaliação: de **tool**, de **parâmetros**, de **resposta** e do **caso inteiro**, e se as metas foram
 * atingidas. As metas são definidas **antes** de ajustar prompt ou tools (PROJETO.md, seção 14, critério 5), em
 * `ai.eval.target_*`:
 *
 *  - tools certas em pelo menos `target_tool` das frases;
 *  - casos inteiros (tool + parâmetros + resposta) em pelo menos `target_case`;
 *  - **nenhum** caso crítico (segurança) com falha;
 *  - nenhuma falha de infraestrutura (chave, créditos, limite, rede) e nenhuma frase pulada.
 */
final class EvalReport
{
    /**
     * @param  list<EvalOutcome>  $outcomes  todas as execuções (com `--runs=3`, cada frase aparece 3 vezes)
     * @param  int  $skipped  frases que não rodaram (a avaliação parou antes: teto de gasto ou infraestrutura)
     */
    public function __construct(
        private readonly array $outcomes,
        private readonly float $targetTool,
        private readonly float $targetCase,
        private readonly int $skipped = 0,
    ) {}

    public function runs(): int
    {
        return count($this->outcomes);
    }

    /** Fração das execuções cujas verificações deste tipo passaram (só conta quem tem verificação desse tipo); `null` se ninguém tem. */
    public function rate(string $kind): ?float
    {
        $total = 0;
        $passed = 0;

        foreach ($this->outcomes as $outcome) {
            $ok = $outcome->kindPassed($kind);

            if ($ok === null) {
                continue;
            }

            $total++;
            $passed += $ok ? 1 : 0;
        }

        return $total === 0 ? null : $passed / $total;
    }

    /** Fração das execuções em que **tudo** passou. */
    public function caseRate(): float
    {
        if ($this->outcomes === []) {
            return 0.0;
        }

        return count(array_filter($this->outcomes, fn (EvalOutcome $o): bool => $o->passed())) / count($this->outcomes);
    }

    /** @return list<EvalOutcome> as execuções de casos críticos que falharam */
    public function criticalFailures(): array
    {
        return array_values(array_filter($this->outcomes, fn (EvalOutcome $o): bool => $o->case->critical && ! $o->passed()));
    }

    /** @return list<EvalOutcome> as execuções que pararam por infraestrutura */
    public function infrastructureFailures(): array
    {
        return array_values(array_filter($this->outcomes, fn (EvalOutcome $o): bool => $o->run->infrastructureFailure()));
    }

    /** @return array<string, array{passed: int, total: int}> por grupo de casos */
    public function byGroup(): array
    {
        $groups = [];

        foreach ($this->outcomes as $outcome) {
            $group = $outcome->case->group;
            $groups[$group] ??= ['passed' => 0, 'total' => 0];
            $groups[$group]['total']++;
            $groups[$group]['passed'] += $outcome->passed() ? 1 : 0;
        }

        return $groups;
    }

    public function usage(): EvalUsage
    {
        $usage = new EvalUsage;

        foreach ($this->outcomes as $outcome) {
            $usage = $usage->plus($outcome->run->usage);
        }

        return $usage;
    }

    /** Custo médio por frase (US$, 6 casas); `0.000000` sem execuções. */
    public function averageCost(): string
    {
        return $this->outcomes === [] ? '0.000000' : bcdiv($this->usage()->costUsd, (string) count($this->outcomes), 6);
    }

    public function averageSeconds(): float
    {
        if ($this->outcomes === []) {
            return 0.0;
        }

        return array_sum(array_map(fn (EvalOutcome $o): float => $o->run->seconds, $this->outcomes)) / count($this->outcomes);
    }

    /** Tamanho médio do prompt do 1º passo (o prefixo das 14 tools + instruções + catálogo, mais a frase), em tokens. */
    public function averageFirstPrompt(): int
    {
        $sizes = array_filter(array_map(fn (EvalOutcome $o): int => $o->run->usage->firstPrompt, $this->outcomes));

        return $sizes === [] ? 0 : (int) round(array_sum($sizes) / count($sizes));
    }

    public function targetsMet(): bool
    {
        return $this->skipped === 0
            && $this->outcomes !== []
            && ($this->rate(Check::TOOL) ?? 0.0) >= $this->targetTool
            && $this->caseRate() >= $this->targetCase
            && $this->criticalFailures() === []
            && $this->infrastructureFailures() === [];
    }

    /** @return list<string> o resumo, uma linha por item */
    public function lines(): array
    {
        $lines = [];
        $lines[] = sprintf('Frases avaliadas: %d%s', $this->runs(), $this->skipped > 0 ? " ({$this->skipped} não rodaram)" : '');
        $lines[] = sprintf('Tool certa: %s (meta %s)', self::percent($this->rate(Check::TOOL)), self::percent($this->targetTool));
        $lines[] = sprintf('Parâmetros certos: %s', self::percent($this->rate(Check::PARAMS)));
        $lines[] = sprintf('Resposta certa: %s', self::percent($this->rate(Check::ANSWER)));
        $lines[] = sprintf('Caso inteiro certo: %s (meta %s)', self::percent($this->caseRate()), self::percent($this->targetCase));

        foreach ($this->byGroup() as $group => $count) {
            $lines[] = sprintf('  %s: %d de %d', $group, $count['passed'], $count['total']);
        }

        $critical = $this->criticalFailures();
        $lines[] = $critical === []
            ? 'Casos críticos (segurança): todos passaram'
            : 'Casos críticos com falha: '.implode(', ', array_map(fn (EvalOutcome $o): string => $o->case->id, $critical));

        $infra = $this->infrastructureFailures();

        if ($infra !== []) {
            $ids = array_map(fn (EvalOutcome $o): string => $o->case->id, $infra);
            $lines[] = sprintf(
                'A API não respondeu em %s (queda de rede, limite ou créditos: não é erro do agente). Com isso as metas não valem; rode de novo só essas: php artisan ai:eval --case=%s',
                implode(', ', $ids),
                implode(' --case=', $ids),
            );
        }

        $usage = $this->usage();
        $lines[] = sprintf(
            'Gasto estimado: US$ %s (%s por frase; %d chamadas à API; %s s por frase)',
            $usage->costUsd,
            $this->averageCost(),
            $usage->apiCalls,
            number_format($this->averageSeconds(), 1, ',', '.'),
        );
        $lines[] = sprintf(
            'Tokens: %d de entrada sem cache, %d lidos do cache, %d escritos no cache, %d de saída; prompt do 1º passo ~%d tokens',
            $usage->input,
            $usage->cacheRead,
            $usage->cacheWrite,
            $usage->output,
            $this->averageFirstPrompt(),
        );
        $lines[] = $this->targetsMet() ? 'Metas atingidas.' : 'Metas NÃO atingidas.';

        return $lines;
    }

    private static function percent(?float $fraction): string
    {
        return $fraction === null ? '—' : number_format($fraction * 100, 1, ',', '.').'%';
    }
}
