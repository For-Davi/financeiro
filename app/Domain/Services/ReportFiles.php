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
 * Gerar o PDF custa tempo e memória (no limite de linhas, até ~10 s e ~400 MB no extrato, F6-09): quem chama decide
 * **quando**, e o bot o faz depois da resposta do modelo, fora da conversa com a API.
 */
final class ReportFiles
{
    public function __construct(
        private readonly ReportPdf $pdf,
        private readonly ReportXlsx $xlsx,
    ) {}

    /** O arquivo sai no formato pedido, menos o PDF grande demais, que sai em XLSX com o motivo na legenda. */
    public function make(DebtReport $report, ReportFormat $format): ReportDocument
    {
        $actual = self::formatFor($report, $format);
        $caption = self::caption($report, $actual);

        return new ReportDocument(
            format: $actual,
            filename: ReportFileName::for($report, $actual->extension()),
            contents: match ($actual) {
                ReportFormat::Pdf => $this->pdf->pdf($report),
                ReportFormat::Xlsx => $this->xlsx->xlsx($report),
            },
            caption: $actual === $format ? $caption : $caption."\n".self::limitNotice(),
        );
    }

    /**
     * Um PDF com estas quantidades é desenhado? O limite (`financeiro.reports.max_rows`) conta só as linhas que o tipo
     * mostra, e o saldo geral não mostra nenhuma: ele é sempre pequeno. O XLSX não tem limite.
     */
    public static function fitsInPdf(ReportType $type, int $movements, int $receipts): bool
    {
        return $type === ReportType::Balance
            || $movements + ($type->hasReceipts() ? $receipts : 0) <= (int) config('financeiro.reports.max_rows');
    }

    /** O formato que de fato sai quando se pede `$wanted`. */
    public static function formatFor(DebtReport $report, ReportFormat $wanted): ReportFormat
    {
        $totals = $report->totals;

        return self::fitsInPdf($report->type, $totals->movementCount, $totals->receiptCount) ? $wanted : ReportFormat::Xlsx;
    }

    /** O aviso de que o pedido de PDF virou planilha. */
    public static function limitNotice(): string
    {
        return sprintf(
            'O PDF vai até %s linhas e esse recorte passa disso, então o arquivo é em XLSX (planilha do Excel), que não tem limite.',
            number_format((int) config('financeiro.reports.max_rows'), 0, ',', '.'),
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
