<?php

namespace App\Domain\Proposals;

use App\Domain\Support\Money;
use App\Domain\Support\ParseException;
use App\Domain\Support\Period;
use BackedEnum;
use Carbon\CarbonImmutable;

/**
 * Lê um `payload` com tipos conferidos. Cada método devolve o tipo pedido ou lança
 * {@see InvalidProposalPayload} dizendo qual campo está errado, em vez de deixar um `TypeError`
 * escapar lá de dentro. Só `Proposal::fromPayload()` usa.
 */
final readonly class PayloadReader
{
    /** @param  array<string, mixed>  $data */
    public function __construct(private array $data) {}

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function int(string $key): int
    {
        $value = $this->data[$key] ?? null;

        return is_int($value) ? $value : throw $this->invalid($key, 'um número inteiro');
    }

    public function intOrNull(string $key): ?int
    {
        return ($this->data[$key] ?? null) === null ? null : $this->int($key);
    }

    public function string(string $key): string
    {
        $value = $this->data[$key] ?? null;

        return is_string($value) ? $value : throw $this->invalid($key, 'um texto');
    }

    public function stringOrNull(string $key): ?string
    {
        return ($this->data[$key] ?? null) === null ? null : $this->string($key);
    }

    /** @return list<int> */
    public function ints(string $key): array
    {
        $values = $this->list($key, 'uma lista de números inteiros');

        foreach ($values as $value) {
            if (! is_int($value)) {
                throw $this->invalid($key, 'uma lista de números inteiros');
            }
        }

        return $values;
    }

    /** @return list<string> */
    public function strings(string $key): array
    {
        $values = $this->list($key, 'uma lista de textos');

        foreach ($values as $value) {
            if (! is_string($value)) {
                throw $this->invalid($key, 'uma lista de textos');
            }
        }

        return $values;
    }

    /**
     * Uma lista de objetos (cada item vira um leitor próprio).
     *
     * @return list<self>
     */
    public function items(string $key): array
    {
        $items = [];

        foreach ($this->list($key, 'uma lista de objetos') as $item) {
            if (! is_array($item) || array_is_list($item) && $item !== []) {
                throw $this->invalid($key, 'uma lista de objetos');
            }

            /** @var array<string, mixed> $item */
            $items[] = new self($item);
        }

        return $items;
    }

    /** Um objeto aninhado. */
    public function child(string $key): self
    {
        $value = $this->data[$key] ?? null;

        if (! is_array($value) || (array_is_list($value) && $value !== [])) {
            throw $this->invalid($key, 'um objeto');
        }

        /** @var array<string, mixed> $value */
        return new self($value);
    }

    public function money(string $key): Money
    {
        try {
            return Money::of($this->string($key));
        } catch (ParseException) {
            throw $this->invalid($key, 'um valor decimal como "10.50"');
        }
    }

    public function period(string $key): Period
    {
        return Period::tryParse($this->string($key)) ?? throw $this->invalid($key, 'uma competência como "2027-01"');
    }

    /** Data sem hora, no formato `AAAA-MM-DD`. */
    public function date(string $key): CarbonImmutable
    {
        $text = $this->string($key);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 1) {
            throw $this->invalid($key, 'uma data como "2026-12-10"');
        }

        return CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0);
    }

    /**
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     */
    public function enum(string $key, string $enum): BackedEnum
    {
        return $enum::tryFrom($this->string($key)) ?? throw $this->invalid($key, 'um valor conhecido');
    }

    /** @return list<mixed> */
    private function list(string $key, string $expected): array
    {
        $value = $this->data[$key] ?? null;

        if (! is_array($value) || ! array_is_list($value)) {
            throw $this->invalid($key, $expected);
        }

        return $value;
    }

    private function invalid(string $key, string $expected): InvalidProposalPayload
    {
        return new InvalidProposalPayload(sprintf('Payload da proposta inválido: o campo "%s" deveria ser %s.', $key, $expected));
    }
}
