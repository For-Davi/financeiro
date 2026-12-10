<?php

namespace App\Domain\Support;

/**
 * Texto em português do Brasil → {@see Money}. Aceita o que se digita no chat:
 *
 *  - `R$ 1.250,50`, `R$1.250,50`, `1.250,50`, `1250,50`, `10,5`
 *  - `10`, `R$ 10`, `10 reais`, `1 real`, `10,50 reais`
 *  - `50 centavos`, `10 reais e 50 centavos`
 *  - `1250.50` e `10.5` (ponto com 1 ou 2 casas é decimal)
 *
 * Regra do ponto: no formato brasileiro o ponto separa milhares e a vírgula, os centavos. Por isso
 * `1.250` é mil duzentos e cinquenta, e `10.500` é dez mil e quinhentos; já `10.5` e `10.50` são
 * dez reais e meio. Mais de 2 casas decimais é recusado (nunca arredonda calado) e sinal negativo
 * também: o usuário informa quanto foi, nunca "menos".
 *
 * Só interpreta o texto. Se o valor é permitido (por exemplo, ≥ R$ 0,01) é decisão do
 * `ProposalValidator` (F2-04). Dúvida vira {@see ParseException}, nunca um palpite.
 */
final class MoneyParser
{
    /** @throws ParseException */
    public static function parse(string $input): Money
    {
        $text = self::clean($input);

        // "10 reais e 50 centavos": o 5 de "e 5 centavos" são 5 centavos (0,05), não 50.
        if (preg_match('/^(\d[\d.]*)\s*(?:reais|real)\s+e\s+(\d{1,2})\s*centavos?$/', $text, $m) === 1) {
            return Money::of(self::wholeNumber($m[1], $input).'.'.str_pad($m[2], 2, '0', STR_PAD_LEFT));
        }

        // "50 centavos"
        if (preg_match('/^(\d{1,2})\s*centavos?$/', $text, $m) === 1) {
            return Money::of('0.'.str_pad($m[1], 2, '0', STR_PAD_LEFT));
        }

        // "10", "10 reais", "1.250,50 reais"
        $number = trim((string) preg_replace('/\s*(?:reais|real)$/', '', $text));

        return Money::of(self::number($number, $input));
    }

    public static function tryParse(?string $input): ?Money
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

    /** Minúsculas, espaços normalizados (inclusive o espaço não separável) e sem o "R$" do começo. */
    private static function clean(string $input): string
    {
        $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $input)));

        return trim((string) preg_replace('/^r\$\s*/', '', $text));
    }

    /** Só dígitos, com ou sem pontos de milhar (`1.250`): vira `1250`. */
    private static function wholeNumber(string $digits, string $input): string
    {
        if (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $digits) === 1) {
            return str_replace('.', '', $digits);
        }

        if (preg_match('/^\d+$/', $digits) === 1) {
            return $digits;
        }

        throw self::invalid($input);
    }

    /** O número sem "R$" nem "reais": devolve o decimal canônico (`'1250.50'`). */
    private static function number(string $number, string $input): string
    {
        if (str_contains($number, ',')) {
            if (preg_match('/^(\d{1,3}(?:\.\d{3})+|\d+),(\d{1,2})$/', $number, $m) === 1) {
                return str_replace('.', '', $m[1]).'.'.$m[2];
            }

            if (preg_match('/^(?:\d{1,3}(?:\.\d{3})+|\d+),\d{3,}$/', $number) === 1) {
                throw new ParseException(sprintf(
                    'Valor "%s" com mais de 2 casas decimais. Use no máximo centavos (ex.: 10,50).',
                    ParseException::excerpt($input),
                ));
            }

            throw self::invalid($input);
        }

        // Sem vírgula: "1.250" é milhar; "10.5" e "1250.50" são decimais.
        if (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $number) === 1) {
            return str_replace('.', '', $number);
        }

        if (preg_match('/^\d+(?:\.\d{1,2})?$/', $number) === 1) {
            return $number;
        }

        throw self::invalid($input);
    }

    private static function invalid(string $input): ParseException
    {
        return new ParseException(sprintf(
            'Não entendi o valor "%s". Use algo como R$ 1.250,50, 10 reais ou 50 centavos.',
            ParseException::excerpt($input),
        ));
    }
}
