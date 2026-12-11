<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\GetBalanceTool;
use App\Ai\Tools\ListInstallmentsTool;
use App\Ai\Tools\QueryReceiptsTool;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Ai\Tools\Concerns\CallsTools;
use Tests\Feature\Domain\Actions\Concerns\MakesMovementGroups;
use Tests\TestCase;

/**
 * `get_balance`, `list_installments` e `query_receipts` (F3-03), do jeito que o SDK as chama. Roda no banco
 * financeiro_test (ver a trava em Tests\TestCase). Só nomes fictícios.
 */
class BalanceAndReceiptToolsTest extends TestCase
{
    use CallsTools;
    use MakesMovementGroups;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // O "hoje" do sistema: 10/12/2026, mês atual 12/2026.
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    }

    /** @param  array<string, mixed>  $extra */
    private function lancar(?Member $devedor, string $valor, string $periodo, array $extra = []): Movement
    {
        return Movement::factory()->create(array_merge([
            'member_id' => $devedor?->id,
            'origin_id' => null,
            'category_id' => null,
            'description' => null,
            'value' => $valor,
            'period' => $periodo,
        ], $extra));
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

    // ── get_balance ────────────────────────────────────────────────────────────

    public function test_get_balance_de_um_devedor(): void
    {
        $bia = Member::factory()->create(['name' => 'Beatriz']);
        $nubank = Origin::factory()->create(['name' => 'Nubank', 'payday' => 10]);
        $this->lancar($bia, '100.00', '2027-01', ['origin_id' => $nubank->id]);
        $this->lancar($bia, '50.00', '2027-01');
        $this->receber($bia, '30.00', '2027-01');
        Member::factory()->create();

        $r = $this->chamar(GetBalanceTool::class, ['member' => 'beatriz', 'period_from' => '2027-01', 'period_to' => '2027-01']);

        $this->assertSame('Beatriz', $r['devedor']);
        $this->assertSame('01/2027', $r['competencia']);
        $this->assertSame('R$ 120,00', $r['saldo']);
        $this->assertSame('ainda deve', $r['situacao']);
        $this->assertSame(['R$ 150,00', 2, 'R$ 30,00', 1], [$r['lancamentos'], $r['qtd_lancamentos'], $r['recebimentos'], $r['qtd_recebimentos']]);
        $this->assertSame([['competencia' => '01/2027', 'lancamentos' => 'R$ 150,00', 'recebimentos' => 'R$ 30,00', 'saldo' => 'R$ 120,00']], $r['por_competencia']);
        $this->assertSame(
            [
                ['origem' => 'Nubank', 'tipo' => 'cartão', 'vencimento' => 'dia 10', 'lancamentos' => 'R$ 100,00', 'quantidade' => 1],
                ['origem' => 'sem origem', 'lancamentos' => 'R$ 50,00', 'quantidade' => 1],
            ],
            array_map(fn (array $o): array => array_diff_key($o, ['arquivada' => 1]), $r['por_origem']),
        );
        $this->assertArrayNotHasKey('por_devedor', $r, 'com um devedor não há quebra por devedor');
    }

    public function test_get_balance_situacoes_e_sinal(): void
    {
        $bia = Member::factory()->create(['name' => 'Beatriz']);
        $beto = Member::factory()->create(['name' => 'Beto']);
        $caio = Member::factory()->create(['name' => 'Caio']);
        $this->lancar($bia, '100.00', '2027-02');
        $this->receber($bia, '400.00', '2027-02');
        $this->lancar($beto, '100.00', '2027-02');
        $this->receber($beto, '100.00', '2027-02');

        $aMais = $this->chamar(GetBalanceTool::class, ['member' => 'Beatriz']);
        $this->assertSame(['-R$ 300,00', 'pagou a mais'], [$aMais['saldo'], $aMais['situacao']]);

        $quitado = $this->chamar(GetBalanceTool::class, ['member' => 'Beto']);
        $this->assertSame(['R$ 0,00', 'quitado (saldo zero)'], [$quitado['saldo'], $quitado['situacao']]);

        $vazio = $this->chamar(GetBalanceTool::class, ['member' => (string) $caio->id]);
        $this->assertSame('sem lançamentos nem recebimentos nesse recorte', $vazio['situacao']);
        $this->assertArrayNotHasKey('por_competencia', $vazio);
    }

    public function test_get_balance_de_todos_traz_a_quebra_por_devedor(): void
    {
        $ana = Member::factory()->create(['name' => 'Ana']);
        $beto = Member::factory()->create(['name' => 'Beto']);
        $this->lancar($ana, '10.00', '2027-01');
        $this->lancar($beto, '20.00', '2027-01');
        $this->receber($beto, '5.00', '2027-01');

        $r = $this->chamar(GetBalanceTool::class);

        $this->assertSame('todos os devedores', $r['devedor']);
        $this->assertSame('todas', $r['competencia']);
        $this->assertSame('R$ 25,00', $r['saldo']);
        $this->assertSame(
            [['id' => $ana->id, 'nome' => 'Ana', 'lancamentos' => 'R$ 10,00', 'recebimentos' => 'R$ 0,00', 'saldo' => 'R$ 10,00'],
                ['id' => $beto->id, 'nome' => 'Beto', 'lancamentos' => 'R$ 20,00', 'recebimentos' => 'R$ 5,00', 'saldo' => 'R$ 15,00']],
            $r['por_devedor'],
        );
    }

    public function test_get_balance_descreve_o_periodo(): void
    {
        $this->assertSame('de 01/2027 a 12/2027', $this->chamar(GetBalanceTool::class, ['period_from' => '2027-01', 'period_to' => '2027-12'])['competencia']);
        $this->assertSame('a partir de 01/2027', $this->chamar(GetBalanceTool::class, ['period_from' => '2027-01'])['competencia']);
        $this->assertSame('até 12/2027', $this->chamar(GetBalanceTool::class, ['period_to' => '2027-12'])['competencia']);
    }

    public function test_get_balance_com_devedor_desconhecido_ou_periodo_invertido_devolve_erro(): void
    {
        $this->assertStringContainsString('Não achei devedor chamado "Zacarias"', $this->chamar(GetBalanceTool::class, ['member' => 'Zacarias'])['erro']);
        $this->assertSame('A competência inicial vem depois da final.', $this->chamar(GetBalanceTool::class, ['period_from' => '2027-05', 'period_to' => '2027-01'])['erro']);
        $this->assertStringStartsWith('period_to:', $this->chamar(GetBalanceTool::class, ['period_to' => 'mês que vem'])['erro']);
    }

    public function test_get_balance_corta_a_quebra_por_competencia_em_60_meses(): void
    {
        $bia = Member::factory()->create();

        foreach (range(0, 64) as $mes) {
            $this->lancar($bia, '1.00', CarbonImmutable::parse('2020-01-01')->addMonths($mes)->format('Y-m'));
        }

        $r = $this->chamar(GetBalanceTool::class, ['member' => (string) $bia->id]);

        $this->assertSame('R$ 65,00', $r['saldo']);
        $this->assertCount(60, $r['por_competencia']);
        $this->assertStringContainsString('competências mostra só as primeiras 60 de 65', $r['avisos'][0]);
    }

    // ── list_installments ──────────────────────────────────────────────────────

    public function test_list_installments_separa_passadas_do_mes_e_futuras(): void
    {
        // Parcelas 1/3 em 11/2026, 2/3 em 12/2026 (mês atual) e 3/3 em 01/2027.
        $parcelas = $this->makeGroup(3, '2026-11', Member::factory()->create(['name' => 'Beatriz']), ['value' => '100.00', 'description' => 'Tênis']);

        $r = $this->chamar(ListInstallmentsTool::class, ['group_id' => $parcelas[0]->group_id]);

        $this->assertSame('Beatriz', $r['devedor']);
        $this->assertSame('Tênis', $r['descricao']);
        $this->assertSame($parcelas[0]->group_id, $r['grupo']);
        $this->assertSame('12/2026', $r['mes_atual']);
        $this->assertSame(3, $r['total_de_parcelas']);
        $this->assertSame('R$ 300,00', $r['soma_de_todas']);
        $this->assertSame(['quantidade' => 1, 'soma' => 'R$ 100,00'], $r['antes_do_mes_atual']);
        $this->assertSame(['quantidade' => 2, 'soma' => 'R$ 200,00'], $r['do_mes_atual_em_diante']);
        $this->assertSame(['1/3', '2/3', '3/3'], array_column($r['parcelas'], 'parcela'));
        $this->assertSame(['passada', 'mes_atual', 'futura'], array_column($r['parcelas'], 'situacao'));
        $this->assertSame(['11/2026', '12/2026', '01/2027'], array_column($r['parcelas'], 'competencia'));
        $this->assertStringContainsString('não marca parcela como paga', $r['aviso']);
    }

    public function test_list_installments_por_id_de_uma_parcela_da_mesma_compra(): void
    {
        $parcelas = $this->makeGroup(4, '2027-01');
        $this->makeGroup(2, '2027-01');

        $r = $this->chamar(ListInstallmentsTool::class, ['movement_id' => $parcelas[2]->id]);

        $this->assertSame(4, $r['total_de_parcelas']);
        $this->assertSame(array_map(fn (Movement $m): int => $m->id, $parcelas), array_column($r['parcelas'], 'id'));
        $this->assertSame(['futura', 'futura', 'futura', 'futura'], array_column($r['parcelas'], 'situacao'));
    }

    public function test_list_installments_ordena_pelo_numero_da_parcela(): void
    {
        $parcelas = $this->makeGroup(12, '2027-01');

        $r = $this->chamar(ListInstallmentsTool::class, ['group_id' => $parcelas[0]->group_id]);

        $this->assertSame(['1/12', '2/12', '3/12', '4/12', '5/12', '6/12', '7/12', '8/12', '9/12', '10/12', '11/12', '12/12'], array_column($r['parcelas'], 'parcela'));
    }

    public function test_list_installments_lancamento_sem_grupo_vem_sozinho(): void
    {
        $avulso = $this->lancar(Member::factory()->create(), '10.00', '2025-01', ['group_id' => null, 'installment' => '2/3']);

        $r = $this->chamar(ListInstallmentsTool::class, ['movement_id' => $avulso->id]);

        $this->assertSame(1, $r['total_de_parcelas']);
        $this->assertArrayNotHasKey('grupo', $r);
        $this->assertSame('passada', $r['parcelas'][0]['situacao']);
    }

    public function test_list_installments_lista_ate_60_mas_as_somas_valem_para_todas(): void
    {
        $parcelas = $this->makeGroup(70, '2027-01', null, ['value' => '1.00']);

        $r = $this->chamar(ListInstallmentsTool::class, ['group_id' => $parcelas[0]->group_id]);

        $this->assertSame(70, $r['total_de_parcelas']);
        $this->assertCount(60, $r['parcelas']);
        $this->assertSame('R$ 70,00', $r['soma_de_todas']);
        $this->assertStringContainsString('Mostrando as primeiras 60 de 70 parcelas', $r['aviso']);
    }

    public function test_list_installments_pede_um_id_e_recusa_o_que_nao_existe(): void
    {
        $this->assertSame('Informe movement_id (id de uma parcela) ou group_id (id do grupo).', $this->chamar(ListInstallmentsTool::class)['erro']);
        $this->assertSame('Lançamento #999999 não existe ou foi apagado.', $this->chamar(ListInstallmentsTool::class, ['movement_id' => 999999])['erro']);
        $this->assertSame('Esse grupo não tem lançamentos ativos.', $this->chamar(ListInstallmentsTool::class, ['group_id' => (string) Str::uuid()])['erro']);
        $this->assertSame('Identificador de grupo inválido.', $this->chamar(ListInstallmentsTool::class, ['group_id' => 'tenis'])['erro']);
    }

    // ── query_receipts ─────────────────────────────────────────────────────────

    public function test_query_receipts_devolve_linhas_total_e_soma(): void
    {
        $bia = Member::factory()->create(['name' => 'Beatriz']);
        $beto = Member::factory()->create(['name' => 'Beto']);
        $r1 = $this->receber($bia, '30.00', '2027-01', ['date_receipt' => '2027-02-05', 'description' => 'Pix']);
        $this->receber($bia, '20.00', '2027-02');
        $this->receber($beto, '999.00', '2027-01');

        $r = $this->chamar(QueryReceiptsTool::class, ['member' => 'Beatriz']);

        $this->assertSame(["devedor: Beatriz (#{$bia->id})"], $r['filtros']);
        $this->assertSame(2, $r['total_de_recebimentos']);
        $this->assertSame('R$ 50,00', $r['soma_de_todos']);
        $this->assertSame(
            ['id' => $r1->id, 'devedor' => 'Beatriz', 'valor' => 'R$ 30,00', 'competencia' => '01/2027', 'data_recebimento' => '05/02/2027', 'descricao' => 'Pix'],
            collect($r['recebimentos'])->firstWhere('id', $r1->id),
        );
        $this->assertSame(['02/2027', '01/2027'], array_column($r['recebimentos'], 'competencia'), 'do mais novo ao mais antigo');
    }

    public function test_query_receipts_filtra_por_data_e_limite(): void
    {
        $bia = Member::factory()->create();

        foreach (['2027-01-10', '2027-01-20', '2027-02-01'] as $data) {
            $this->receber($bia, '10.00', '2027-01', ['date_receipt' => $data]);
        }

        $r = $this->chamar(QueryReceiptsTool::class, ['date_from' => '01/01/2027', 'date_to' => '31/01/2027', 'limit' => 1]);

        $this->assertContains('data do recebimento de 01/01/2027 a 31/01/2027', $r['filtros']);
        $this->assertSame(2, $r['total_de_recebimentos']);
        $this->assertSame('R$ 20,00', $r['soma_de_todos']);
        $this->assertSame(1, $r['mostrando']);
        $this->assertStringContainsString('Mostrando 1 de 2', $r['aviso']);
    }

    public function test_query_receipts_nao_mostra_apagados_e_valida_argumentos(): void
    {
        $bia = Member::factory()->create();
        $this->receber($bia, '10.00', '2027-01');
        Receipt::factory()->deleted()->create(['member_id' => $bia->id, 'value' => '999.00', 'period' => '2027-01']);

        $this->assertSame('R$ 10,00', $this->chamar(QueryReceiptsTool::class)['soma_de_todos']);
        $this->assertSame(['nenhum (todos os recebimentos)'], $this->chamar(QueryReceiptsTool::class)['filtros']);
        $this->assertSame('O valor mínimo é maior que o máximo.', $this->chamar(QueryReceiptsTool::class, ['min_value' => '10', 'max_value' => '5'])['erro']);
        $this->assertStringStartsWith('date_from:', $this->chamar(QueryReceiptsTool::class, ['date_from' => 'ontem'])['erro']);
    }
}
