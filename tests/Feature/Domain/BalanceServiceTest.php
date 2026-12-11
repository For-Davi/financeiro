<?php

namespace Tests\Feature\Domain;

use App\Domain\Enums\OriginKind;
use App\Domain\Services\Balance;
use App\Domain\Services\BalanceService;
use App\Domain\Services\BalanceTotals;
use App\Domain\Support\Period;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Saldo devedor (F3-03): lançamentos − recebimentos por devedor e por competência. Roda no banco
 * financeiro_test (ver a trava em Tests\TestCase). Só nomes fictícios.
 */
class BalanceServiceTest extends TestCase
{
    use RefreshDatabase;

    private BalanceService $servico;

    protected function setUp(): void
    {
        parent::setUp();

        $this->servico = new BalanceService;
    }

    /** @param  array<string, mixed>  $extra */
    private function lancar(Member $devedor, string $valor, string $periodo, ?Origin $origem = null, array $extra = []): Movement
    {
        $apagado = ($extra['apagado'] ?? false) === true;
        unset($extra['apagado']);

        $fabrica = $apagado ? Movement::factory()->deleted() : Movement::factory();

        return $fabrica->create([
            'member_id' => $devedor->id,
            'origin_id' => $origem?->id,
            'category_id' => null,
            'value' => $valor,
            'period' => $periodo,
        ] + $extra);
    }

    private function receber(Member $devedor, string $valor, string $periodo, bool $apagado = false): Receipt
    {
        $fabrica = $apagado ? Receipt::factory()->deleted() : Receipt::factory();

        return $fabrica->create(['member_id' => $devedor->id, 'value' => $valor, 'period' => $periodo]);
    }

    private function mes(int $ano, int $mes): Period
    {
        return Period::of($ano, $mes);
    }

    /** @return list<string> competências da quebra por mês, na ordem */
    private function meses(Balance $saldo): array
    {
        return array_map(fn ($g) => $g->key, $saldo->byPeriod);
    }

    // ── totais ─────────────────────────────────────────────────────────────────

    public function test_saldo_e_lancamentos_menos_recebimentos(): void
    {
        $ana = Member::factory()->create();
        $this->lancar($ana, '100.00', '2027-01');
        $this->lancar($ana, '50.00', '2027-01');
        $this->receber($ana, '30.00', '2027-01');

        $saldo = $this->servico->balance($ana->id);

        $this->assertSame('150.00', $saldo->totals->movements->amount());
        $this->assertSame('30.00', $saldo->totals->receipts->amount());
        $this->assertSame('120.00', $saldo->totals->balance()->amount());
        $this->assertSame(2, $saldo->totals->movementCount);
        $this->assertSame(1, $saldo->totals->receiptCount);
        $this->assertSame($ana->id, $saldo->memberId);
    }

    public function test_pagou_a_mais_da_saldo_negativo(): void
    {
        $ana = Member::factory()->create();
        $this->lancar($ana, '100.00', '2027-02');
        $this->receber($ana, '400.00', '2027-02');

        $saldo = $this->servico->balance($ana->id);

        $this->assertSame('-300.00', $saldo->totals->balance()->amount());
        $this->assertTrue($saldo->totals->balance()->isNegative());
    }

    public function test_sem_nenhuma_linha_o_saldo_e_zero(): void
    {
        $ana = Member::factory()->create();

        $saldo = $this->servico->balance($ana->id);

        $this->assertTrue($saldo->totals->isEmpty());
        $this->assertSame('0.00', $saldo->totals->balance()->amount());
        $this->assertSame([], $saldo->byPeriod);
        $this->assertSame([], $saldo->byOrigin);
        $this->assertSame([], $saldo->byMember);
    }

    public function test_a_soma_e_exata_ao_centavo(): void
    {
        $ana = Member::factory()->create();

        foreach (range(1, 10) as $i) {
            $this->lancar($ana, '0.10', '2027-01');
        }

        $this->lancar($ana, '0.20', '2027-01');
        $this->receber($ana, '0.30', '2027-01');

        $saldo = $this->servico->balance($ana->id);

        $this->assertSame('1.20', $saldo->totals->movements->amount());
        $this->assertSame('0.90', $saldo->totals->balance()->amount());
    }

    public function test_so_conta_o_devedor_pedido(): void
    {
        $ana = Member::factory()->create();
        $beto = Member::factory()->create();
        $this->lancar($ana, '10.00', '2027-01');
        $this->lancar($beto, '999.00', '2027-01');
        $this->receber($beto, '500.00', '2027-01');

        $saldo = $this->servico->balance($ana->id);

        $this->assertSame('10.00', $saldo->totals->balance()->amount());
        $this->assertSame(0, $saldo->totals->receiptCount);
    }

    public function test_linhas_apagadas_nao_contam(): void
    {
        $ana = Member::factory()->create();
        $this->lancar($ana, '100.00', '2027-01');
        $this->lancar($ana, '777.00', '2027-01', extra: ['apagado' => true]);
        $this->receber($ana, '20.00', '2027-01');
        $this->receber($ana, '888.00', '2027-01', apagado: true);

        $saldo = $this->servico->balance($ana->id);

        $this->assertSame('80.00', $saldo->totals->balance()->amount());
        $this->assertSame(1, $saldo->totals->movementCount);
        $this->assertSame(1, $saldo->totals->receiptCount);
    }

    // ── competência ────────────────────────────────────────────────────────────

    public function test_filtra_pela_competencia_e_nao_pela_data_da_compra(): void
    {
        $ana = Member::factory()->create();
        // Comprado em dezembro, mas só se paga em janeiro: pertence a janeiro.
        $this->lancar($ana, '100.00', '2027-01', extra: ['date_buy' => '2026-12-10']);
        // Comprado em janeiro, mas pago em dezembro: pertence a dezembro.
        $this->lancar($ana, '40.00', '2026-12', extra: ['date_buy' => '2027-01-05']);

        $janeiro = $this->servico->balance($ana->id, $this->mes(2027, 1), $this->mes(2027, 1));

        $this->assertSame('100.00', $janeiro->totals->movements->amount());
    }

    public function test_recebimento_conta_na_competencia_que_quita_e_nao_na_data_do_dinheiro(): void
    {
        $ana = Member::factory()->create();
        $this->lancar($ana, '100.00', '2027-01');
        Receipt::factory()->create([
            'member_id' => $ana->id, 'value' => '100.00', 'period' => '2027-01', 'date_receipt' => '2027-03-20',
        ]);

        $janeiro = $this->servico->balance($ana->id, $this->mes(2027, 1), $this->mes(2027, 1));

        $this->assertSame('0.00', $janeiro->totals->balance()->amount());
    }

    public function test_os_limites_do_intervalo_entram_e_o_que_esta_fora_nao(): void
    {
        $ana = Member::factory()->create();

        foreach (['2026-12' => '1.00', '2027-01' => '10.00', '2027-02' => '100.00', '2027-03' => '1000.00'] as $periodo => $valor) {
            $this->lancar($ana, $valor, $periodo);
        }

        $saldo = $this->servico->balance($ana->id, $this->mes(2027, 1), $this->mes(2027, 2));

        $this->assertSame('110.00', $saldo->totals->movements->amount());
        $this->assertSame(['2027-01', '2027-02'], $this->meses($saldo));
    }

    public function test_so_com_inicio_ou_so_com_fim(): void
    {
        $ana = Member::factory()->create();

        foreach (['2026-12' => '1.00', '2027-01' => '10.00', '2027-02' => '100.00'] as $periodo => $valor) {
            $this->lancar($ana, $valor, $periodo);
        }

        $aPartirDeJaneiro = $this->servico->balance($ana->id, from: $this->mes(2027, 1));
        $ateJaneiro = $this->servico->balance($ana->id, to: $this->mes(2027, 1));

        $this->assertSame('110.00', $aPartirDeJaneiro->totals->movements->amount());
        $this->assertSame('11.00', $ateJaneiro->totals->movements->amount());
    }

    public function test_intervalo_invertido_e_recusado(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A competência inicial vem depois da final.');

        $this->servico->balance(null, $this->mes(2027, 2), $this->mes(2027, 1));
    }

    // ── quebra por competência ─────────────────────────────────────────────────

    public function test_quebra_por_mes_em_ordem_e_com_mes_so_de_recebimento(): void
    {
        $ana = Member::factory()->create();
        $this->lancar($ana, '300.00', '2027-03');
        $this->lancar($ana, '100.00', '2027-01');
        $this->receber($ana, '60.00', '2027-02');
        $this->receber($ana, '40.00', '2027-03');

        $saldo = $this->servico->balance($ana->id);

        $this->assertSame(['2027-01', '2027-02', '2027-03'], $this->meses($saldo));

        [$janeiro, $fevereiro, $marco] = $saldo->byPeriod;
        $this->assertSame('100.00', $janeiro->totals->balance()->amount());
        $this->assertSame('-60.00', $fevereiro->totals->balance()->amount());
        $this->assertSame(0, $fevereiro->totals->movementCount);
        $this->assertSame(1, $fevereiro->totals->receiptCount);
        $this->assertSame('260.00', $marco->totals->balance()->amount());
        $this->assertNull($janeiro->label);
    }

    public function test_as_quebras_somam_o_total(): void
    {
        $ana = Member::factory()->create();
        $nubank = Origin::factory()->create(['payday' => 10]);
        $this->lancar($ana, '33.33', '2027-01', $nubank);
        $this->lancar($ana, '33.33', '2027-02', $nubank);
        $this->lancar($ana, '33.34', '2027-03');
        $this->receber($ana, '10.01', '2027-02');

        $saldo = $this->servico->balance($ana->id);

        // 33,33 + 33,33 + 33,34 = 100,00 (a última parcela absorve a diferença, regra 7.3).
        $this->assertSame('100.00', $saldo->totals->movements->amount());
        $this->assertSame('89.99', $saldo->totals->balance()->amount());

        $porMes = array_reduce($saldo->byPeriod, fn ($soma, $g) => $soma->add($g->totals), BalanceTotals::empty());
        $this->assertSame($saldo->totals->balance()->amount(), $porMes->balance()->amount());

        $porOrigem = '0.00';
        foreach ($saldo->byOrigin as $origem) {
            $porOrigem = bcadd($porOrigem, $origem->total->amount(), 2);
        }
        $this->assertSame($saldo->totals->movements->amount(), $porOrigem);
    }

    // ── quebra por origem ──────────────────────────────────────────────────────

    public function test_quebra_por_origem_ordena_pelo_vencimento_numerico_e_deixa_sem_origem_por_ultimo(): void
    {
        $ana = Member::factory()->create();
        $nubank = Origin::factory()->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);
        $itau = Origin::factory()->create(['name' => 'Itaú', 'kind' => OriginKind::Bank, 'payday' => 5]);
        $lote = Origin::factory()->create(['name' => 'Lote A', 'kind' => OriginKind::Batch, 'payday' => null]);

        $this->lancar($ana, '10.00', '2027-01', $nubank);
        $this->lancar($ana, '20.00', '2027-01', $itau);
        $this->lancar($ana, '30.00', '2027-01', $lote);
        $this->lancar($ana, '40.00', '2027-01');
        $this->lancar($ana, '1.00', '2027-02', $nubank);

        $origens = $this->servico->balance($ana->id)->byOrigin;

        // Dia 5 antes do dia 10 (como número, não como texto), sem vencimento depois, sem origem no fim.
        $this->assertSame(['Itaú', 'Nubank', 'Lote A', null], array_map(fn ($o) => $o->name, $origens));
        $this->assertSame([5, 10, null, null], array_map(fn ($o) => $o->payday, $origens));
        $this->assertSame('11.00', $origens[1]->total->amount());
        $this->assertSame(2, $origens[1]->count);
        $this->assertSame(OriginKind::Bank, $origens[0]->kind);
        $this->assertNull($origens[3]->originId);
        $this->assertNull($origens[3]->kind);
        $this->assertSame('40.00', $origens[3]->total->amount());
    }

    public function test_origem_arquivada_continua_na_quebra_e_vem_marcada(): void
    {
        $ana = Member::factory()->create();
        $velho = Origin::factory()->archived()->create(['name' => 'Cartão antigo', 'payday' => 3]);
        $this->lancar($ana, '10.00', '2026-01', $velho);

        $origens = $this->servico->balance($ana->id)->byOrigin;

        $this->assertCount(1, $origens);
        $this->assertTrue($origens[0]->archived);
        $this->assertSame('Cartão antigo', $origens[0]->name);
    }

    public function test_recebimento_nao_entra_na_quebra_por_origem(): void
    {
        $ana = Member::factory()->create();
        $this->receber($ana, '50.00', '2027-01');

        $this->assertSame([], $this->servico->balance($ana->id)->byOrigin);
    }

    // ── quebra por devedor ─────────────────────────────────────────────────────

    public function test_sem_devedor_o_saldo_e_de_todos_com_quebra_por_nome(): void
    {
        $zeca = Member::factory()->create(['name' => 'Zeca']);
        $ana = Member::factory()->create(['name' => 'Ánna']);
        $this->lancar($zeca, '100.00', '2027-01');
        $this->lancar($ana, '10.00', '2027-01');
        $this->receber($ana, '4.00', '2027-01');

        $saldo = $this->servico->balance();

        $this->assertNull($saldo->memberId);
        $this->assertSame('106.00', $saldo->totals->balance()->amount());
        $this->assertSame(['Ánna', 'Zeca'], array_map(fn ($g) => $g->label, $saldo->byMember));
        $this->assertSame([$ana->id, $zeca->id], array_map(fn ($g) => $g->key, $saldo->byMember));
        $this->assertSame('6.00', $saldo->byMember[0]->totals->balance()->amount());
    }

    public function test_devedor_arquivado_e_linha_sem_devedor_aparecem_na_quebra(): void
    {
        $velho = Member::factory()->archived()->create(['name' => 'Antigo']);
        $this->lancar($velho, '10.00', '2025-01');
        Movement::factory()->create(['member_id' => null, 'origin_id' => null, 'category_id' => null, 'value' => '5.00', 'period' => '2025-01']);

        $saldo = $this->servico->balance();

        $this->assertSame('15.00', $saldo->totals->balance()->amount());
        $this->assertSame(['Antigo', null], array_map(fn ($g) => $g->label, $saldo->byMember));
        $this->assertNull($saldo->byMember[1]->key);
    }

    public function test_com_um_devedor_a_quebra_por_devedor_fica_vazia(): void
    {
        $ana = Member::factory()->create();
        $this->lancar($ana, '10.00', '2027-01');

        $this->assertSame([], $this->servico->balance($ana->id)->byMember);
    }

    public function test_a_competencia_filtra_tambem_a_quebra_por_devedor(): void
    {
        $ana = Member::factory()->create(['name' => 'Ana']);
        $beto = Member::factory()->create(['name' => 'Beto']);
        $this->lancar($ana, '10.00', '2027-01');
        $this->lancar($beto, '20.00', '2027-05');

        $saldo = $this->servico->balance(null, $this->mes(2027, 1), $this->mes(2027, 1));

        $this->assertSame(['Ana'], array_map(fn ($g) => $g->label, $saldo->byMember));
    }
}
