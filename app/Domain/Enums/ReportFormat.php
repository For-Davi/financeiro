<?php

namespace App\Domain\Enums;

/** Os formatos em que um relatório pode ser entregue: PDF (para ler e mandar a alguém) ou XLSX (planilha, para abrir no Excel). */
enum ReportFormat: string
{
    case Pdf = 'pdf';
    case Xlsx = 'xlsx';

    /** A extensão do arquivo, sem o ponto. */
    public function extension(): string
    {
        return $this->value;
    }

    public function mime(): string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };
    }

    /** O nome em maiúsculas, como aparece na legenda do arquivo: `PDF`, `XLSX`. */
    public function label(): string
    {
        return strtoupper($this->value);
    }
}
