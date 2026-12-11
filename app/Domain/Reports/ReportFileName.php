<?php

namespace App\Domain\Reports;

/**
 * O nome do arquivo de um relatório, igual para o PDF e para a planilha (muda só a extensão):
 * `relatorio-de-dividas-fulano-2027-01-a-2027-12.pdf`. Só letras minúsculas, números e hífens (o nome do devedor, da
 * origem e da categoria passam por `slug()`), então nada vindo do banco vira caminho ou caractere estranho no nome do arquivo.
 */
final class ReportFileName
{
    private function __construct() {}

    public static function for(DebtReport $report, string $extension): string
    {
        $parts = [$report->type->fileSlug()];

        foreach ([$report->memberName, $report->originName, $report->categoryName] as $name) {
            if ($name !== null) {
                $parts[] = str($name)->slug()->toString();
            }
        }

        if ($report->from !== null || $report->to !== null) {
            $parts[] = $report->from !== null && $report->to !== null
                ? ($report->from->equals($report->to) ? $report->from->value() : $report->from->value().'-a-'.$report->to->value())
                : ($report->from !== null ? 'a-partir-de-'.$report->from->value() : 'ate-'.$report->to?->value());
        }

        return implode('-', array_filter($parts, static fn (string $p): bool => $p !== '')).'.'.$extension;
    }
}
