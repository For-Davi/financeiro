<?php

namespace App\Domain\Enums;

/**
 * Em que arquivo o relatório sai (PROJETO.md, 8.2: `generate_report`, `format` = pdf/csv).
 *
 *  - Pdf: o relatório desenhado, para ler e mandar a alguém.
 *  - Csv: as mesmas linhas, para abrir na planilha (separador `;`, UTF-8 com BOM, vírgula decimal: o Excel em português
 *    abre direto, sem assistente de importação).
 */
enum ReportFormat: string
{
    case Pdf = 'pdf';
    case Csv = 'csv';

    public function extension(): string
    {
        return $this->value;
    }

    public function mime(): string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Csv => 'text/csv',
        };
    }

    /** Para o modelo e para o usuário: "PDF", "CSV". */
    public function label(): string
    {
        return strtoupper($this->value);
    }
}
