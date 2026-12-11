<?php

namespace App\Domain\Services;

use App\Domain\Enums\ReportFormat;
use App\Domain\Reports\DebtReport;
use App\Domain\Reports\ReportCsv;
use App\Domain\Reports\ReportDocument;
use App\Domain\Reports\ReportFileName;
use App\Domain\Reports\ReportPdf;

/**
 * Transforma os dados de um relatório ({@see DebtReport}) no arquivo que o usuário recebe: PDF ou CSV, com o nome e a
 * legenda. Não busca dado nenhum (quem busca é o {@see ReportService}); o mesmo relatório gera os dois formatos, então
 * PDF e CSV nunca mostram números diferentes.
 *
 * Gerar o PDF custa tempo e memória (~2 s e ~150 MB no teto de linhas, F4-01): quem chama decide **quando**, e o bot o
 * faz depois da resposta do modelo, fora da conversa com a API.
 */
final class ReportFiles
{
    public function __construct(
        private readonly ReportPdf $pdf,
        private readonly ReportCsv $csv,
    ) {}

    public function make(DebtReport $report, ReportFormat $format): ReportDocument
    {
        return new ReportDocument(
            format: $format,
            filename: ReportFileName::for($report, $format->extension()),
            contents: match ($format) {
                ReportFormat::Pdf => $this->pdf->pdf($report),
                ReportFormat::Csv => $this->csv->csv($report),
            },
            caption: self::caption($report, $format),
        );
    }

    /** A legenda do arquivo no chat, em texto puro: `Relatório de Dívidas (PDF) · Fulano · 01/2027 a 12/2027`. */
    public static function caption(DebtReport $report, ReportFormat $format): string
    {
        $period = $report->periodLabel();

        return sprintf(
            '%s (%s) · %s · %s',
            DebtReport::TITLE,
            $format->label(),
            $report->memberName ?? 'todos os devedores',
            $period === 'todas' ? 'todas as competências' : $period,
        );
    }
}
