<?php

namespace Tests\Unit\Actions;

use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** Valores das parcelas de uma compra (F2-03; PROJETO.md, 7.3). Puro: sem banco nem aplicação. */
class NewMovementsTest extends TestCase
{
    private function compra(string $valor, AmountMode $modo, int $quantidade, ?string $descricao = null): NewMovements
    {
        return new NewMovements(
            amount: Money::of($valor),
            mode: $modo,
            quantity: $quantidade,
            firstPeriod: Period::of(2027, 1),
            dateBuy: CarbonImmutable::parse('2026-12-10'),
            memberId: 1,
            description: $descricao,
        );
    }

    /** @return list<string> */
    private function valores(NewMovements $compra): array
    {
        return array_map(fn (Money $m): string => $m->amount(), $compra->installmentValues());
    }

    public function test_por_parcela_repete_o_valor(): void
    {
        $compra = $this->compra('100.00', AmountMode::PerInstallment, 3);

        $this->assertSame(['100.00', '100.00', '100.00'], $this->valores($compra));
        $this->assertSame('300.00', $compra->total()->amount());
    }

    public function test_total_divide_e_a_ultima_absorve_a_diferenca(): void
    {
        $compra = $this->compra('100.00', AmountMode::Total, 3);

        $this->assertSame(['33.33', '33.33', '33.34'], $this->valores($compra));
        $this->assertSame('100.00', $compra->total()->amount());
    }

    public function test_total_sem_sobra(): void
    {
        $this->assertSame(['100.00', '100.00', '100.00'], $this->valores($this->compra('300.00', AmountMode::Total, 3)));
    }

    public function test_a_vista_e_igual_nos_dois_modos(): void
    {
        $this->assertSame(['10.00'], $this->valores($this->compra('10.00', AmountMode::PerInstallment, 1)));
        $this->assertSame(['10.00'], $this->valores($this->compra('10.00', AmountMode::Total, 1)));
    }

    public function test_total_de_varias_parcelas_por_parcela_e_a_multiplicacao_exata(): void
    {
        $this->assertSame('1.00', $this->compra('0.10', AmountMode::PerInstallment, 10)->total()->amount());
        $this->assertSame('1250.50', $this->compra('1250.50', AmountMode::PerInstallment, 1)->total()->amount());
    }

    public function test_descricao_e_aparada_e_vazia_vira_nulo(): void
    {
        $this->assertSame('tênis', $this->compra('1', AmountMode::Total, 1, '  tênis  ')->description);
        $this->assertNull($this->compra('1', AmountMode::Total, 1, '   ')->description);
        $this->assertNull($this->compra('1', AmountMode::Total, 1)->description);
    }
}
