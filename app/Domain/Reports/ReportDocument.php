<?php

namespace App\Domain\Reports;

use App\Domain\Enums\ReportFormat;
use App\Domain\Services\ReportFiles;

/**
 * Um relatório já pronto para sair: os bytes do arquivo, o nome e a legenda. É o que o bot entrega ao Telegram
 * (`sendDocument`); quem o monta é o {@see ReportFiles}.
 */
final readonly class ReportDocument
{
    public function __construct(
        public ReportFormat $format,
        public string $filename,
        public string $contents,
        public string $caption,
    ) {}

    public function size(): int
    {
        return strlen($this->contents);
    }
}
