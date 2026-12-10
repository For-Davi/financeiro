<?php

namespace App\Domain\Support;

use Carbon\CarbonImmutable;

/**
 * Texto → data (sem hora). Aceita `dd/mm/aaaa` (também `d/m/aaaa`) e `AAAA-MM-DD`. Ano sempre
 * com 4 dígitos: "10/12/26" é recusado em vez de adivinhar o século. Data que não existe
 * (31/02, 29/02 de ano não bissexto) é recusada em vez de "transbordar" para o mês seguinte.
 *
 * Devolve `CarbonImmutable` à 00:00 no fuso padrão do PHP, que o Laravel ajusta para
 * `APP_TIMEZONE` (America/Sao_Paulo). Datas relativas ("hoje", "ontem") e dia/mês sem ano
 * ficam para o agente de IA e para o preview ("assumido"), não para este parser.
 */
final class DateParser
{
    /** @throws ParseException */
    public static function parse(string $input): CarbonImmutable
    {
        $text = trim($input);

        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $text, $m) === 1) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            throw self::invalid($input);
        }

        if ($year < 1 || ! checkdate($month, $day, $year)) {
            throw self::invalid($input);
        }

        return CarbonImmutable::create($year, $month, $day, 0, 0, 0);
    }

    public static function tryParse(?string $input): ?CarbonImmutable
    {
        if ($input === null) {
            return null;
        }

        try {
            return self::parse($input);
        } catch (ParseException) {
            return null;
        }
    }

    private static function invalid(string $input): ParseException
    {
        return new ParseException(sprintf(
            'Não entendi a data "%s". Use dia/mês/ano com 4 dígitos (10/12/2026) ou ano-mês-dia (2026-12-10).',
            ParseException::excerpt($input),
        ));
    }
}
