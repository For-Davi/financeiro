<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\AggregateTool;
use App\Ai\Tools\FindEntitiesTool;
use App\Ai\Tools\QueryMovementsTool;
use App\Domain\Enums\OriginKind;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Ai\Tools\Concerns\CallsTools;
use Tests\TestCase;

/**
 * `find_entities`, `query_movements` e `aggregate` (F3-03), do jeito que o SDK as chama. Roda no banco
 * financeiro_test (ver a trava em Tests\TestCase). Só nomes fictícios.
 */
class MovementToolsTest extends TestCase
{
    use CallsTools;
    use RefreshDatabase;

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

    // ── find_entities ──────────────────────────────────────────────────────────

    public function test_find_entities_exato(): void
    {
        $bia = Member::factory()->create(['name' => 'Beatriz', 'aliases' => ['Bia']]);
        Member::factory()->create(['name' => 'Fulano']);

        $r = $this->chamar(FindEntitiesTool::class, ['kind' => 'member', 'query' => 'bia']);

        $this->assertSame('devedor', $r['tipo']);
        $this->assertSame('exato', $r['resultado']);
        $this->assertSame([$bia->id], array_column($r['candidatos'], 'id'));
        $this->assertSame('Bia', $r['candidatos'][0]['apelido_que_casou']);
        $this->assertStringContainsString('use o id', $r['orientacao']);
    }

    public function test_find_entities_ambiguo_manda_perguntar(): void
    {
        Member::factory()->create(['name' => 'Ana']);
        Member::factory()->create(['name' => 'Ana']);

        $r = $this->chamar(FindEntitiesTool::class, ['kind' => 'member', 'query' => 'ana']);

        $this->assertSame('ambiguo', $r['resultado']);
        $this->assertCount(2, $r['candidatos']);
        $this->assertStringContainsString('pergunte ao usuário', $r['orientacao']);
    }

    public function test_find_entities_parecido_nao_vira_exato(): void
    {
        Member::factory()->create(['name' => 'Beatriz']);

        $r = $this->chamar(FindEntitiesTool::class, ['kind' => 'member', 'query' => 'beatris']);

        $this->assertSame('parecido', $r['resultado']);
        $this->assertSame('Beatriz', $r['candidatos'][0]['nome']);
        $this->assertStringContainsString('confirmar', $r['orientacao']);
    }

    public function test_find_entities_nenhum_manda_oferecer_criar(): void
    {
        $r = $this->chamar(FindEntitiesTool::class, ['kind' => 'category', 'query' => 'Farmácia']);

        $this->assertSame('nenhum', $r['resultado']);
        $this->assertSame([], $r['candidatos']);
        $this->assertStringContainsString('ofereça criar', $r['orientacao']);
    }

    public function test_find_entities_de_origem_traz_tipo_vencimento_e_titular_e_marca_arquivada(): void
    {
        $dono = Member::factory()->create(['name' => 'Carlos']);
        $nubank = Origin::factory()->for($dono)->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);
        Origin::factory()->archived()->create(['name' => 'Cartão velho', 'payday' => null]);

        $r = $this->chamar(FindEntitiesTool::class, ['kind' => 'origin', 'query' => 'nubank']);

        $this->assertSame($nubank->id, $r['candidatos'][0]['id']);
        $this->assertSame('cartão', $r['candidatos'][0]['tipo_da_origem']);
        $this->assertSame(10, $r['candidatos'][0]['vencimento_dia']);
        $this->assertSame('Carlos', $r['candidatos'][0]['titular']);
        $this->assertArrayNotHasKey('arquivado', $r['candidatos'][0]);

        $velho = $this->chamar(FindEntitiesTool::class, ['kind' => 'origin', 'query' => 'cartão velho']);

        $this->assertTrue($velho['candidatos'][0]['arquivado']);
        $this->assertArrayNotHasKey('vencimento_dia', $velho['candidatos'][0]);
    }

    public function test_find_entities_pede_kind_valido_e_query(): void
    {
        $this->assertStringContainsString('kind é obrigatório', $this->chamar(FindEntitiesTool::class, ['query' => 'ana'])['erro']);
        $this->assertStringContainsString('kind deve ser um destes: member, origin, category', $this->chamar(FindEntitiesTool::class, ['kind' => 'pessoa', 'query' => 'ana'])['erro']);
        $this->assertStringContainsString('query é obrigatório', $this->chamar(FindEntitiesTool::class, ['kind' => 'member', 'query' => '  '])['erro']);
    }

    // ── query_movements ────────────────────────────────────────────────────────

    public function test_query_movements_devolve_linhas_total_e_soma(): void
    {
        $bia = Member::factory()->create(['name' => 'Beatriz']);
        $nubank = Origin::factory()->create(['name' => 'Nubank']);
        $mercado = Category::factory()->create(['name' => 'Mercado']);
        $m = $this->lancar($bia, '10.00', '2027-01', [
            'origin_id' => $nubank->id, 'category_id' => $mercado->id, 'date_buy' => '2026-12-10', 'installment' => '1/1', 'description' => 'Arroz',
        ]);
        $this->lancar($bia, '5.50', '2027-02');

        $r = $this->chamar(QueryMovementsTool::class, ['member' => 'beatriz']);

        $this->assertSame(["devedor: Beatriz (#{$bia->id})"], $r['filtros']);
        $this->assertSame(2, $r['total_de_lancamentos']);
        $this->assertSame('R$ 15,50', $r['soma_de_todos']);
        $this->assertSame(2, $r['mostrando']);
        $this->assertArrayNotHasKey('aviso', $r);

        $linha = collect($r['lancamentos'])->firstWhere('id', $m->id);
        $this->assertSame([
            'id' => $m->id, 'devedor' => 'Beatriz', 'origem' => 'Nubank', 'categoria' => 'Mercado', 'valor' => 'R$ 10,00',
            'data_compra' => '10/12/2026', 'competencia' => '01/2027', 'parcela' => '1/1', 'descricao' => 'Arroz',
        ], $linha);
    }

    public function test_query_movements_omite_campos_vazios(): void
    {
        $this->lancar(Member::factory()->create(['name' => 'Beatriz']), '10.00', '2027-01', ['date_buy' => null, 'installment' => null]);

        $linha = $this->chamar(QueryMovementsTool::class)['lancamentos'][0];

        foreach (['origem', 'categoria', 'data_compra', 'parcela', 'descricao'] as $campo) {
            $this->assertArrayNotHasKey($campo, $linha);
        }
    }

    public function test_query_movements_sem_filtro_diz_que_nao_filtrou(): void
    {
        $this->assertSame(['nenhum (todos os lançamentos)'], $this->chamar(QueryMovementsTool::class)['filtros']);
    }

    public function test_query_movements_com_limite_avisa_e_a_soma_vale_para_todos(): void
    {
        $bia = Member::factory()->create();

        foreach (['1.00', '2.00', '3.00'] as $valor) {
            $this->lancar($bia, $valor, '2027-01');
        }

        $r = $this->chamar(QueryMovementsTool::class, ['limit' => 2, 'order' => 'value_desc']);

        $this->assertSame(3, $r['total_de_lancamentos']);
        $this->assertSame('R$ 6,00', $r['soma_de_todos']);
        $this->assertSame(['R$ 3,00', 'R$ 2,00'], array_column($r['lancamentos'], 'valor'));
        $this->assertStringContainsString('Mostrando 2 de 3', $r['aviso']);
    }

    public function test_query_movements_filtra_por_competencia_valor_texto_e_grupo(): void
    {
        $bia = Member::factory()->create();
        $alvo = $this->lancar($bia, '50.00', '2027-02', ['description' => 'Tênis de corrida']);
        $this->lancar($bia, '50.00', '2027-03', ['description' => 'Tênis de corrida']);
        $this->lancar($bia, '9.00', '2027-02', ['description' => 'Tênis de corrida']);
        $this->lancar($bia, '50.00', '2027-02', ['description' => 'Mercado']);

        $r = $this->chamar(QueryMovementsTool::class, [
            'period_from' => '2027-02', 'period_to' => '01/2027', 'min_value' => '10',
        ]);
        $this->assertSame('A competência inicial vem depois da final.', $r['erro']);

        $r = $this->chamar(QueryMovementsTool::class, [
            'period_from' => '2027-02', 'period_to' => '2027-02', 'min_value' => '10', 'text' => 'TENIS',
        ]);

        $this->assertSame([$alvo->id], array_column($r['lancamentos'], 'id'));
        $this->assertContains('competência 02/2027', $r['filtros']);

        $grupo = $this->chamar(QueryMovementsTool::class, ['installment_group' => $alvo->group_id]);
        $this->assertSame([$alvo->id], array_column($grupo['lancamentos'], 'id'));
    }

    public function test_query_movements_com_nome_ambiguo_ou_invalido_devolve_erro_e_nao_dados(): void
    {
        Member::factory()->create(['name' => 'Ana']);
        Member::factory()->create(['name' => 'Ana']);

        $ambiguo = $this->chamar(QueryMovementsTool::class, ['member' => 'Ana']);
        $this->assertSame(['erro'], array_keys($ambiguo));
        $this->assertStringContainsString('Mais de um cadastro de devedor', $ambiguo['erro']);

        $this->assertStringContainsString('order deve ser um destes', $this->chamar(QueryMovementsTool::class, ['order' => 'x'])['erro']);
        $this->assertStringStartsWith('date_buy_to:', $this->chamar(QueryMovementsTool::class, ['date_buy_to' => '2027-13-45'])['erro']);
    }

    public function test_query_movements_nao_mostra_apagados(): void
    {
        $bia = Member::factory()->create();
        $this->lancar($bia, '10.00', '2027-01');
        Movement::factory()->deleted()->create(['member_id' => $bia->id, 'value' => '999.00', 'period' => '2027-01']);

        $r = $this->chamar(QueryMovementsTool::class);

        $this->assertSame(1, $r['total_de_lancamentos']);
        $this->assertSame('R$ 10,00', $r['soma_de_todos']);
    }

    // ── aggregate ──────────────────────────────────────────────────────────────

    public function test_aggregate_sem_grupo_so_devolve_o_total_geral(): void
    {
        $bia = Member::factory()->create();
        $this->lancar($bia, '10.00', '2027-01');
        $this->lancar($bia, '20.00', '2027-01');
        $this->lancar($bia, '0.01', '2027-01');

        $soma = $this->chamar(AggregateTool::class, ['metric' => 'sum']);
        $this->assertSame('soma', $soma['metrica']);
        $this->assertSame(['soma' => 'R$ 30,01', 'quantidade' => 3], $soma['total_geral']);
        $this->assertArrayNotHasKey('grupos', $soma);

        $this->assertSame(['quantidade' => 3], $this->chamar(AggregateTool::class, ['metric' => 'count'])['total_geral']);
        $this->assertSame(['media' => 'R$ 10,00', 'quantidade' => 3], $this->chamar(AggregateTool::class, ['metric' => 'avg'])['total_geral']);
    }

    public function test_aggregate_total_da_fatura_do_nubank_em_janeiro(): void
    {
        $bia = Member::factory()->create();
        $nubank = Origin::factory()->create(['name' => 'Nubank']);
        $itau = Origin::factory()->create(['name' => 'Itaú']);
        $this->lancar($bia, '100.00', '2027-01', ['origin_id' => $nubank->id]);
        $this->lancar($bia, '40.00', '2027-01', ['origin_id' => $nubank->id]);
        $this->lancar($bia, '7.00', '2027-02', ['origin_id' => $nubank->id]);
        $this->lancar($bia, '999.00', '2027-01', ['origin_id' => $itau->id]);

        $r = $this->chamar(AggregateTool::class, [
            'metric' => 'sum', 'group_by' => 'origin', 'origin' => 'nubank', 'period_from' => '2027-01', 'period_to' => '2027-01',
        ]);

        $this->assertSame('origem', $r['agrupado_por']);
        $this->assertSame(1, $r['total_de_grupos']);
        $this->assertSame([['id' => $nubank->id, 'nome' => 'Nubank', 'soma' => 'R$ 140,00', 'quantidade' => 2]], $r['grupos']);
        $this->assertSame('R$ 140,00', $r['total_geral']['soma']);
    }

    public function test_aggregate_por_devedor_ordena_pela_metrica_pedida(): void
    {
        $ana = Member::factory()->create(['name' => 'Ana']);
        $beto = Member::factory()->create(['name' => 'Beto']);
        $this->lancar($ana, '1000.00', '2027-01');
        foreach (range(1, 3) as $_) {
            $this->lancar($beto, '10.00', '2027-01');
        }
        $this->lancar(null, '5000.00', '2027-01');

        $porSoma = $this->chamar(AggregateTool::class, ['metric' => 'sum', 'group_by' => 'member']);
        $this->assertSame(['Ana', 'Beto', 'sem devedor'], array_column($porSoma['grupos'], 'nome'));

        $porContagem = $this->chamar(AggregateTool::class, ['metric' => 'count', 'group_by' => 'member']);
        $this->assertSame(['Beto', 'Ana', 'sem devedor'], array_column($porContagem['grupos'], 'nome'), 'quem tem mais lançamentos primeiro; "sem" por último');
        $this->assertSame([3, 1, 1], array_column($porContagem['grupos'], 'quantidade'));
        $this->assertArrayNotHasKey('soma', $porContagem['grupos'][0]);

        $porMedia = $this->chamar(AggregateTool::class, ['metric' => 'avg', 'group_by' => 'member']);
        $this->assertSame(['Ana', 'Beto', 'sem devedor'], array_column($porMedia['grupos'], 'nome'));
        $this->assertSame('R$ 10,00', $porMedia['grupos'][1]['media']);
        $this->assertArrayNotHasKey('id', $porMedia['grupos'][2], 'sem devedor não tem id');
    }

    public function test_aggregate_por_competencia_e_por_vencimento(): void
    {
        $bia = Member::factory()->create();
        $dia10 = Origin::factory()->create(['payday' => 10]);
        $lote = Origin::factory()->batch()->create();
        $this->lancar($bia, '1.00', '2027-02', ['origin_id' => $dia10->id]);
        $this->lancar($bia, '2.00', '2027-01', ['origin_id' => $lote->id]);
        $this->lancar($bia, '4.00', '2027-01');

        $porMes = $this->chamar(AggregateTool::class, ['metric' => 'sum', 'group_by' => 'period']);
        $this->assertSame('competência', $porMes['agrupado_por']);
        $this->assertSame([['competencia' => '01/2027', 'soma' => 'R$ 6,00', 'quantidade' => 2], ['competencia' => '02/2027', 'soma' => 'R$ 1,00', 'quantidade' => 1]], $porMes['grupos']);

        $porDia = $this->chamar(AggregateTool::class, ['metric' => 'sum', 'group_by' => 'payday']);
        $this->assertSame(['dia 10', 'sem vencimento'], array_column($porDia['grupos'], 'vencimento'));
    }

    public function test_aggregate_corta_em_50_grupos_mas_o_total_geral_vale_para_todos(): void
    {
        foreach (range(1, 52) as $n) {
            $this->lancar(Member::factory()->create(['name' => sprintf('Devedor %02d', $n)]), '1.00', '2027-01');
        }

        $r = $this->chamar(AggregateTool::class, ['metric' => 'sum', 'group_by' => 'member']);

        $this->assertSame(52, $r['total_de_grupos']);
        $this->assertCount(50, $r['grupos']);
        $this->assertSame('R$ 52,00', $r['total_geral']['soma']);
        $this->assertStringContainsString('primeiros 50 de 52', $r['aviso']);
    }

    public function test_aggregate_pede_metrica_e_agrupamento_validos(): void
    {
        $this->assertStringContainsString('metric é obrigatório', $this->chamar(AggregateTool::class)['erro']);
        $this->assertStringContainsString('metric deve ser um destes: sum, count, avg', $this->chamar(AggregateTool::class, ['metric' => 'soma'])['erro']);
        $this->assertStringContainsString('group_by deve ser um destes', $this->chamar(AggregateTool::class, ['metric' => 'sum', 'group_by' => 'cor'])['erro']);
    }
}
