<?php

namespace App\Console\Commands;

use App\Ai\Eval\EvalCase;
use App\Ai\Eval\EvalOutcome;
use App\Ai\Eval\EvalReport;
use App\Ai\Eval\EvalRunner;
use App\Ai\Eval\EvalSuite;
use App\Models\Member;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Avalia o agente de IA **de verdade** (PROJETO.md, F3-09): passa cada frase do {@see EvalSuite} pelo modelo configurado
 * (Haiku 5.5 por padrão), com as mesmas tools e o mesmo prompt do bot, e confere a tool escolhida, os parâmetros e a resposta.
 *
 * ⚠️ **Chama a API real e gasta dinheiro** (centavos por rodada). Por isso: pergunta antes (`--yes` pula), tem um teto de
 * gasto (`--max-cost`) e `--list` mostra as frases e o que se espera sem gastar nada.
 *
 * **Nunca toca no banco do bot.** Roda no banco de avaliação (`ai.eval.database`, o mesmo dos testes por padrão), com um
 * cenário fictício criado e desfeito a cada frase; se o nome do banco não terminar em `_test` ou `_eval`, recusa.
 * O gasto **não** vai para `llm_usage` (o relatório mostra o estimado); o gasto do dia do bot e o teto diário não mudam.
 *
 * Código de saída: 0 se as metas foram atingidas; 1 se não; 2 se não deu para avaliar (chave, banco, infraestrutura).
 */
class AiEval extends Command
{
    protected $signature = 'ai:eval
        {--case=* : só estes casos, por id (L01) ou grupo (lançar, receber, consultar, alterar, cadastro, nomes, segurança)}
        {--list : mostra as frases e o que se espera, sem chamar a IA}
        {--runs=1 : quantas vezes repetir cada frase (a IA varia de uma vez para outra)}
        {--model= : modelo desta avaliação (padrão: FINANCEIRO_AI_MODEL)}
        {--escalate= : repete só as frases que falharam neste modelo maior (ex.: claude-sonnet-5-5)}
        {--max-cost= : para quando o gasto estimado passar deste valor, em US$ (padrão: ai.eval.max_cost_usd)}
        {--fresh : recria o banco de avaliação (migrate:fresh) antes de começar}
        {--yes : não pergunta antes de gastar}';

    protected $description = 'Avalia o agente de IA com frases de exemplo, contra a API real (gasta centavos)';

    public function handle(EvalRunner $runner): int
    {
        $cases = EvalSuite::select(array_map('strval', (array) $this->option('case')));

        if ($cases === []) {
            $this->components->error('Nenhum caso combina com o filtro. Use --list para ver os ids e os grupos.');

            return self::INVALID;
        }

        if ($this->option('list')) {
            $this->listCases($cases);

            return self::SUCCESS;
        }

        $runs = max(1, (int) $this->option('runs'));
        $model = $this->stringOption('model');
        $escalate = $this->stringOption('escalate');
        $maxCost = $this->maxCost();

        if ($maxCost === null) {
            $this->components->error('--max-cost precisa ser um número positivo em US$ (ex.: 0.50).');

            return self::INVALID;
        }

        if (trim((string) config('ai.providers.anthropic.key')) === '') {
            $this->components->error('ANTHROPIC_API_KEY está vazia: sem a chave não dá para avaliar.');

            return self::INVALID;
        }

        $name = (string) config('financeiro.ai.eval.database');

        if (preg_match('/(_test|_eval)$/', $name) !== 1) {
            $this->components->error("O banco de avaliação \"{$name}\" não termina em _test nem _eval: por segurança, recuso. Ajuste FINANCEIRO_EVAL_DATABASE.");

            return self::INVALID;
        }

        $this->components->warn(sprintf(
            'Vai chamar a API REAL da Anthropic (%s) com %d frase(s) x %d rodada(s), no banco "%s" (não é o do bot). Teto de gasto estimado: US$ %s.',
            $model ?? (string) config('ai.providers.anthropic.models.text.default'),
            count($cases),
            $runs,
            $name,
            $maxCost,
        ));

        if (! $this->option('yes') && ! $this->confirm('Rodar a avaliação e gastar esse dinheiro?', false)) {
            $this->components->info('Cancelado. Nada foi chamado.');

            return self::SUCCESS;
        }

        $previous = $this->useEvaluationDatabase($name);

        try {
            if (! $this->prepareDatabase()) {
                return self::INVALID;
            }

            return $this->evaluate($runner, $cases, $runs, $model, $escalate, $maxCost);
        } finally {
            $this->restoreDatabase($previous);
        }
    }

    /**
     * @param  list<EvalCase>  $cases
     */
    private function evaluate(EvalRunner $runner, array $cases, int $runs, ?string $model, ?string $escalate, string $maxCost): int
    {
        $spent = '0.000000';
        $outcomes = [];
        $skipped = 0;
        $infra = 0;
        $stopped = null;

        foreach ($cases as $case) {
            for ($i = 1; $i <= $runs; $i++) {
                if ($stopped !== null) {
                    $skipped++;

                    continue;
                }

                $outcome = EvalOutcome::score($case, $runner->run($case, $model));
                $outcomes[] = $outcome;
                $spent = bcadd($spent, $outcome->run->usage->costUsd, 6);

                $this->printOutcome($outcome, $runs > 1 ? $i : null);

                $infra = $outcome->run->infrastructureFailure() ? $infra + 1 : 0;

                if ($infra >= 3) {
                    $stopped = 'a API falhou 3 vezes seguidas (chave, créditos, limite ou rede): parei para não gastar à toa';
                } elseif (bccomp($spent, $maxCost, 6) >= 0) {
                    $stopped = "o gasto estimado (US$ {$spent}) chegou ao teto de US$ {$maxCost}";
                }
            }
        }

        $this->newLine();

        if ($stopped !== null) {
            $this->components->warn("Avaliação interrompida: {$stopped}. {$skipped} execução(ões) não rodaram.");
        }

        $report = new EvalReport(
            $outcomes,
            (float) config('financeiro.ai.eval.target_tool'),
            (float) config('financeiro.ai.eval.target_case'),
            $skipped,
        );

        $this->components->twoColumnDetail('<fg=cyan>Resumo</>', $model ?? (string) config('ai.providers.anthropic.models.text.default'));

        foreach ($report->lines() as $line) {
            $this->line($line);
        }

        if ($escalate !== null) {
            $this->escalate($runner, $outcomes, $escalate, $maxCost, $spent);
        }

        if ($report->infrastructureFailures() !== [] && $outcomes !== [] && count($report->infrastructureFailures()) === count($outcomes)) {
            return self::INVALID;
        }

        return $report->targetsMet() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Repete, num modelo maior, só as frases que falharam, para ver o que o modelo maior conserta ("escalar só onde falhar").
     *
     * @param  list<EvalOutcome>  $outcomes
     */
    private function escalate(EvalRunner $runner, array $outcomes, string $model, string $maxCost, string $spent): void
    {
        $failedCases = [];

        foreach ($outcomes as $outcome) {
            if (! $outcome->passed()) {
                $failedCases[$outcome->case->id] = $outcome->case;
            }
        }

        $this->newLine();
        $this->components->twoColumnDetail('<fg=cyan>Escalada</>', $model);

        if ($failedCases === []) {
            $this->line('Nenhuma frase falhou: não há o que escalar.');

            return;
        }

        $fixed = 0;

        foreach ($failedCases as $case) {
            if (bccomp($spent, $maxCost, 6) >= 0) {
                $this->components->warn('Escalada interrompida: o gasto estimado chegou ao teto.');

                break;
            }

            $outcome = EvalOutcome::score($case, $runner->run($case, $model));
            $spent = bcadd($spent, $outcome->run->usage->costUsd, 6);
            $fixed += $outcome->passed() ? 1 : 0;

            $this->printOutcome($outcome);
        }

        $this->line(sprintf('O modelo maior acertou %d das %d frases que o menor errou (gasto total estimado: US$ %s).', $fixed, count($failedCases), $spent));
    }

    private function printOutcome(EvalOutcome $outcome, ?int $run = null): void
    {
        $case = $outcome->case;
        $usage = $outcome->run->usage;

        $this->line(sprintf(
            '%s <options=bold>%s</> [%s%s] %s <fg=gray>(%d chamada(s), US$ %s, %s s)</>',
            $outcome->passed() ? '<fg=green>✓</>' : '<fg=red>✗</>',
            $case->id,
            $case->group,
            $run === null ? '' : ", rodada {$run}",
            $case->phrase,
            $usage->apiCalls,
            $usage->costUsd,
            number_format($outcome->run->seconds, 1, ',', '.'),
        ));

        foreach ($outcome->failures() as $failure) {
            $this->line("    <fg=red>falhou [{$failure['kind']}]</> esperava: {$failure['reason']}");
        }

        if (! $outcome->passed() || $this->output->isVerbose()) {
            $calls = array_map(fn ($c): string => $c->name.'('.mb_substr((string) json_encode($c->arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 300).')', $outcome->run->calls);

            $this->line('    <fg=gray>tools: '.($calls === [] ? '(nenhuma)' : implode('; ', $calls)).'</>');
            $this->line('    <fg=gray>resposta: '.mb_substr(str_replace("\n", ' / ', $outcome->run->text), 0, 400).'</>');

            if ($outcome->run->error !== null) {
                $this->line("    <fg=yellow>erro do agente: {$outcome->run->error}</>");
            }
        }
    }

    /** @param  list<EvalCase>  $cases */
    private function listCases(array $cases): void
    {
        foreach ($cases as $case) {
            $this->line(sprintf('<options=bold>%s</> [%s]%s %s', $case->id, $case->group, $case->critical ? ' <fg=red>(crítico)</>' : '', $case->phrase));

            if ($case->source !== '') {
                $this->line("    <fg=gray>origem: {$case->source}</>");
            }

            foreach ($case->checks as $check) {
                $this->line("    [{$check->kind}] {$check->label}");
            }

            if ($case->note !== '') {
                $this->line("    <fg=gray>nota: {$case->note}</>");
            }
        }

        $this->newLine();
        $this->line(sprintf('%d caso(s). Nada foi chamado.', count($cases)));
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** O teto de gasto em US$ como texto com 6 casas, ou `null` se o valor não presta. */
    private function maxCost(): ?string
    {
        $raw = $this->stringOption('max-cost') ?? (string) config('financeiro.ai.eval.max_cost_usd');
        $raw = str_replace(',', '.', trim($raw));

        if (preg_match('/^\d+(\.\d+)?$/', $raw) !== 1 || bccomp($raw, '0', 6) <= 0) {
            return null;
        }

        return bcadd($raw, '0', 6);
    }

    /**
     * Aponta a conexão padrão para o banco de avaliação.
     *
     * @return string|null o banco que estava em uso, para {@see self::restoreDatabase()}; `null` se já era o de avaliação
     */
    private function useEvaluationDatabase(string $name): ?string
    {
        $connection = (string) config('database.default');
        $current = (string) config("database.connections.{$connection}.database");

        if ($current === $name) {
            return null;
        }

        config(["database.connections.{$connection}.database" => $name]);
        DB::purge($connection);

        return $current;
    }

    private function restoreDatabase(?string $previous): void
    {
        if ($previous === null) {
            return;
        }

        $connection = (string) config('database.default');

        config(["database.connections.{$connection}.database" => $previous]);
        DB::purge($connection);
    }

    /** Põe o esquema em dia e confere que o banco de avaliação está vazio. */
    private function prepareDatabase(): bool
    {
        try {
            $this->callSilent($this->option('fresh') ? 'migrate:fresh' : 'migrate', ['--force' => true]);

            if (Member::query()->exists()) {
                $this->components->error('O banco de avaliação tem dados (sobra de outra coisa). Rode de novo com --fresh para recriá-lo.');

                return false;
            }
        } catch (Throwable $e) {
            $this->components->error('Não consegui preparar o banco de avaliação: '.$e->getMessage());

            return false;
        }

        return true;
    }
}
