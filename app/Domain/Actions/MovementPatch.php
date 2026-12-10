<?php

namespace App\Domain\Actions;

use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;

/**
 * O que mudar nos lançamentos escolhidos por um {@see MovementScope}. Só entram os campos que o
 * usuário pode editar: `group_id` e `installment` são a estrutura da compra e não mudam aqui (mudar
 * a quantidade de parcelas é apagar e lançar de novo).
 *
 * Construção fluente e imutável; **campo ausente = não mexe**, e `origin(null)`, `category(null)`
 * e `description(null)` **limpam** o campo:
 *
 *     MovementPatch::none()->value(Money::of('120'))->origin(null)->category(3)
 *
 * Período: `period()` fixa a competência de **uma** linha; `shiftPeriod()` adianta (positivo) ou
 * antecipa (negativo) em meses todas as linhas do escopo, mantendo o intervalo entre as parcelas.
 * Os dois juntos não fazem sentido e são recusados.
 *
 * `value` é sempre **por parcela**; em várias linhas, todas passam a ter esse valor.
 */
final readonly class MovementPatch
{
    /** @param  array<string, mixed>  $changes */
    private function __construct(private array $changes = []) {}

    public static function none(): self
    {
        return new self;
    }

    public function value(Money $value): self
    {
        return $this->with('value', $value);
    }

    public function dateBuy(CarbonImmutable $date): self
    {
        return $this->with('date_buy', $date);
    }

    /** @throws ActionException se já houver `shiftPeriod()` */
    public function period(Period $period): self
    {
        if ($this->has('shift_months')) {
            throw new ActionException('Informe o novo período ou o deslocamento em meses, não os dois.');
        }

        return $this->with('period', $period);
    }

    /** @throws ActionException se já houver `period()` */
    public function shiftPeriod(int $months): self
    {
        if ($this->has('period')) {
            throw new ActionException('Informe o novo período ou o deslocamento em meses, não os dois.');
        }

        return $this->with('shift_months', $months);
    }

    public function member(int $memberId): self
    {
        return $this->with('member_id', $memberId);
    }

    /** `null` tira a origem do lançamento. */
    public function origin(?int $originId): self
    {
        return $this->with('origin_id', $originId);
    }

    /** `null` tira a categoria do lançamento. */
    public function category(?int $categoryId): self
    {
        return $this->with('category_id', $categoryId);
    }

    /** Texto em branco (ou `null`) limpa a descrição. */
    public function description(?string $description): self
    {
        $text = $description === null ? '' : trim($description);

        return $this->with('description', $text === '' ? null : $text);
    }

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    /** Campos: `value`, `date_buy`, `period`, `shift_months`, `member_id`, `origin_id`, `category_id`, `description`. */
    public function has(string $field): bool
    {
        return array_key_exists($field, $this->changes);
    }

    public function get(string $field): mixed
    {
        return $this->changes[$field] ?? null;
    }

    private function with(string $field, mixed $value): self
    {
        return new self([...$this->changes, $field => $value]);
    }
}
