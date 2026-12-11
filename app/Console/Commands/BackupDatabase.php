<?php

namespace App\Console\Commands;

use App\Domain\Backup\BackupFailedException;
use App\Domain\Backup\DatabaseBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Backup do MySQL do bot (PROJETO.md, F4-04): grava `banco-AAAAMMDD-HHMMSS.sql.gz` na pasta de backups e, **só depois de o novo
 * dar certo**, apaga os antigos pela regra de retenção (os N mais recentes e o último de cada um dos M meses mais novos).
 * Roda todo dia pelo agendador (`routes/console.php`). A lógica está em {@see DatabaseBackup}; aqui ficam as opções, a saída
 * e o código de retorno.
 *
 * Falhou: código de saída 1, uma linha de erro na tela e `backup.falhou` no log (nunca a senha). Os backups que já existem
 * ficam como estão.
 */
class BackupDatabase extends Command
{
    protected $signature = 'db:backup
        {--dir= : Pasta dos backups, caminho absoluto (padrão: FINANCEIRO_BACKUP_DIR)}
        {--keep-last= : Quantos backups mais recentes guardar (padrão: FINANCEIRO_BACKUP_KEEP_LAST)}
        {--keep-monthly= : Quantos meses guardam o último backup deles (padrão: FINANCEIRO_BACKUP_KEEP_MONTHLY)}
        {--no-prune : Não apaga os backups antigos}';

    protected $description = 'Faz o backup do MySQL (mysqldump comprimido) e apaga os antigos pela regra de retenção';

    public function handle(DatabaseBackup $backup): int
    {
        $dir = (string) ($this->option('dir') ?: config('financeiro.backup.dir'));
        $keepLast = $this->number('keep-last', (int) config('financeiro.backup.keep_last'), 1);
        $keepMonthly = $this->number('keep-monthly', (int) config('financeiro.backup.keep_monthly'), 0);

        if ($keepLast === null || $keepMonthly === null) {
            return self::FAILURE;
        }

        try {
            $file = $backup->run($dir);

            $this->components->info(sprintf('Backup gravado: %s (%s).', $file->name(), $this->size($file->size)));

            if ($this->option('no-prune')) {
                return self::SUCCESS;
            }

            $deleted = $backup->prune($dir, $keepLast, $keepMonthly);

            $this->components->info($deleted === []
                ? 'Nenhum backup antigo para apagar.'
                : sprintf('%d backup(s) antigo(s) apagado(s): %s.', count($deleted), implode(', ', array_map(fn ($f): string => $f->name(), $deleted))));
        } catch (BackupFailedException $e) {
            Log::error('backup.falhou', ['motivo' => $e->getMessage()]);
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            report($e);
            $this->components->error('O backup falhou por um erro inesperado (veja o log).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** O valor da opção (ou o padrão) como inteiro ≥ `$min`; avisa e devolve `null` se não for. */
    private function number(string $option, int $default, int $min): ?int
    {
        $value = $this->option($option);

        if ($value === null || $value === '') {
            $value = (string) $default;
        }

        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < $min) {
            $this->components->error("--{$option} precisa ser um número inteiro de {$min} em diante.");

            return null;
        }

        return (int) $value;
    }

    private function size(int $bytes): string
    {
        return $bytes < 1024 * 1024
            ? number_format($bytes / 1024, 1, ',', '.').' KB'
            : number_format($bytes / 1024 / 1024, 1, ',', '.').' MB';
    }
}
