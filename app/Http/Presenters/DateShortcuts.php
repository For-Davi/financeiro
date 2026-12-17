<?php

namespace App\Http\Presenters;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Os atalhos de período da tela de lançamentos ("Este mês", "Mês passado"…), calculados aqui, no fuso do app, e não no
 * navegador (que pode estar em outro). Cada um é um intervalo de datas de compra, as duas pontas incluídas, em
 * `AAAA-MM-DD`.
 */
final class DateShortcuts
{
    /** @return list<array{label: string, from: string, to: string}> */
    public static function purchase(CarbonInterface $today): array
    {
        $today = CarbonImmutable::parse($today->toDateString());
        $lastMonth = $today->subMonthNoOverflow();

        return [
            self::range('Este mês', $today->startOfMonth(), $today->endOfMonth()),
            self::range('Mês passado', $lastMonth->startOfMonth(), $lastMonth->endOfMonth()),
            // 30 dias contando hoje.
            self::range('Últimos 30 dias', $today->subDays(29), $today),
            self::range('Este ano', $today->startOfYear(), $today->endOfYear()),
        ];
    }

    /** @return array{label: string, from: string, to: string} */
    private static function range(string $label, CarbonInterface $from, CarbonInterface $to): array
    {
        return ['label' => $label, 'from' => $from->toDateString(), 'to' => $to->toDateString()];
    }
}
