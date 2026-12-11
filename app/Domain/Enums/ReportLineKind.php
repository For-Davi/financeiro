<?php

namespace App\Domain\Enums;

/** O que uma linha do extrato é: dinheiro que o devedor passou a dever (lançamento) ou dinheiro que ele pagou (recebimento). */
enum ReportLineKind: string
{
    case Movement = 'movement';
    case Receipt = 'receipt';

    public function label(): string
    {
        return match ($this) {
            self::Movement => 'Lançamento',
            self::Receipt => 'Recebimento',
        };
    }
}
