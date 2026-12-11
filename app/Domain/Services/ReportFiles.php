<?php

namespace App\Domain\Services;

use App\Domain\Enums\ReportFormat;
use App\Domain\Enums\ReportType;
use App\Domain\Reports\DebtReport;
use App\Domain\Reports\ReportDocument;
use App\Domain\Reports\ReportFileName;
use App\Domain\Reports\ReportPdf;
use App\Domain\Reports\ReportXlsx;

/**
 * Transforma os dados de um relatório ({@see DebtReport}) no arquivo que o usuário recebe: PDF ou XLSX, com o nome e a
 * legenda. Não busca dado nenhum (quem busca é o {@see ReportService}); o mesmo relatório gera os dois formatos, então
 * PDF e planilha nunca mostram números diferentes.
 *
 * Gerar o PDF custa tempo e memória (~2 s e ~150 MB no teto de linhas, F4-01): quem chama decide **quando**, e o bot o
 * faz depois da resposta do modelo, fora da conversa com a API.
 */
final class ReportFiles
{
    public function __construct(
        private readonly ReportPdf $pdf,
        private readonly ReportXlsx $xlsx,
    ) {}

    public function make(DebtReport $report, ReportFormat $format): ReportDocument
    {
        return new ReportDocument(
            format: $format,
            filename: ReportFileName::for($report, $format->extension()),
            contents: match ($format) {
                ReportFormat::Pdf => $this->pdf->pdf($report),
                ReportFormat::Xlsx => $this->xlsx->xlsx($report),
            },
            caption: self::caption($report, $format),
        );
    }

    /**
     * A legenda do arquivo no chat, em texto puro: `Relatório de Dívidas (PDF) · Fulano · 01/2027 a 12/2027`.
     * Nos relatórios por origem e por categoria entram também a origem e a categoria (ou "todas as origens").
     */
    public static function caption(DebtReport $report, ReportFormat $format): string
    {
        $period = $report->periodLabel();

        $scope = [$report->memberName ?? 'todos os devedores'];

        if ($report->type === ReportType::Origin || $report->originName !== null) {
            $scope[] = $report->originName ?? 'todas as origens';
        }

        if ($report->type === ReportType::Category || $report->categoryName !== null) {
            $scope[] = $report->categoryName ?? 'todas as categorias';
        }

        $scope[] = $period === 'todas' ? 'todas as competências' : $period;

        return sprintf('%s (%s) · %s', $report->title(), $format->label(), implode(' · ', $scope));
    }
}
