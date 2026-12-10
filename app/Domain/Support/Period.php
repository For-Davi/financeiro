<?php

namespace App\Domain\Support;

use Carbon\CarbonInterface;
use Stringable;

/**
 * Competência: um mês de um ano (`2027-01`). É o `period` das tabelas: CHAR(7) `YYYY-MM`, que
 * ordena como texto. Aqui ele vira objeto para somar meses e comparar sem mexer em strings.
 *
 * Só conhece estrutura (mês de 1 a 12, ano de 4 dígitos, de 0001 a 9999). Se o ano é plausível ou
 * se está muito à frente é decisão do `ProposalValidator` (F2-04), que usa {@see self::monthsUntil()}.
 *
 * Texto aceito em {@see self::parse()}: `2027-01`, `2027-1`, `01/2027` e `1/2027`. Nomes de mês
 * ("janeiro de 2027") ficam para o agente de IA, que entrega o `YYYY-MM` já resolvido.
 */
final readonly class Period implements Stringable
{
    private function __construct(
        public int $year,
        public int $month,
    ) {}

    /** @throws ParseException */
    public static function of(int $year, int $month): self
    {
        if ($year < 1 || $year > 9999 || $month < 1 || $month > 12) {
            throw new ParseException(sprintf('Período inválido: mês %d do ano %d.', $month, $year));
        }

        return new self($year, $month);
    }

    /** @throws ParseException */
    public static function parse(string $input): self
    {
        $text = trim($input);

        if (preg_match('/^(\d{4})-(\d{1,2})$/', $text, $m) === 1) {
            [$year, $month] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^(\d{1,2})\/(\d{4})$/', $text, $m) === 1) {
            [$year, $month] = [(int) $m[2], (int) $m[1]];
        } else {
            throw self::invalid($input);
        }

        if ($year < 1 || $month < 1 || $month > 12) {
            throw self::invalid($input);
        }

        return new self($year, $month);
    }

    public static function tryParse(?string $input): ?self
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

    /** O mês da data (no fuso da própria data). */
    public static function fromDate(CarbonInterface $date): self
    {
        return self::of($date->year, $date->month);
    }

    /** `YYYY-MM`, como vai para o banco. */
    public function value(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }

    /** `MM/YYYY`, como se escreve em português. */
    public function label(): string
    {
        return sprintf('%02d/%04d', $this->month, $this->year);
    }

    /**
     * `$months` meses à frente (negativo, para trás), virando o ano quando precisa.
     *
     * @throws ParseException se sair do intervalo de anos 0001–9999
     */
    public function addMonths(int $months): self
    {
        $index = $this->index() + $months;

        return self::of(intdiv($index, 12), ($index % 12) + 1);
    }

    /** Quantos meses de `$this` até `$other`: positivo se `$other` é depois, negativo se é antes. */
    public function monthsUntil(self $other): int
    {
        return $other->index() - $this->index();
    }

    /** Negativo se `$this` é antes, zero se é o mesmo mês, positivo se é depois. */
    public function compare(self $other): int
    {
        return $this->index() <=> $other->index();
    }

    public function equals(self $other): bool
    {
        return $this->compare($other) === 0;
    }

    public function isBefore(self $other): bool
    {
        return $this->compare($other) < 0;
    }

    public function isAfter(self $other): bool
    {
        return $this->compare($other) > 0;
    }

    public function __toString(): string
    {
        return $this->value();
    }

    /** Meses desde o ano 0, janeiro = 0: transforma a soma de meses em aritmética de inteiros. */
    private function index(): int
    {
        return $this->year * 12 + ($this->month - 1);
    }

    private static function invalid(string $input): ParseException
    {
        return new ParseException(sprintf(
            'Não entendi o período "%s". Use mês/ano (01/2027) ou ano-mês (2027-01).',
            ParseException::excerpt($input),
        ));
    }
}
