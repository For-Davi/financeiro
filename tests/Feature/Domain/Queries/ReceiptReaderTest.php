<?php

namespace Tests\Feature\Domain\Queries;

use App\Domain\Queries\ReceiptFilter;
use App\Domain\Queries\ReceiptReader;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Member;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Consulta de recebimentos (F3-03). Roda no banco financeiro_test (ver a trava em Tests\TestCase).
 * Só nomes fictícios.
 */
class ReceiptReaderTest extends TestCase
{
    use RefreshDatabase;

    private ReceiptReader $leitor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leitor = new ReceiptReader;
    }

    /** @param  array<string, mixed>  $extra */
    private function receber(Member $devedor, string $valor, string $periodo, array $extra = []): Receipt
    {
        return Receipt::factory()->create(array_merge([
            'member_id' => $devedor->id,
            'value' => $valor,
            'period' => $periodo,
            'date_receipt' => '2027-03-01',
            'description' => null,
        ], $extra));
    }

    /** @return list<int> */
    private function buscar(ReceiptFilter $filtro = new ReceiptFilter, int $limite = 25): array
    {
        return array_map(fn (Receipt $r): int => $r->id, $this->leitor->search($filtro, $limite)->rows);
    }

    public function test_traz_tudo_menos_apagados_do_mais_novo_ao_mais_antigo(): void
    {
        $ana = Member::factory()->create();
        $velho = $this->receber($ana, '10.00', '2026-12');
        $novo = $this->receber($ana, '20.00', '2027-02');
        $mesmoMes = $this->receber($ana, '5.00', '2027-02', ['date_receipt' => '2027-03-15']);
        Receipt::factory()->deleted()->create(['member_id' => $ana->id, 'value' => '999.00', 'period' => '2027-01']);

        $pagina = $this->leitor->search(new ReceiptFilter);

        $this->assertSame([$mesmoMes->id, $novo->id, $velho->id], array_map(fn ($r) => $r->id, $pagina->rows));
        $this->assertSame(3, $pagina->total);
        $this->assertSame('35.00', $pagina->sum->amount());
    }

    public function test_filtra_por_devedor(): void
    {
        $ana = Member::factory()->create();
        $beto = Member::factory()->create();
        $dela = $this->receber($ana, '10.00', '2027-01');
        $this->receber($beto, '10.00', '2027-01');

        $this->assertSame([$dela->id], $this->buscar(new ReceiptFilter(memberId: $ana->id)));
    }

    public function test_competencia_e_a_que_o_pagamento_quita_e_nao_a_data_do_dinheiro(): void
    {
        $ana = Member::factory()->create();
        $jan = $this->receber($ana, '1.00', '2027-01', ['date_receipt' => '2027-05-20']);
        $this->receber($ana, '1.00', '2027-02', ['date_receipt' => '2027-01-10']);

        $this->assertSame([$jan->id], $this->buscar(new ReceiptFilter(periodFrom: Period::of(2027, 1), periodTo: Period::of(2027, 1))));
    }

    public function test_data_do_recebimento_tem_limites_inclusivos(): void
    {
        $ana = Member::factory()->create();
        $antes = $this->receber($ana, '1.00', '2027-01', ['date_receipt' => '2027-01-09']);
        $a = $this->receber($ana, '1.00', '2027-01', ['date_receipt' => '2027-01-10']);
        $b = $this->receber($ana, '1.00', '2027-01', ['date_receipt' => '2027-01-11']);
        $depois = $this->receber($ana, '1.00', '2027-01', ['date_receipt' => '2027-01-12']);
        $semData = $this->receber($ana, '1.00', '2027-01', ['date_receipt' => null]);

        $ids = $this->buscar(new ReceiptFilter(dateFrom: CarbonImmutable::parse('2027-01-10'), dateTo: CarbonImmutable::parse('2027-01-11')));

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $ids);
        $this->assertNotContains($antes->id, $ids);
        $this->assertNotContains($depois->id, $ids);
        $this->assertNotContains($semData->id, $ids);
    }

    public function test_valor_e_exato_ao_centavo_e_texto_procura_na_descricao(): void
    {
        $ana = Member::factory()->create();
        $baixo = $this->receber($ana, '9.99', '2027-01');
        $dez = $this->receber($ana, '10.00', '2027-01', ['description' => 'Pix do Banco']);

        $this->assertSame([$dez->id], $this->buscar(new ReceiptFilter(minValue: Money::of('10.00'))));
        $this->assertSame([$baixo->id], $this->buscar(new ReceiptFilter(maxValue: Money::of('9.99'))));
        $this->assertSame([$dez->id], $this->buscar(new ReceiptFilter(text: 'PIX')));
    }

    public function test_o_limite_corta_a_lista_mas_o_total_e_a_soma_sao_de_todos(): void
    {
        $ana = Member::factory()->create();

        foreach (['2027-01', '2027-02', '2027-03'] as $i => $periodo) {
            $this->receber($ana, '10.00', $periodo);
        }

        $pagina = $this->leitor->search(new ReceiptFilter, 2);

        $this->assertCount(2, $pagina->rows);
        $this->assertSame(3, $pagina->total);
        $this->assertSame('30.00', $pagina->sum->amount());
        $this->assertTrue($pagina->isTruncated());
        $this->assertSame(1, $this->leitor->search(new ReceiptFilter, 0)->limit);
        $this->assertSame(ReceiptReader::MAX_LIMIT, $this->leitor->search(new ReceiptFilter, 100000)->limit);
    }

    public function test_sem_resultado_o_total_e_zero_e_o_devedor_vem_carregado(): void
    {
        $this->assertSame('0.00', $this->leitor->search(new ReceiptFilter(memberId: 999))->sum->amount());

        $ana = Member::factory()->create(['name' => 'Ana']);
        $this->receber($ana, '10.00', '2027-01');

        $linha = $this->leitor->search(new ReceiptFilter)->rows[0];

        $this->assertTrue($linha->relationLoaded('member'));
        $this->assertSame('Ana', $linha->member->name);
    }
}
