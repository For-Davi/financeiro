<?php

namespace Tests\Feature\Backup\Concerns;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Apoio dos testes do backup (F4-04): uma pasta própria de cada teste (dentro de `storage/backups`, ignorada pelo git, que é
 * onde o comando aceita gravar) e um `mysqldump` falso que grava o arquivo pedido em `--result-file=` e devolve o código que o
 * teste mandar. O falso também guarda o que o processo recebeu (linha de comando e arquivo de opções) para o teste conferir.
 */
trait FakesMysqldump
{
    protected string $backupDir;

    /** @var list<string>|null a linha de comando do último mysqldump falso */
    protected ?array $dumpCommand = null;

    /** O conteúdo e as permissões do arquivo de opções, lidos **durante** a execução (depois ele já foi apagado). */
    protected ?string $optionsContent = null;

    protected ?int $optionsMode = null;

    /** O tempo limite (s) com que o último mysqldump falso foi chamado. */
    protected float|int|null $dumpTimeout = null;

    protected function setUpBackupDir(): void
    {
        $this->backupDir = storage_path('backups/testes-'.bin2hex(random_bytes(4)));
    }

    protected function tearDownBackupDir(): void
    {
        File::deleteDirectory($this->backupDir);
    }

    protected function validDump(): string
    {
        return "-- MySQL dump 10.13\nCREATE TABLE `members` (\n  `id` bigint unsigned NOT NULL\n);\nINSERT INTO `members` VALUES (1);\n-- Dump completed on 2026-12-11  3:00:00\n";
    }

    protected function fakeMysqldump(?string $content = null, int $exitCode = 0, string $stderr = ''): void
    {
        $content ??= $this->validDump();

        Process::fake(function (PendingProcess $process) use ($content, $exitCode, $stderr) {
            $this->dumpCommand = (array) $process->command;
            $this->dumpTimeout = $process->timeout;

            $options = $this->argument('--defaults-extra-file=');
            $this->optionsContent = $options !== null && is_file($options) ? (string) file_get_contents($options) : null;
            $this->optionsMode = $options !== null && is_file($options) ? fileperms($options) & 0777 : null;

            $result = $this->argument('--result-file=');

            if ($result !== null && $content !== '') {
                file_put_contents($result, $content);
            }

            return Process::result(output: '', errorOutput: $stderr, exitCode: $exitCode);
        });
    }

    /** O valor depois de `prefixo` na linha de comando do último mysqldump falso. */
    protected function argument(string $prefix): ?string
    {
        foreach ($this->dumpCommand ?? [] as $argument) {
            if (str_starts_with((string) $argument, $prefix)) {
                return substr((string) $argument, strlen($prefix));
            }
        }

        return null;
    }

    /** @return list<string> os nomes dos arquivos na pasta de backups (inclui os ocultos, como `.tmp-*`) */
    protected function backupFiles(): array
    {
        if (! is_dir($this->backupDir)) {
            return [];
        }

        return array_values(array_diff(scandir($this->backupDir) ?: [], ['.', '..']));
    }

    protected function gunzip(string $path): string
    {
        return (string) gzdecode((string) file_get_contents($path));
    }
}
