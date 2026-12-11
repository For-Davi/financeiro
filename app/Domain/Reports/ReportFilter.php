<?php

namespace App\Domain\Reports;

use App\Domain\Support\Period;

/**
 * O recorte de um relatório: um devedor (ou todos) e um intervalo de competências (`period`, nunca a data da compra),
 * inclusive nas duas pontas. Tudo nulo = todos os devedores e todas as competências.
 *
 * `originId` e `categoryId` só valem nos relatórios por origem e por categoria (recebimento não tem nenhum dos dois).
 */
final readonly class ReportFilter
{
    public function __construct(
        public ?int $memberId = null,
        public ?Period $from = null,
        public ?Period $to = null,
        public ?int $originId = null,
        public ?int $categoryId = null,
    ) {}
}
