<?php

namespace App\Domain\Backup;

use Carbon\CarbonImmutable;

/**
 * Um arquivo de backup do MySQL (`banco-AAAAMMDD-HHMMSS.sql.gz`, F4-04). A **data vem do nome**, não da data de modificação do
 * arquivo (copiar ou restaurar a pasta mudaria a segunda e bagunçaria a retenção). Arquivo que não segue o padrão não é backup
 * nosso: {@see fromPath()} devolve `null` e a retenção nunca encosta nele.
 */
final readonly class BackupFile
{
    private const PATTERN = '/^(?<database>.+)-(?<stamp>\d{8}-\d{6})\.sql\.gz$/';

    public function __construct(
        public string $path,
        public string $database,
        public CarbonImmutable $at,
        public int $size = 0,
    ) {}

    public static function nameFor(string $database, CarbonImmutable $at): string
    {
        return $database.'-'.$at->format('Ymd-His').'.sql.gz';
    }

    public static function fromPath(string $path): ?self
    {
        if (preg_match(self::PATTERN, basename($path), $match) !== 1) {
            return null;
        }

        $at = CarbonImmutable::createFromFormat('Ymd-His', $match['stamp']);

        // "99999999-999999" ou "20261340-..." viram uma data "corrigida" em vez de falhar: o nome tem de ser o de uma data real.
        if ($at === false || $at->format('Ymd-His') !== $match['stamp']) {
            return null;
        }

        return new self($path, $match['database'], $at, is_file($path) ? (int) filesize($path) : 0);
    }

    public function name(): string
    {
        return basename($this->path);
    }
}
