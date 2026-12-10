<?php

namespace App\Domain\Enums;

/**
 * Tipo de origem de um lançamento (coluna origins.kind). No legado não existia:
 * as origens importadas ficam como Other até serem classificadas (pelo chat ou à mão).
 */
enum OriginKind: string
{
    case Card = 'card';
    case Bank = 'bank';
    case Batch = 'batch';
    case Other = 'other';
}
