<?php

namespace App\Domain\Reports;

use App\Domain\Enums\ReportType;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Desenha um {@see DebtReport} de qualquer tipo ({@see ReportType}): HTML por uma view de `resources/views/reports`, PDF
 * pelo dompdf. Não busca dado nenhum.
 *
 * Segurança: tudo o que vem do banco (nome, descrição) passa pelo escape do Blade; o dompdf roda com PHP embutido e
 * recursos remotos DESLIGADOS, então um texto como `<img src="http://...">` numa descrição nunca vira requisição.
 */
final class ReportPdf
{
    /**
     * Opções do dompdf. A fonte DejaVu Sans já vem com ele e tem acentos e "R$"; o *subsetting* embute só os glifos usados
     * (o PDF cai de ~880 KB para ~30 KB); PHP embutido e recursos remotos ficam DESLIGADOS (texto de usuário nunca vira requisição).
     */
    public const OPTIONS = [
        'defaultFont' => 'DejaVu Sans',
        'isRemoteEnabled' => false,
        'isPhpEnabled' => false,
        'isFontSubsettingEnabled' => true,
    ];

    /** Mais que isso sem um espaço, o dompdf não quebra a linha e a tabela corta o texto: a view insere um espaço a cada tantos. */
    public const MAX_WORD = 24;

    public function html(DebtReport $report): string
    {
        return view($this->view($report->type), [
            'report' => $report,
            'groups' => ReportLayouts::groups($report),
            'lines' => $report->type === ReportType::Statement ? ReportLayouts::statement($report) : [],
            'breakable' => fn (?string $text): string => self::breakable($text),
        ])->render();
    }

    /** A view de cada tipo; todas estendem `reports.layout` (CSS, cabeçalho, rodapé e o aviso de "nenhum registro"). */
    private function view(ReportType $type): string
    {
        return match ($type) {
            ReportType::Debts => 'reports.debts',
            ReportType::Origin, ReportType::Category => 'reports.grouped',
            ReportType::Statement => 'reports.statement',
            ReportType::Balance => 'reports.balance',
        };
    }

    /**
     * Dá onde quebrar a palavras enormes (um código, um endereço, 200 letras coladas) para o PDF mostrar o texto inteiro em
     * vez de cortá-lo. Só mexe em quem passa de {@see self::MAX_WORD} caracteres seguidos sem espaço; o resto fica como está.
     */
    public static function breakable(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        return (string) preg_replace('/(\S{'.self::MAX_WORD.'})(?=\S)/u', '$1 ', $text);
    }

    /** @return string os bytes do PDF (começa com `%PDF`) */
    public function pdf(DebtReport $report): string
    {
        return Pdf::setOption(self::OPTIONS)->loadHTML($this->html($report))->setPaper('a4')->output();
    }

    /** Nome do arquivo para o `sendDocument`: `relatorio-de-dividas-fulano-2027-01-a-2027-12.pdf`. */
    public function filename(DebtReport $report): string
    {
        return ReportFileName::for($report, 'pdf');
    }
}
