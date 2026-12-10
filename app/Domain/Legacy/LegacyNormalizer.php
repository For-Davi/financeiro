<?php

namespace App\Domain\Legacy;

/**
 * Normalização dos formatos do legado (PROJETO.md, seção 10, passo 4). Funções puras: devolvem
 * o valor normalizado ou `null`/`false` quando o texto não é interpretável, e quem chama decide
 * se isso é suspeito ou bloqueante. Os parsers de entrada do usuário (F2-01) são outra coisa.
 */
final class LegacyNormalizer
{
    /**
     * Aceita `YYYY-MM` e o antigo `MM/YYYY` (também com mês de 1 dígito) e devolve `YYYY-MM`.
     * `null` se não for um mês válido (1–12). Não julga o ano: `0269-02` passa (é "suspeito").
     */
    public static function period(mixed $raw): ?string
    {
        $text = trim((string) $raw);

        if (preg_match('/^(\d{4})-(\d{1,2})$/', $text, $m) === 1) {
            [$year, $month] = [$m[1], (int) $m[2]];
        } elseif (preg_match('/^(\d{1,2})\/(\d{4})$/', $text, $m) === 1) {
            [$year, $month] = [$m[2], (int) $m[1]];
        } else {
            return null;
        }

        return ($month >= 1 && $month <= 12) ? sprintf('%s-%02d', $year, $month) : null;
    }

    /**
     * Aceita `AAAA-MM-DD` (com ou sem hora) e o antigo `d/m/Y`.
     * Devolve `Y-m-d`, `null` se estiver ausente/em branco, ou `false` se for ilegível
     * (inclui `0000-00-00` e datas inexistentes, como 31/02).
     */
    public static function date(mixed $raw): string|false|null
    {
        if ($raw === null) {
            return null;
        }

        $text = trim((string) $raw);

        if ($text === '') {
            return null;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T].*)?$/', $text, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $text, $m) === 1) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return false;
        }

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : false;
    }

    /** Dia de vencimento: só `1`–`31` (com ou sem zero à esquerda); qualquer outra coisa vira `null`. */
    public static function payday(mixed $raw): ?int
    {
        $text = trim((string) $raw);

        if (preg_match('/^\d{1,2}$/', $text) !== 1) {
            return null;
        }

        $day = (int) $text;

        return ($day >= 1 && $day <= 31) ? $day : null;
    }
}
