<?php

namespace Tests\Unit\Actions;

use App\Domain\Actions\NewReceipt;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** Um recebimento a registrar (F2-03). Puro: sem banco. */
class NewReceiptTest extends TestCase
{
    private function novo(?string $descricao): NewReceipt
    {
        return new NewReceipt(
            Money::of('300'),
            Period::of(2026, 12),
            CarbonImmutable::parse('2026-12-10'),
            7,
            $descricao,
        );
    }

    public function test_carrega_os_dados_como_vieram(): void
    {
        $recebimento = $this->novo('pix');

        $this->assertSame('300.00', $recebimento->value->amount());
        $this->assertSame('2026-12', $recebimento->period->value());
        $this->assertSame('2026-12-10', $recebimento->dateReceipt->toDateString());
        $this->assertSame(7, $recebimento->memberId);
        $this->assertSame('pix', $recebimento->description);
    }

    public function test_descricao_e_aparada(): void
    {
        $this->assertSame('pix do Fulano', $this->novo('  pix do Fulano  ')->description);
    }

    public function test_descricao_em_branco_ou_nula_fica_nula(): void
    {
        $this->assertNull($this->novo('   ')->description);
        $this->assertNull($this->novo('')->description);
        $this->assertNull($this->novo(null)->description);
    }
}
