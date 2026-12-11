<?php

namespace App\Ai\Tools\Support;

use App\Domain\Queries\MovementFilter;
use App\Domain\Queries\ReceiptFilter;

/**
 * Os argumentos da tool já viraram um filtro de domínio, mais a lista, em português, do que foi aplicado
 * (`devedor: Ana (#3)`, `competência de 01/2027 a 02/2027`…). A lista volta ao modelo em `filtros`, para ele
 * ver **o que de fato foi consultado** (nome resolvido, intervalo) e não responder por outro recorte.
 */
final readonly class ParsedFilter
{
    /** @param  list<string>  $applied */
    public function __construct(
        public MovementFilter|ReceiptFilter $filter,
        public array $applied,
    ) {}
}
