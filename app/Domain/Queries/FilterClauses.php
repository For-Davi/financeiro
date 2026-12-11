<?php

namespace App\Domain\Queries;

use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Os pedaços de filtro que {@see MovementFilter} e {@see ReceiptFilter} repartem. Os nomes de coluna
 * vêm sempre do código (nunca do usuário) e o que o usuário digita vai por parâmetro (`?`).
 *
 * ⚠️ Valor é comparado com `CAST(? AS DECIMAL(15,2))`: comparar a coluna DECIMAL com um texto faria o
 * MySQL comparar como número de ponto flutuante, e o projeto não usa float para dinheiro.
 */
final class FilterClauses
{
    /** @throws InvalidArgumentException */
    public static function assertOrdered(?Period $periodFrom, ?Period $periodTo, ?CarbonInterface $dateFrom, ?CarbonInterface $dateTo, ?Money $min, ?Money $max): void
    {
        if ($periodFrom !== null && $periodTo !== null && $periodFrom->isAfter($periodTo)) {
            throw new InvalidArgumentException('A competência inicial vem depois da final.');
        }

        if ($dateFrom !== null && $dateTo !== null && $dateFrom->greaterThan($dateTo)) {
            throw new InvalidArgumentException('A data inicial vem depois da final.');
        }

        if ($min !== null && $max !== null && $min->compare($max) > 0) {
            throw new InvalidArgumentException('O valor mínimo é maior que o máximo.');
        }
    }

    public static function periodRange(Builder $query, ?Period $from, ?Period $to): void
    {
        if ($from !== null) {
            $query->where('period', '>=', $from->value());
        }

        if ($to !== null) {
            $query->where('period', '<=', $to->value());
        }
    }

    public static function dateRange(Builder $query, string $column, ?CarbonInterface $from, ?CarbonInterface $to): void
    {
        if ($from !== null) {
            $query->where($column, '>=', $from->format('Y-m-d'));
        }

        if ($to !== null) {
            $query->where($column, '<=', $to->format('Y-m-d'));
        }
    }

    public static function valueRange(Builder $query, ?Money $min, ?Money $max): void
    {
        if ($min !== null) {
            $query->whereRaw('value >= CAST(? AS DECIMAL(15,2))', [$min->amount()]);
        }

        if ($max !== null) {
            $query->whereRaw('value <= CAST(? AS DECIMAL(15,2))', [$max->amount()]);
        }
    }

    /**
     * "Contém", sem distinguir acento nem caixa (a collation do banco faz isso). `%`, `_` e `\` do que o
     * usuário escreveu valem como letras comuns.
     */
    public static function contains(Builder $query, string $column, ?string $text): void
    {
        $text = trim((string) $text);

        if ($text === '') {
            return;
        }

        $query->where($column, 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text).'%');
    }
}
