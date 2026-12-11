<?php

namespace Tests\Feature\Domain\Queries;

use App\Domain\Actions\ActionException;
use App\Domain\Queries\AggregateBy;
use App\Domain\Queries\MovementFilter;
use App\Domain\Queries\MovementOrder;
use App\Domain\Queries\MovementReader;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Feature\Domain\Actions\Concerns\MakesMovementGroups;
use Tests\TestCase;

/**
 * Consultas de lançamentos (F3-03): filtros, ordem, limite, soma por grupo e parcelas de uma compra.
 * Roda no banco financeiro_test (ver a trava em Tests\TestCase). Só nomes fictícios.
 */
class MovementReaderTest extends TestCase
{
    use MakesMovementGroups;
    use RefreshDatabase;

    private MovementReader $leitor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leitor = app(MovementReader::class);
    }

    /**
     * Um lançamento sem origem, categoria nem descrição, salvo o que `$extra` disser.
     *
     * @param  array<string, mixed>  $extra
     */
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

    /** @return list<int> */
    private function ids(array $linhas): array
    {
        return array_map(fn (Movement $m): int => $m->id, $linhas);
    }

    private function buscar(MovementFilter $filtro = new MovementFilter, MovementOrder $ordem = MovementOrder::PeriodAsc, int $limite = 25): array
    {
        return $this->ids($this->leitor->search($filtro, $ordem, $limite)->rows);
    }

    // ── busca: filtros ─────────────────────────────────────────────────────────

    public function test_sem_filtro_traz_tudo_menos_os_apagados(): void
    {
        $ana = Member::factory()->create();
        $a = $this->lancar($ana, '10.00', '2027-01');
        $b = $this->lancar($ana, '20.00', '2027-02');
        Movement::factory()->deleted()->create(['member_id' => $ana->id, 'value' => '999.00', 'period' => '2027-01']);

        $pagina = $this->leitor->search(new MovementFilter, MovementOrder::PeriodAsc);

        $this->assertSame([$a->id, $b->id], $this->ids($pagina->rows));
        $this->assertSame(2, $pagina->total);
        $this->assertSame('30.00', $pagina->sum->amount());
    }

    public function test_filtra_por_devedor_origem_e_categoria_juntos(): void
    {
        $ana = Member::factory()->create();
        $beto = Member::factory()->create();
        $nubank = Origin::factory()->create();
        $itau = Origin::factory()->create();
        $mercado = Category::factory()->create();
        $saude = Category::factory()->create();

        $alvo = $this->lancar($ana, '10.00', '2027-01', ['origin_id' => $nubank->id, 'category_id' => $mercado->id]);
        $this->lancar($ana, '10.00', '2027-01', ['origin_id' => $itau->id, 'category_id' => $mercado->id]);
        $this->lancar($ana, '10.00', '2027-01', ['origin_id' => $nubank->id, 'category_id' => $saude->id]);
        $this->lancar($beto, '10.00', '2027-01', ['origin_id' => $nubank->id, 'category_id' => $mercado->id]);

        $this->assertSame([$alvo->id], $this->buscar(new MovementFilter(memberId: $ana->id, originId: $nubank->id, categoryId: $mercado->id)));
        $this->assertCount(3, $this->buscar(new MovementFilter(originId: $nubank->id)));
        $this->assertCount(3, $this->buscar(new MovementFilter(categoryId: $mercado->id)));
    }

    public function test_competencia_tem_limites_inclusivos_e_nao_olha_a_data_da_compra(): void
    {
        $ana = Member::factory()->create();
        $dez = $this->lancar($ana, '1.00', '2026-12', ['date_buy' => '2027-01-15']);
        $jan = $this->lancar($ana, '1.00', '2027-01', ['date_buy' => '2026-12-10']);
        $fev = $this->lancar($ana, '1.00', '2027-02');
        $mar = $this->lancar($ana, '1.00', '2027-03');

        $this->assertSame([$jan->id, $fev->id], $this->buscar(new MovementFilter(periodFrom: Period::of(2027, 1), periodTo: Period::of(2027, 2))));
        $this->assertSame([$dez->id, $jan->id], $this->buscar(new MovementFilter(periodTo: Period::of(2027, 1))));
        $this->assertSame([$fev->id, $mar->id], $this->buscar(new MovementFilter(periodFrom: Period::of(2027, 2))));
    }

    public function test_data_da_compra_tem_limites_inclusivos_e_ignora_quem_nao_tem_data(): void
    {
        $ana = Member::factory()->create();
        $a = $this->lancar($ana, '1.00', '2027-01', ['date_buy' => '2026-12-09']);
        $b = $this->lancar($ana, '1.00', '2027-01', ['date_buy' => '2026-12-10']);
        $c = $this->lancar($ana, '1.00', '2027-01', ['date_buy' => '2026-12-11']);
        $semData = $this->lancar($ana, '1.00', '2027-01', ['date_buy' => null]);

        $filtro = new MovementFilter(dateBuyFrom: CarbonImmutable::parse('2026-12-10'), dateBuyTo: CarbonImmutable::parse('2026-12-11'));

        $this->assertEqualsCanonicalizing([$b->id, $c->id], $this->buscar($filtro));
        $this->assertNotContains($semData->id, $this->buscar($filtro));
        $this->assertNotContains($a->id, $this->buscar($filtro));
    }

    public function test_valor_minimo_e_maximo_sao_exatos_ao_centavo(): void
    {
        $ana = Member::factory()->create();
        $baixo = $this->lancar($ana, '9.99', '2027-01');
        $dez = $this->lancar($ana, '10.00', '2027-01');
        $meio = $this->lancar($ana, '10.01', '2027-01');
        $alto = $this->lancar($ana, '20.00', '2027-01');
        $acima = $this->lancar($ana, '20.01', '2027-01');

        $this->assertEqualsCanonicalizing([$dez->id, $meio->id, $alto->id], $this->buscar(new MovementFilter(minValue: Money::of('10.00'), maxValue: Money::of('20.00'))));
        $this->assertEqualsCanonicalizing([$meio->id, $alto->id, $acima->id], $this->buscar(new MovementFilter(minValue: Money::of('10.01'))));
        $this->assertEqualsCanonicalizing([$baixo->id, $dez->id], $this->buscar(new MovementFilter(maxValue: Money::of('10'))));
    }

    public function test_texto_procura_na_descricao_sem_ligar_para_acento_nem_caixa(): void
    {
        $ana = Member::factory()->create();
        $tenis = $this->lancar($ana, '1.00', '2027-01', ['description' => 'Tênis de corrida']);
        $this->lancar($ana, '1.00', '2027-01', ['description' => 'Mercado']);
        $this->lancar($ana, '1.00', '2027-01', ['description' => null]);

        $this->assertSame([$tenis->id], $this->buscar(new MovementFilter(text: 'TENIS')));
        $this->assertSame([$tenis->id], $this->buscar(new MovementFilter(text: 'corrida')));
        $this->assertSame([], $this->buscar(new MovementFilter(text: 'sapato')));
        $this->assertCount(3, $this->buscar(new MovementFilter(text: '   ')), 'texto em branco não filtra');
    }

    public function test_porcento_e_sublinhado_do_texto_valem_como_letras(): void
    {
        $ana = Member::factory()->create();
        $porcento = $this->lancar($ana, '1.00', '2027-01', ['description' => 'Desconto de 100% do vale']);
        $this->lancar($ana, '1.00', '2027-01', ['description' => 'Desconto de 1000 reais']);
        $sublinhado = $this->lancar($ana, '1.00', '2027-01', ['description' => 'arquivo_final']);
        $this->lancar($ana, '1.00', '2027-01', ['description' => 'arquivoXfinal']);

        $this->assertSame([$porcento->id], $this->buscar(new MovementFilter(text: '100%')));
        $this->assertSame([$sublinhado->id], $this->buscar(new MovementFilter(text: 'arquivo_final')));
        // O `%` sozinho não é "qualquer coisa": só acha quem tem um `%` de verdade.
        $this->assertSame([$porcento->id], $this->buscar(new MovementFilter(text: '%')));
    }

    public function test_filtra_pelo_grupo_da_compra(): void
    {
        $parcelas = $this->makeGroup(3);
        $this->makeGroup(2);

        $this->assertEqualsCanonicalizing($this->ids($parcelas), $this->buscar(new MovementFilter(groupId: $parcelas[0]->group_id)));
    }

    // ── busca: ordem, limite, total ────────────────────────────────────────────

    public function test_ordens(): void
    {
        $ana = Member::factory()->create();
        $a = $this->lancar($ana, '30.00', '2027-02', ['date_buy' => '2026-12-01']);
        $b = $this->lancar($ana, '10.00', '2027-03', ['date_buy' => '2026-12-20']);
        $c = $this->lancar($ana, '20.00', '2027-01', ['date_buy' => '2026-12-10']);

        $caso = fn (MovementOrder $ordem): array => $this->buscar(ordem: $ordem);

        $this->assertSame([$c->id, $a->id, $b->id], $caso(MovementOrder::PeriodAsc));
        $this->assertSame([$b->id, $a->id, $c->id], $caso(MovementOrder::PeriodDesc));
        $this->assertSame([$a->id, $c->id, $b->id], $caso(MovementOrder::DateBuyAsc));
        $this->assertSame([$b->id, $c->id, $a->id], $caso(MovementOrder::DateBuyDesc));
        $this->assertSame([$b->id, $c->id, $a->id], $caso(MovementOrder::ValueAsc));
        $this->assertSame([$a->id, $c->id, $b->id], $caso(MovementOrder::ValueDesc));
    }

    public function test_empate_na_ordem_desempata_pelo_id(): void
    {
        $ana = Member::factory()->create();
        $a = $this->lancar($ana, '10.00', '2027-01', ['date_buy' => '2026-12-10']);
        $b = $this->lancar($ana, '10.00', '2027-01', ['date_buy' => '2026-12-10']);

        $this->assertSame([$a->id, $b->id], $this->buscar(ordem: MovementOrder::ValueAsc));
        $this->assertSame([$b->id, $a->id], $this->buscar(ordem: MovementOrder::DateBuyDesc));
    }

    public function test_o_limite_corta_a_lista_mas_o_total_e_a_soma_sao_de_todos(): void
    {
        $ana = Member::factory()->create();

        foreach (['1.00', '2.00', '3.00', '4.00', '5.00'] as $valor) {
            $this->lancar($ana, $valor, '2027-01');
        }

        $pagina = $this->leitor->search(new MovementFilter, MovementOrder::ValueDesc, 2);

        $this->assertCount(2, $pagina->rows);
        $this->assertSame(['5.00', '4.00'], array_map(fn (Movement $m) => $m->value, $pagina->rows));
        $this->assertSame(5, $pagina->total);
        $this->assertSame('15.00', $pagina->sum->amount());
        $this->assertTrue($pagina->isTruncated());
        $this->assertSame(2, $pagina->limit);
    }

    public function test_limite_fora_da_faixa_e_corrigido(): void
    {
        $this->lancar(Member::factory()->create(), '1.00', '2027-01');

        $this->assertSame(1, $this->leitor->search(new MovementFilter, limit: 0)->limit);
        $this->assertSame(1, $this->leitor->search(new MovementFilter, limit: -5)->limit);
        $this->assertSame(MovementReader::MAX_LIMIT, $this->leitor->search(new MovementFilter, limit: 100000)->limit);
        $this->assertFalse($this->leitor->search(new MovementFilter)->isTruncated());
    }

    public function test_sem_resultado_o_total_e_zero(): void
    {
        $pagina = $this->leitor->search(new MovementFilter(memberId: 999));

        $this->assertSame([], $pagina->rows);
        $this->assertSame(0, $pagina->total);
        $this->assertSame('0.00', $pagina->sum->amount());
        $this->assertFalse($pagina->isTruncated());
    }

    public function test_as_linhas_vem_com_devedor_origem_e_categoria_carregados(): void
    {
        $ana = Member::factory()->create(['name' => 'Ana']);
        $nubank = Origin::factory()->create(['name' => 'Nubank']);
        $mercado = Category::factory()->create(['name' => 'Mercado']);
        $this->lancar($ana, '10.00', '2027-01', ['origin_id' => $nubank->id, 'category_id' => $mercado->id]);

        $linha = $this->leitor->search(new MovementFilter)->rows[0];

        $this->assertTrue($linha->relationLoaded('member') && $linha->relationLoaded('origin') && $linha->relationLoaded('category'));
        $this->assertSame(['Ana', 'Nubank', 'Mercado'], [$linha->member->name, $linha->origin->name, $linha->category->name]);
    }

    public function test_devedor_arquivado_continua_aparecendo_na_busca(): void
    {
        $velho = Member::factory()->archived()->create(['name' => 'Antigo']);
        $this->lancar($velho, '10.00', '2025-01');

        $linha = $this->leitor->search(new MovementFilter(memberId: $velho->id))->rows[0];

        $this->assertSame('Antigo', $linha->member->name);
    }

    // ── agregação ──────────────────────────────────────────────────────────────

    public function test_sem_grupo_devolve_uma_linha_com_o_total(): void
    {
        $ana = Member::factory()->create();
        $this->lancar($ana, '10.00', '2027-01');
        $this->lancar($ana, '20.00', '2027-02');
        $this->lancar($ana, '0.01', '2027-02');

        $linhas = $this->leitor->aggregate(new MovementFilter);

        $this->assertCount(1, $linhas);
        $this->assertNull($linhas[0]->key);
        $this->assertSame('30.01', $linhas[0]->sum->amount());
        $this->assertSame(3, $linhas[0]->count);
        $this->assertSame('10.00', $linhas[0]->average()->amount());
    }

    public function test_sem_grupo_e_sem_lancamentos_devolve_zero_e_nao_lista_vazia(): void
    {
        $linhas = $this->leitor->aggregate(new MovementFilter(memberId: 999));

        $this->assertCount(1, $linhas);
        $this->assertSame('0.00', $linhas[0]->sum->amount());
        $this->assertSame(0, $linhas[0]->count);
    }

    public function test_agrupado_e_sem_lancamentos_devolve_lista_vazia(): void
    {
        $this->assertSame([], $this->leitor->aggregate(new MovementFilter, AggregateBy::Member));
    }

    public function test_por_devedor_ordena_pela_maior_soma_e_deixa_sem_devedor_por_ultimo(): void
    {
        $zeca = Member::factory()->create(['name' => 'Zeca']);
        $ana = Member::factory()->create(['name' => 'Ana']);
        $bia = Member::factory()->create(['name' => 'Bia']);
        $this->lancar($zeca, '100.00', '2027-01');
        $this->lancar($ana, '50.00', '2027-01');
        $this->lancar($ana, '50.00', '2027-02');
        $this->lancar($bia, '100.00', '2027-01');
        $this->lancar(null, '1000.00', '2027-01');

        $linhas = $this->leitor->aggregate(new MovementFilter, AggregateBy::Member);

        // Ana (100,00 em 2) empata com Bia e Zeca (100,00): desempata pelo nome. "Sem devedor" fecha.
        $this->assertSame(['Ana', 'Bia', 'Zeca', null], array_map(fn ($l) => $l->label, $linhas));
        $this->assertSame([$ana->id, $bia->id, $zeca->id, null], array_map(fn ($l) => $l->key, $linhas));
        $this->assertSame(2, $linhas[0]->count);
        $this->assertSame('1000.00', $linhas[3]->sum->amount());
    }

    public function test_por_origem_inclui_sem_origem_e_nao_perde_centavo(): void
    {
        $ana = Member::factory()->create();
        $nubank = Origin::factory()->create(['name' => 'Nubank']);
        $itau = Origin::factory()->create(['name' => 'Itaú']);
        $this->lancar($ana, '33.33', '2027-01', ['origin_id' => $nubank->id]);
        $this->lancar($ana, '33.33', '2027-02', ['origin_id' => $nubank->id]);
        $this->lancar($ana, '33.34', '2027-03', ['origin_id' => $nubank->id]);
        $this->lancar($ana, '5.00', '2027-01', ['origin_id' => $itau->id]);
        $this->lancar($ana, '7.00', '2027-01');

        $linhas = $this->leitor->aggregate(new MovementFilter, AggregateBy::Origin);

        $this->assertSame(['Nubank', 'Itaú', null], array_map(fn ($l) => $l->label, $linhas));
        $this->assertSame(['100.00', '5.00', '7.00'], array_map(fn ($l) => $l->sum->amount(), $linhas));
        $this->assertSame([3, 1, 1], array_map(fn ($l) => $l->count, $linhas));
    }

    public function test_por_categoria(): void
    {
        $ana = Member::factory()->create();
        $mercado = Category::factory()->create(['name' => 'Mercado']);
        $this->lancar($ana, '10.00', '2027-01', ['category_id' => $mercado->id]);
        $this->lancar($ana, '4.00', '2027-01');

        $linhas = $this->leitor->aggregate(new MovementFilter, AggregateBy::Category);

        $this->assertSame(['Mercado', null], array_map(fn ($l) => $l->label, $linhas));
        $this->assertSame(['10.00', '4.00'], array_map(fn ($l) => $l->sum->amount(), $linhas));
    }

    public function test_por_competencia_do_mais_antigo_ao_mais_novo(): void
    {
        $ana = Member::factory()->create();
        $this->lancar($ana, '3.00', '2027-03');
        $this->lancar($ana, '1.00', '2026-12');
        $this->lancar($ana, '2.00', '2027-01');
        $this->lancar($ana, '2.00', '2027-01');

        $linhas = $this->leitor->aggregate(new MovementFilter, AggregateBy::Period);

        $this->assertSame(['2026-12', '2027-01', '2027-03'], array_map(fn ($l) => $l->key, $linhas));
        $this->assertSame(['1.00', '4.00', '3.00'], array_map(fn ($l) => $l->sum->amount(), $linhas));
        $this->assertSame('2.00', $linhas[1]->average()->amount());
        $this->assertNull($linhas[0]->label);
    }

    public function test_por_vencimento_junta_origens_do_mesmo_dia_e_deixa_sem_vencimento_por_ultimo(): void
    {
        $ana = Member::factory()->create();
        $dia10 = Origin::factory()->create(['payday' => 10]);
        $outroDia10 = Origin::factory()->create(['payday' => 10]);
        $dia5 = Origin::factory()->create(['payday' => 5]);
        $lote = Origin::factory()->batch()->create();

        $this->lancar($ana, '1.00', '2027-01', ['origin_id' => $dia10->id]);
        $this->lancar($ana, '2.00', '2027-01', ['origin_id' => $outroDia10->id]);
        $this->lancar($ana, '4.00', '2027-01', ['origin_id' => $dia5->id]);
        $this->lancar($ana, '8.00', '2027-01', ['origin_id' => $lote->id]);
        $this->lancar($ana, '16.00', '2027-01');

        $linhas = $this->leitor->aggregate(new MovementFilter, AggregateBy::Payday);

        // Dia 5 antes do dia 10 (número, não texto); lote e "sem origem" são os dois "sem vencimento".
        $this->assertSame([5, 10, null], array_map(fn ($l) => $l->key, $linhas));
        $this->assertSame(['4.00', '3.00', '24.00'], array_map(fn ($l) => $l->sum->amount(), $linhas));
        $this->assertSame([1, 2, 2], array_map(fn ($l) => $l->count, $linhas));
    }

    public function test_o_filtro_vale_antes_de_agrupar(): void
    {
        $ana = Member::factory()->create(['name' => 'Ana']);
        $beto = Member::factory()->create(['name' => 'Beto']);
        $nubank = Origin::factory()->create(['name' => 'Nubank']);
        $this->lancar($ana, '10.00', '2027-01', ['origin_id' => $nubank->id]);
        $this->lancar($beto, '20.00', '2027-01', ['origin_id' => $nubank->id]);
        $this->lancar($beto, '40.00', '2027-02', ['origin_id' => $nubank->id]);
        Movement::factory()->deleted()->create(['member_id' => $beto->id, 'origin_id' => $nubank->id, 'value' => '999.00', 'period' => '2027-01']);

        // "Total da fatura do Nubank em janeiro": origem + competência, agrupado por origem.
        $filtro = new MovementFilter(originId: $nubank->id, periodFrom: Period::of(2027, 1), periodTo: Period::of(2027, 1));
        $linhas = $this->leitor->aggregate($filtro, AggregateBy::Origin);

        $this->assertCount(1, $linhas);
        $this->assertSame('30.00', $linhas[0]->sum->amount());
        $this->assertSame(2, $linhas[0]->count);
    }

    // ── parcelas ───────────────────────────────────────────────────────────────

    public function test_parcelas_do_grupo_em_ordem_numerica_e_com_relacoes(): void
    {
        $parcelas = $this->makeGroup(12);
        $this->makeGroup(2);

        $achadas = $this->leitor->installments(groupId: $parcelas[0]->group_id);

        $this->assertSame($this->ids($parcelas), $this->ids($achadas), '2/12 vem antes de 10/12');
        $this->assertSame('1/12', $achadas[0]->installment);
        $this->assertSame('12/12', $achadas[11]->installment);
        $this->assertTrue($achadas[0]->relationLoaded('member'));
    }

    public function test_parcelas_a_partir_do_id_de_uma_delas(): void
    {
        $parcelas = $this->makeGroup(4);

        $achadas = $this->leitor->installments(movementId: $parcelas[2]->id);

        $this->assertSame($this->ids($parcelas), $this->ids($achadas));
    }

    public function test_se_vierem_o_id_e_o_grupo_vale_o_grupo(): void
    {
        $a = $this->makeGroup(2);
        $b = $this->makeGroup(3);

        $achadas = $this->leitor->installments(movementId: $a[0]->id, groupId: $b[0]->group_id);

        $this->assertSame($this->ids($b), $this->ids($achadas));
    }

    public function test_lancamento_sem_grupo_volta_sozinho(): void
    {
        $avulso = $this->lancar(Member::factory()->create(), '10.00', '2025-01', ['group_id' => null, 'installment' => '2/3']);

        $achadas = $this->leitor->installments(movementId: $avulso->id);

        $this->assertSame([$avulso->id], $this->ids($achadas));
    }

    public function test_parcela_apagada_nao_aparece(): void
    {
        $parcelas = $this->makeGroup(3);
        $parcelas[1]->delete();

        $achadas = $this->leitor->installments(groupId: $parcelas[0]->group_id);

        $this->assertSame([$parcelas[0]->id, $parcelas[2]->id], $this->ids($achadas));
    }

    public function test_id_inexistente_ou_apagado_e_recusado_em_portugues(): void
    {
        $apagado = $this->lancar(Member::factory()->create(), '10.00', '2027-01');
        $apagado->delete();

        foreach ([999999, $apagado->id] as $id) {
            try {
                $this->leitor->installments(movementId: $id);
                $this->fail('deveria recusar');
            } catch (ActionException $e) {
                $this->assertSame("Lançamento #{$id} não existe ou foi apagado.", $e->getMessage());
            }
        }
    }

    public function test_grupo_vazio_ou_invalido_e_recusado(): void
    {
        try {
            $this->leitor->installments(groupId: (string) Str::uuid());
            $this->fail('deveria recusar');
        } catch (ActionException $e) {
            $this->assertSame('Esse grupo não tem lançamentos ativos.', $e->getMessage());
        }

        $this->expectException(ActionException::class);
        $this->expectExceptionMessage('Identificador de grupo inválido.');

        $this->leitor->installments(groupId: 'isto-nao-e-um-uuid');
    }

    public function test_sem_id_nem_grupo_e_recusado(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->leitor->installments();
    }
}
