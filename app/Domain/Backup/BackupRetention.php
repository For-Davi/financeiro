<?php

namespace App\Domain\Backup;

/**
 * Quais backups apagar (F4-04). A regra, em duas partes que se somam:
 *
 *  1. ficam os **N mais recentes** (`keep_last`, padrão 14: duas semanas de um backup por dia);
 *  2. ficam também o **mais recente de cada mês**, dos M meses mais novos que têm backup (`keep_monthly`, padrão 6), para
 *     poder voltar a um mês fechado depois de a janela curta já ter passado.
 *
 * O mais recente nunca é apagado (`keep_last` vale no mínimo 1). Função pura: só decide, não toca em disco.
 */
final class BackupRetention
{
    /**
     * @param  list<BackupFile>  $files  os backups de **um** banco
     * @return list<BackupFile> os que podem ser apagados, do mais novo ao mais antigo
     */
    public static function toDelete(array $files, int $keepLast, int $keepMonthly): array
    {
        $sorted = $files;
        usort($sorted, fn (BackupFile $a, BackupFile $b): int => [$b->at->getTimestamp(), $b->path] <=> [$a->at->getTimestamp(), $a->path]);

        $keep = [];

        foreach (array_slice($sorted, 0, max(1, $keepLast)) as $file) {
            $keep[$file->path] = true;
        }

        $months = [];

        foreach ($sorted as $file) {
            $month = $file->at->format('Y-m');

            if (isset($months[$month])) {
                continue; // o mais recente deste mês já foi guardado
            }

            if (count($months) >= $keepMonthly) {
                break;
            }

            $months[$month] = true;
            $keep[$file->path] = true;
        }

        return array_values(array_filter($sorted, fn (BackupFile $file): bool => ! isset($keep[$file->path])));
    }
}
