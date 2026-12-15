<?php

namespace App\Ai\Tools\Support;

use App\Domain\Enums\ReportFormat;
use App\Domain\Reports\DebtReport;
use App\Domain\Reports\ReportFileName;
use App\Domain\Services\ReportFiles;

/**
 * Um relatório que o modelo pediu e a tool já conferiu: os **dados** (lidos na hora do pedido) e o formato. O arquivo
 * ainda não existe; quem o gera e envia é o `ReportSender`, depois da resposta do modelo (o PDF custa ~2 s no teto de
 * linhas e não deve ficar dentro da conversa com a API). Como os dados já estão aqui, o arquivo mostra exatamente
 * os números que a tool contou ao modelo.
 */
final readonly class ReportRequest
{
    public function __construct(
        public DebtReport $report,
        public ReportFormat $format,
    ) {}

    /**
     * Dois pedidos que dariam o mesmo arquivo (mesmo recorte e formato de saída) viram um só: um PDF grande demais sai
     * em XLSX, então pedir os dois formatos dele gera uma planilha, não duas.
     */
    public function key(): string
    {
        return ReportFileName::for($this->report, ReportFiles::formatFor($this->report, $this->format)->extension());
    }
}
