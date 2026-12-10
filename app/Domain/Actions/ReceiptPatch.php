<?php

namespace App\Domain\Actions;

use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;

/**
 * O que mudar nos recebimentos escolhidos por ID. Mesmo jeito do {@see MovementPatch}: construção
 * fluente e imutável, **campo ausente = não mexe**, e `description(null)` (ou em branco) **limpa**
 * a descrição:
 *
 *     ReceiptPatch::none()->value(Money::of('250'))->period(Period::of(2027, 2))
 *
 * Valor, data do recebimento, competência, devedor e descrição são editáveis. Recebimento não tem
 * parcelas nem grupo, então não existe deslocamento de período: cada um é independente.
 */
final readonly class ReceiptPatch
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

    public function dateReceipt(CarbonImmutable $date): self
    {
        return $this->with('date_receipt', $date);
    }

    public function period(Period $period): self
    {
        return $this->with('period', $period);
    }

    public function member(int $memberId): self
    {
        return $this->with('member_id', $memberId);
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

    /** Campos: `value`, `date_receipt`, `period`, `member_id`, `description`. */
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
