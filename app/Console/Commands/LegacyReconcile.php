<?php

namespace App\Console\Commands;

use App\Domain\Enums\AuditSubject;
use App\Domain\Legacy\LegacyImportException;
use App\Domain\Legacy\LegacyReconciler;
use App\Domain\Legacy\LegacyReconcileResult;
use App\Domain\Legacy\ReconcileGroup;
use App\Domain\Legacy\ReconcileRows;
use App\Domain\Legacy\ReconcileTotals;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Confere se o banco novo fechou com o legado (contagem e soma por tabela, por membro/período e
 * linha a linha). Toda a lógica está em {@see LegacyReconciler}; aqui só ficam a saída e o código
 * de retorno (0 = fecha ao centavo, 1 = há diferença ou a conferência não pôde rodar).
 *
 * Por padrão o console mostra só contagens, "ok/DIFERE" e `tabela#id`: nunca somas nem nomes
 * (são dados reais). `--valores` mostra as somas e os nomes dos membros, para conferir contra o
 * painel antigo no seu próprio terminal.
 */
class LegacyReconcile extends Command
{
    protected $signature = 'legacy:reconcile
        {--valores : Mostra as somas em R$ e os nomes dos membros (dados reais: rode só no seu terminal)}';

    protected $description = 'Confere se o banco novo fechou com o legado: contagem e soma por tabela e por membro/período';

    public function handle(): int
    {
        $showValues = (bool) $this->option('valores');

        try {
            $result = (new LegacyReconciler(DB::connection('legacy'), DB::connection()))->reconcile();
        } catch (LegacyImportException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if (DB::table('audit_logs')->where('subject_type', '!=', AuditSubject::User->value)->exists()) {
            $this->components->warn(
                'audit_logs já tem registros: o bot ou o painel gravaram dados novos, então diferenças em relação ao legado são esperadas.'
            );
        }

        $this->tables($result, $showValues);
        $this->rows($result);
        $this->groups($result, $showValues);

        if ($result->matches()) {
            $this->components->info('Fecha ao centavo: nenhuma diferença entre o legado e o banco novo.');

            return self::SUCCESS;
        }

        $this->components->error(sprintf('%d diferença(s) entre o legado e o banco novo.', $result->differenceCount()));

        return self::FAILURE;
    }

    private function tables(LegacyReconcileResult $result, bool $showValues): void
    {
        $this->line('Por tabela');

        $headers = ['Tabela', 'Legado', 'Novo', 'Linhas', 'Soma'];

        if ($showValues) {
            array_push($headers, 'Soma legado', 'Soma novo');
        }

        $this->table($headers, array_map(
            fn (string $table, ReconcileTotals $t): array => [
                $table,
                $t->legacyCount,
                $t->targetCount,
                $t->countsMatch() ? 'ok' : 'DIFERE',
                $t->legacySum === null ? '—' : ($t->sumsMatch() ? 'ok' : 'DIFERE'),
                ...($showValues ? [$this->money($t->legacySum), $this->money($t->targetSum)] : []),
            ],
            array_keys($result->tables),
            $result->tables,
        ));
    }

    private function rows(LegacyReconcileResult $result): void
    {
        $differences = $result->rowsWithDifferences();

        if ($differences === []) {
            $this->components->info('Linha a linha: os mesmos IDs nos dois bancos e, em movements e receipts, os mesmos valores.');

            return;
        }

        $this->components->warn('Linha a linha: IDs ou valores que não batem.');

        foreach ($differences as $rows) {
            $this->describeRows($rows);
        }
    }

    private function describeRows(ReconcileRows $rows): void
    {
        $lists = [
            'só no legado (faltam no banco novo)' => $rows->missingInTarget,
            'só no banco novo' => $rows->extraInTarget,
            'valor diferente' => $rows->changedValue,
        ];

        foreach ($lists as $label => $ids) {
            if ($ids !== []) {
                $this->line(sprintf('  - %s, %s: %s', $rows->table, $label, $this->ids($rows->table, $ids)));
            }
        }
    }

    private function groups(LegacyReconcileResult $result, bool $showValues): void
    {
        $this->line('Por membro e período');

        $all = $result->groups;
        $differences = $result->groupsWithDifferences();

        $this->components->info(sprintf(
            '%d grupo(s) comparado(s) (movements %d, receipts %d); %d com diferença.',
            count($all),
            count(array_filter($all, fn (ReconcileGroup $g): bool => $g->table === 'movements')),
            count(array_filter($all, fn (ReconcileGroup $g): bool => $g->table === 'receipts')),
            count($differences),
        ));

        // Sem --valores só interessa o que não fecha; com --valores, o quadro inteiro para conferir no painel.
        $shown = $showValues ? $all : $differences;

        if ($shown === []) {
            return;
        }

        $names = $showValues ? DB::table('members')->pluck('name', 'id') : collect();

        $headers = ['Tabela', 'Membro', 'Período', 'Qtd legado', 'Qtd novo', 'Soma'];

        if ($showValues) {
            array_push($headers, 'Soma legado', 'Soma novo');
        }

        $this->table($headers, array_map(
            fn (ReconcileGroup $g): array => [
                $g->table,
                $g->memberId === null ? '(sem membro)' : '#'.$g->memberId.($names->has($g->memberId) ? ' '.$names[$g->memberId] : ''),
                $g->period,
                $g->totals->legacyCount,
                $g->totals->targetCount,
                $g->totals->sumsMatch() ? 'ok' : 'DIFERE',
                ...($showValues ? [$this->money($g->totals->legacySum), $this->money($g->totals->targetSum)] : []),
            ],
            $shown,
        ));
    }

    /** @param  list<int>  $ids */
    private function ids(string $table, array $ids): string
    {
        $shown = array_map(fn (int $id): string => "{$table}#{$id}", array_slice($ids, 0, 10));

        return implode(', ', $shown).(count($ids) > 10 ? ', …' : '');
    }

    /** Só para exibir (nunca para calcular): a soma é uma string decimal exata no resto do código. */
    private function money(?string $value): string
    {
        return $value === null ? '—' : 'R$ '.number_format((float) $value, 2, ',', '.');
    }
}
