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

    /** Como o usuário chama, para mensagens em português ("Tipo: cartão"). */
    public function label(): string
    {
        return match ($this) {
            self::Card => 'cartão',
            self::Bank => 'banco',
            self::Batch => 'lote',
            self::Other => 'outro',
        };
    }
}
