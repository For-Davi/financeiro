<?php

namespace Tests\Unit\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementPatch;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** O que mudar num lançamento (F2-03). Puro: sem banco. */
class MovementPatchTest extends TestCase
{
    public function test_none_esta_vazio_e_nao_tem_campo_nenhum(): void
    {
        $patch = MovementPatch::none();

        $this->assertTrue($patch->isEmpty());
        $this->assertFalse($patch->has('value'));
    }

    public function test_e_imutavel_cada_chamada_devolve_um_novo(): void
    {
        $vazio = MovementPatch::none();
        $comValor = $vazio->value(Money::of('10'));

        $this->assertTrue($vazio->isEmpty(), 'o original não muda');
        $this->assertFalse($comValor->isEmpty());
        $this->assertSame('10.00', $comValor->get('value')->amount());
    }

    public function test_acumula_campos(): void
    {
        $patch = MovementPatch::none()
            ->value(Money::of('120'))
            ->dateBuy(CarbonImmutable::parse('2026-11-30'))
            ->period(Period::of(2027, 3))
            ->member(4)
            ->origin(5)
            ->category(6)
            ->description('nova');

        foreach (['value', 'date_buy', 'period', 'member_id', 'origin_id', 'category_id', 'description'] as $campo) {
            $this->assertTrue($patch->has($campo), $campo);
        }

        $this->assertFalse($patch->has('shift_months'));
        $this->assertSame([4, 5, 6], [$patch->get('member_id'), $patch->get('origin_id'), $patch->get('category_id')]);
    }

    public function test_null_em_origem_e_categoria_limpa_o_campo_e_conta_como_informado(): void
    {
        $patch = MovementPatch::none()->origin(null)->category(null);

        $this->assertFalse($patch->isEmpty());
        $this->assertTrue($patch->has('origin_id'));
        $this->assertNull($patch->get('origin_id'));
        $this->assertTrue($patch->has('category_id'));
        $this->assertNull($patch->get('category_id'));
    }

    public function test_descricao_e_aparada_e_em_branco_limpa(): void
    {
        $this->assertSame('tênis', MovementPatch::none()->description('  tênis ')->get('description'));

        $limpa = MovementPatch::none()->description('   ');
        $this->assertTrue($limpa->has('description'));
        $this->assertNull($limpa->get('description'));

        $this->assertNull(MovementPatch::none()->description(null)->get('description'));
    }

    public function test_period_e_shift_nao_convivem_nas_duas_ordens(): void
    {
        $comPeriodo = MovementPatch::none()->period(Period::of(2027, 1));
        $comDeslocamento = MovementPatch::none()->shiftPeriod(1);

        foreach ([
            fn () => $comPeriodo->shiftPeriod(1),
            fn () => $comDeslocamento->period(Period::of(2027, 1)),
        ] as $tentativa) {
            try {
                $tentativa();
                $this->fail('Deveria recusar período e deslocamento juntos.');
            } catch (ActionException $e) {
                $this->assertStringContainsString('não os dois', $e->getMessage());
            }
        }
    }

    public function test_shift_aceita_negativo_e_zero(): void
    {
        $this->assertSame(-3, MovementPatch::none()->shiftPeriod(-3)->get('shift_months'));
        $this->assertTrue(MovementPatch::none()->shiftPeriod(0)->has('shift_months'));
    }
}
