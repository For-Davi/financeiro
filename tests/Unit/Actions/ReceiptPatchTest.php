<?php

namespace Tests\Unit\Actions;

use App\Domain\Actions\ReceiptPatch;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** O que mudar num recebimento (F2-03). Puro: sem banco. */
class ReceiptPatchTest extends TestCase
{
    public function test_none_esta_vazio_e_nao_tem_campo_nenhum(): void
    {
        $patch = ReceiptPatch::none();

        $this->assertTrue($patch->isEmpty());

        foreach (['value', 'date_receipt', 'period', 'member_id', 'description'] as $campo) {
            $this->assertFalse($patch->has($campo), $campo);
        }
    }

    public function test_e_imutavel_cada_chamada_devolve_um_novo(): void
    {
        $vazio = ReceiptPatch::none();
        $comValor = $vazio->value(Money::of('10'));

        $this->assertTrue($vazio->isEmpty(), 'o original não muda');
        $this->assertFalse($comValor->isEmpty());
        $this->assertSame('10.00', $comValor->get('value')->amount());
    }

    public function test_acumula_campos(): void
    {
        $patch = ReceiptPatch::none()
            ->value(Money::of('250'))
            ->dateReceipt(CarbonImmutable::parse('2026-12-01'))
            ->period(Period::of(2027, 2))
            ->member(4)
            ->description('ajuste');

        foreach (['value', 'date_receipt', 'period', 'member_id', 'description'] as $campo) {
            $this->assertTrue($patch->has($campo), $campo);
        }

        $this->assertSame('2027-02', $patch->get('period')->value());
        $this->assertSame('2026-12-01', $patch->get('date_receipt')->toDateString());
        $this->assertSame(4, $patch->get('member_id'));
    }

    public function test_descricao_e_aparada(): void
    {
        $this->assertSame('pix', ReceiptPatch::none()->description('  pix ')->get('description'));
    }

    public function test_descricao_em_branco_ou_nula_limpa_o_campo_e_conta_como_informado(): void
    {
        foreach (['   ', '', null] as $texto) {
            $patch = ReceiptPatch::none()->description($texto);

            $this->assertFalse($patch->isEmpty());
            $this->assertTrue($patch->has('description'));
            $this->assertNull($patch->get('description'));
        }
    }

    public function test_campo_que_nao_foi_informado_le_como_nulo(): void
    {
        $this->assertNull(ReceiptPatch::none()->get('value'));
    }
}
