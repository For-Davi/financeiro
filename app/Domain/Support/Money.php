<?php

namespace App\Domain\Support;

use InvalidArgumentException;
use Stringable;

/**
 * Valor em reais, EXATO: guarda uma string decimal com 2 casas (`'1250.50'`) e calcula com bcmath.
 * Nunca usa float, nem para somar nem para exibir (PROJETO.md, 6.1). Pode ser negativo (saldo de
 * quem pagou a mais) e cabe em DECIMAL(15,2): até 13 dígitos antes da vírgula.
 *
 * Esta classe só conhece o formato canônico (`'1250.50'`). Texto digitado pelo usuário, como
 * "R$ 1.250,50" ou "10 reais", passa antes por {@see MoneyParser}.
 */
final readonly class Money implements Stringable
{
    /** Dígitos inteiros que cabem em DECIMAL(15,2). */
    public const MAX_INTEGER_DIGITS = 13;

    private function __construct(private string $amount) {}

    /**
     * @param  string|int  $value  decimal canônico: `'10'`, `'10.5'`, `'-3.25'` (ponto, no máximo 2 casas)
     *
     * @throws ParseException
     */
    public static function of(string|int $value): self
    {
        $text = trim((string) $value);

        if (preg_match('/^-?\d+(?:\.\d{1,2})?$/', $text) !== 1) {
            throw new ParseException(sprintf(
                'Valor inválido: "%s". Use números com ponto e no máximo 2 casas decimais.',
                ParseException::excerpt($text),
            ));
        }

        return self::normalize($text);
    }

    public static function zero(): self
    {
        return new self('0.00');
    }

    /** O valor canônico com 2 casas, pronto para gravar no banco: `'1250.50'`. */
    public function amount(): string
    {
        return $this->amount;
    }

    public function add(self $other): self
    {
        return self::normalize(bcadd($this->amount, $other->amount, 2));
    }

    public function subtract(self $other): self
    {
        return self::normalize(bcsub($this->amount, $other->amount, 2));
    }

    /**
     * Divide em `$parts` partes que somam exatamente este valor (PROJETO.md, 7.3): cada parte é o
     * quociente arredondado em direção a zero ao centavo e a **última absorve a diferença**.
     * `100,00` em 3 → `33,33`, `33,33`, `33,34`. Valor pequeno demais para repartir dá partes de
     * `0,00` (`0,02` em 3 → `0,00`, `0,00`, `0,02`): quem chama é que decide se isso é válido.
     *
     * @return list<self>
     */
    public function splitEvenly(int $parts): array
    {
        if ($parts < 1) {
            throw new InvalidArgumentException('É preciso dividir em pelo menos 1 parte.');
        }

        $each = self::normalize(bcdiv($this->amount, (string) $parts, 2));
        $result = array_fill(0, $parts, $each);

        $alreadyAllocated = bcmul($each->amount, (string) ($parts - 1), 2);
        $result[$parts - 1] = self::normalize(bcsub($this->amount, $alreadyAllocated, 2));

        return $result;
    }

    /** Negativo se for menor, zero se for igual, positivo se for maior. */
    public function compare(self $other): int
    {
        return bccomp($this->amount, $other->amount, 2);
    }

    public function equals(self $other): bool
    {
        return $this->compare($other) === 0;
    }

    public function isZero(): bool
    {
        return bccomp($this->amount, '0', 2) === 0;
    }

    /** Pelo menos R$ 0,01 (com 2 casas, "maior que zero" é o mesmo que isso). */
    public function isPositive(): bool
    {
        return bccomp($this->amount, '0', 2) > 0;
    }

    public function isNegative(): bool
    {
        return bccomp($this->amount, '0', 2) < 0;
    }

    /** Para mostrar ao usuário: `R$ 1.250,50` (negativo: `-R$ 10,00`). Sem float. */
    public function format(): string
    {
        $negative = $this->isNegative();
        [$integer, $cents] = explode('.', ltrim($this->amount, '-'));

        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $integer);

        return ($negative ? '-' : '').'R$ '.$grouped.','.$cents;
    }

    public function __toString(): string
    {
        return $this->amount;
    }

    /** Põe em 2 casas, tira o "-0.00" e confere o limite de DECIMAL(15,2). */
    private static function normalize(string $text): self
    {
        $amount = bcadd($text, '0', 2);

        if (bccomp($amount, '0', 2) === 0) {
            $amount = '0.00';
        }

        if (strlen(explode('.', ltrim($amount, '-'))[0]) > self::MAX_INTEGER_DIGITS) {
            throw new ParseException('Valor grande demais: o máximo é R$ 9.999.999.999.999,99.');
        }

        return new self($amount);
    }
}
