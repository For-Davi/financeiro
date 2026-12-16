<?php

namespace App\Console\Commands;

use App\Domain\Legacy\LegacyImporter;
use App\Domain\Legacy\LegacyImportException;
use App\Domain\Legacy\LegacyImportResult;
use App\Domain\Legacy\LegacySuspect;
use App\Domain\Legacy\LegacySuspectReport;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Importa o dump do legado (conexão "legacy") para o banco novo, preservando IDs.
 * Toda a lógica está em {@see LegacyImporter}; aqui só ficam a confirmação do --fresh,
 * a saída no console (só IDs e contagens) e a gravação do relatório de suspeitos
 * ({@see LegacySuspectReport}), que é o único lugar onde aparecem dados reais.
 */
class LegacyImport extends Command
{
    protected $signature = 'legacy:import
        {--dry-run : Executa tudo dentro de uma transação e desfaz no fim (nada é gravado no banco)}
        {--fresh : Apaga as 5 tabelas de domínio do banco novo antes de importar}
        {--force : Dispensa a confirmação do --fresh (uso sem interação)}
        {--report= : Arquivo do relatório de suspeitos (padrão: storage/backups/legacy-suspeitos-AAAAMMDD-HHMMSS.md)}';

    protected $description = 'Importa members, categories, origins, movements e receipts do banco legado preservando IDs';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $fresh = (bool) $this->option('fresh');
        $reportPath = $this->option('report');

        // Falha antes de importar: não deixa a importação acontecer para só então descobrir que o relatório não cabe.
        if (is_string($reportPath) && file_exists($reportPath)) {
            $this->components->error("O arquivo do relatório já existe: {$reportPath}. Escolha outro caminho ou apague-o.");

            return self::FAILURE;
        }

        // No dry-run nada é gravado, então não há o que confirmar.
        if ($fresh && ! $dryRun && ! $this->confirmFresh()) {
            return self::FAILURE;
        }

        $legacy = DB::connection('legacy');
        $importer = new LegacyImporter($legacy, DB::connection());

        try {
            $result = $importer->import(dryRun: $dryRun, fresh: $fresh);
        } catch (LegacyImportException $e) {
            $this->components->error($e->getMessage());

            foreach ($e->problems as $problem) {
                $this->line("  - {$problem}");
            }

            return self::FAILURE;
        }

        $this->report($result);
        $this->writeSuspectReport($result, $legacy, is_string($reportPath) ? $reportPath : null);

        if (! $result->dryRun) {
            $this->components->info('Importação concluída.');
            $this->line('Próximos passos: acertar o AUTO_INCREMENT (F1-09) e conferir com legacy:reconcile (F1-08).');
            $this->line('Parcelas sem group_id: veja legacy:regroup --dry-run.');
        }

        return self::SUCCESS;
    }

    private function confirmFresh(): bool
    {
        if ($this->option('force')) {
            return true;
        }

        if (! $this->input->isInteractive()) {
            $this->components->error('--fresh sem interação exige --force.');

            return false;
        }

        $confirmed = $this->confirm(sprintf(
            '--fresh vai APAGAR members, categories, origins, movements e receipts do banco "%s" antes de importar. Continuar?',
            DB::connection()->getDatabaseName(),
        ), false);

        if (! $confirmed) {
            $this->components->warn('Cancelado: nada foi apagado nem importado.');
        }

        return $confirmed;
    }

    /** Resumo no console: só contagens e `tabela#id`, nunca nome, descrição ou valor. */
    private function report(LegacyImportResult $result): void
    {
        $this->table(
            ['Tabela', 'Lidas', 'Importadas'],
            array_map(
                fn (string $table, array $stat): array => [$table, $stat['read'], $stat['imported']],
                array_keys($result->tables),
                $result->tables,
            ),
        );

        if ($result->suspects === []) {
            $this->components->info('Nenhum dado suspeito.');
        } else {
            $this->components->warn(sprintf('%d dado(s) suspeito(s) importado(s) para revisão:', count($result->suspects)));
            $this->table(
                ['Tipo', 'Qtd', 'Registros (até 10)'],
                array_map(
                    fn (array $group): array => [
                        $group[0]->type->label(),
                        count($group),
                        $this->ids($group),
                    ],
                    array_values($result->suspectsByType()),
                ),
            );
        }

        if ($result->dryRun) {
            $this->components->warn('DRY-RUN: nada foi gravado no banco (a transação foi desfeita).');
        }
    }

    /**
     * Grava o relatório de suspeitos (com contexto real) em arquivo. A importação já aconteceu,
     * então uma falha aqui é só um aviso: não vira erro do comando.
     */
    private function writeSuspectReport(LegacyImportResult $result, Connection $legacy, ?string $path): void
    {
        if ($result->suspects === []) {
            return;
        }

        $now = now();
        $path ??= rtrim((string) config('financeiro.legacy.report_dir'), '/')
            .'/legacy-suspeitos-'.$now->format('Ymd-His').'.md';

        try {
            (new LegacySuspectReport($legacy))->write($result, $path, $now);
        } catch (Throwable $e) {
            // Aviso do PHP (pasta inválida, sem permissão) também chega aqui: o Laravel o converte em ErrorException.
            $this->components->warn("Não consegui gravar o relatório de suspeitos: {$e->getMessage()}");

            return;
        }

        $this->components->info("Relatório de suspeitos gravado em: {$path}");
        $this->line('Ele contém dados reais (nomes, valores, descrições): fica fora do git; não o compartilhe.');
    }

    /** @param  list<LegacySuspect>  $group */
    private function ids(array $group): string
    {
        $shown = array_map(fn (LegacySuspect $s): string => "{$s->table}#{$s->id}", array_slice($group, 0, 10));

        return implode(', ', $shown).(count($group) > 10 ? ', …' : '');
    }
}
