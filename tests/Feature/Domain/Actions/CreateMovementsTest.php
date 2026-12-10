<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\CreateMovements;
use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Domain\Actions\Concerns\MakesMovementGroups;
use Tests\TestCase;

/**
 * Criação de lançamentos e parcelas (F2-03; PROJETO.md, 7.2 e 7.3). Roda no banco financeiro_test.
 * Só nomes fictícios.
 */
class CreateMovementsTest extends TestCase
{
    use MakesMovementGroups;
    use RefreshDatabase;

    private CreateMovements $create;

    private Member $member;

    private Origin $origin;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->create = app(CreateMovements::class);
        $this->member = Member::factory()->create(['name' => 'Beatriz']);
        $this->origin = Origin::factory()->create(['name' => 'Nubank']);
        $this->category = Category::factory()->create(['name' => 'Mercado']);
    }

    /** O exemplo da seção 8.4: R$ 10, Beatriz, Nubank, pagar em janeiro de 2027, compra em 10/12/2026. */
    private function compra(array $mudancas = []): NewMovements
    {
        return new NewMovements(...array_merge([
            'amount' => Money::of('10'),
            'mode' => AmountMode::PerInstallment,
            'quantity' => 1,
            'firstPeriod' => Period::of(2027, 1),
            'dateBuy' => CarbonImmutable::parse('2026-12-10'),
            'memberId' => $this->member->id,
            'originId' => $this->origin->id,
            'categoryId' => $this->category->id,
            'description' => null,
        ], $mudancas));
    }

    /** @return list<Movement> na ordem das parcelas */
    private function linhas(): array
    {
        return Movement::query()->orderBy('id')->get()->all();
    }

    private function somaDasLinhas(): string
    {
        return array_reduce(
            $this->linhas(),
            fn (Money $soma, Movement $m): Money => $soma->add(Money::of($m->value)),
            Money::zero(),
        )->amount();
    }

    private function assertRecusada(array $compras, string $trecho): void
    {
        try {
            $this->create->handle(...$compras);
            $this->fail('A gravação deveria ter sido recusada.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertSame(0, Movement::query()->withTrashed()->count(), 'nada pode ter sido gravado');
    }

    // ── à vista ────────────────────────────────────────────────────────────────

    public function test_a_vista_grava_uma_linha_1_de_1_com_grupo_proprio(): void
    {
        $mudancas = $this->create->handle($this->compra());

        $this->assertCount(1, $mudancas);

        $linha = Movement::query()->findOrFail($mudancas[0]->id);

        $this->assertSame('10.00', $linha->value);
        $this->assertSame('2026-12-10', $linha->date_buy->toDateString());
        $this->assertSame('2027-01', $linha->period);
        $this->assertSame('1/1', $linha->installment);
        $this->assertTrue(Str::isUuid($linha->group_id));
        $this->assertSame($this->member->id, $linha->member_id);
        $this->assertSame($this->origin->id, $linha->origin_id);
        $this->assertSame($this->category->id, $linha->category_id);
    }

    public function test_origem_e_categoria_sao_opcionais(): void
    {
        $this->create->handle($this->compra(['originId' => null, 'categoryId' => null]));

        $linha = $this->linhas()[0];

        $this->assertNull($linha->origin_id);
        $this->assertNull($linha->category_id);
    }

    public function test_descricao_e_aparada_e_em_branco_fica_nula(): void
    {
        $this->create->handle($this->compra(['description' => '  tênis do Fulano  ']));
        $this->create->handle($this->compra(['description' => '   ']));

        [$com, $sem] = $this->linhas();

        $this->assertSame('tênis do Fulano', $com->description);
        $this->assertNull($sem->description);
    }

    // ── parcelas ───────────────────────────────────────────────────────────────

    public function test_tres_vezes_de_100_grava_tres_parcelas_com_periodos_consecutivos(): void
    {
        $this->create->handle($this->compra([
            'amount' => Money::of('100'),
            'quantity' => 3,
            'firstPeriod' => Period::of(2027, 2),
        ]));

        $linhas = $this->linhas();

        $this->assertSame(['1/3', '2/3', '3/3'], array_map(fn (Movement $m) => $m->installment, $linhas));
        $this->assertSame(['2027-02', '2027-03', '2027-04'], array_map(fn (Movement $m) => $m->period, $linhas));
        $this->assertSame(['100.00', '100.00', '100.00'], array_map(fn (Movement $m) => $m->value, $linhas));
        $this->assertCount(1, array_unique(array_map(fn (Movement $m) => $m->group_id, $linhas)), 'mesmo group_id');
        $this->assertCount(1, array_unique(array_map(fn (Movement $m) => $m->date_buy->toDateString(), $linhas)));
    }

    public function test_total_de_cem_em_tres_vezes_divide_e_a_ultima_absorve_o_centavo(): void
    {
        $this->create->handle($this->compra([
            'amount' => Money::of('100'),
            'mode' => AmountMode::Total,
            'quantity' => 3,
        ]));

        $this->assertSame(['33.33', '33.33', '33.34'], array_map(fn (Movement $m) => $m->value, $this->linhas()));
        $this->assertSame('100.00', $this->somaDasLinhas());
    }

    public function test_total_de_300_em_3x_da_100_por_parcela(): void
    {
        $this->create->handle($this->compra([
            'amount' => Money::of('300'),
            'mode' => AmountMode::Total,
            'quantity' => 3,
            'firstPeriod' => Period::of(2027, 2),
        ]));

        $this->assertSame(['100.00', '100.00', '100.00'], array_map(fn (Movement $m) => $m->value, $this->linhas()));
        $this->assertSame(['2027-02', '2027-03', '2027-04'], array_map(fn (Movement $m) => $m->period, $this->linhas()));
    }

    public function test_tres_centavos_em_tres_vezes_e_valido(): void
    {
        $this->create->handle($this->compra(['amount' => Money::of('0.03'), 'mode' => AmountMode::Total, 'quantity' => 3]));

        $this->assertSame(['0.01', '0.01', '0.01'], array_map(fn (Movement $m) => $m->value, $this->linhas()));
    }

    public function test_parcelas_viram_o_ano(): void
    {
        $this->create->handle($this->compra(['quantity' => 4, 'firstPeriod' => Period::of(2026, 11)]));

        $this->assertSame(
            ['2026-11', '2026-12', '2027-01', '2027-02'],
            array_map(fn (Movement $m) => $m->period, $this->linhas()),
        );
    }

    public function test_mil_parcelas_e_o_limite(): void
    {
        $this->create->handle($this->compra(['quantity' => 1000]));

        $linhas = $this->linhas();

        $this->assertCount(1000, $linhas);
        $this->assertSame('1000/1000', end($linhas)->installment);
        $this->assertSame('2110-04', end($linhas)->period);
    }

    // ── várias compras ─────────────────────────────────────────────────────────

    public function test_cada_compra_tem_o_seu_group_id(): void
    {
        $this->create->handle(
            $this->compra(['quantity' => 3]),
            $this->compra(['amount' => Money::of('20')]),
        );

        $linhas = $this->linhas();
        $grupos = array_count_values(array_map(fn (Movement $m) => $m->group_id, $linhas));

        $this->assertCount(4, $linhas);
        $this->assertSame([1, 3], collect($grupos)->sort()->values()->all());
    }

    public function test_uma_compra_invalida_na_lista_impede_as_outras(): void
    {
        $this->assertRecusada([
            $this->compra(),
            $this->compra(['quantity' => 0]),
        ], 'entre 1 e 1000');
    }

    public function test_erro_do_banco_no_meio_desfaz_a_compra_anterior(): void
    {
        $this->expectException(QueryException::class);

        try {
            // A segunda compra tem uma descrição maior que o TEXT (64 KB): o banco recusa depois
            // de a primeira já ter sido gravada dentro da transação.
            $this->create->handle(
                $this->compra(['quantity' => 2]),
                $this->compra(['description' => str_repeat('x', 70_000)]),
            );
        } finally {
            $this->assertSame(0, Movement::query()->withTrashed()->count(), 'a transação desfez tudo');
        }
    }

    // ── o que a Action devolve ─────────────────────────────────────────────────

    public function test_devolve_uma_mudanca_por_linha_sem_antes_e_com_o_depois(): void
    {
        $mudancas = $this->create->handle($this->compra(['quantity' => 2, 'description' => 'tênis']));
        $linhas = $this->linhas();

        $this->assertCount(2, $mudancas);

        foreach ($mudancas as $i => $mudanca) {
            $this->assertSame($linhas[$i]->id, $mudanca->id);
            $this->assertNull($mudanca->before);
            $this->assertSame($linhas[$i]->group_id, $mudanca->groupId());
            $this->assertNull($mudanca->after['deleted_at']);
        }

        $this->assertSame([
            'group_id' => $linhas[1]->group_id,
            'value' => '10.00',
            'date_buy' => '2026-12-10',
            'period' => '2027-02',
            'member_id' => $this->member->id,
            'origin_id' => $this->origin->id,
            'category_id' => $this->category->id,
            'description' => 'tênis',
            'installment' => '2/2',
            'deleted_at' => null,
        ], $mudancas[1]->after);
    }

    // ── o que é recusado ───────────────────────────────────────────────────────

    public function test_sem_nenhuma_compra(): void
    {
        $this->assertRecusada([], 'nada para lançar');
    }

    public function test_quantidade_fora_de_1_a_1000(): void
    {
        $this->assertRecusada([$this->compra(['quantity' => 0])], 'entre 1 e 1000 (veio 0)');
        $this->assertRecusada([$this->compra(['quantity' => -3])], 'entre 1 e 1000 (veio -3)');
        $this->assertRecusada([$this->compra(['quantity' => 1001])], 'entre 1 e 1000 (veio 1001)');
    }

    public function test_valor_zero_ou_negativo(): void
    {
        $this->assertRecusada([$this->compra(['amount' => Money::of('0')])], 'pelo menos R$ 0,01');
        $this->assertRecusada([$this->compra(['amount' => Money::of('-5')])], 'pelo menos R$ 0,01');
        $this->assertRecusada([$this->compra(['amount' => Money::of('0'), 'mode' => AmountMode::Total, 'quantity' => 3])], 'pelo menos R$ 0,01');
    }

    public function test_total_pequeno_demais_para_as_parcelas(): void
    {
        $this->assertRecusada(
            [$this->compra(['amount' => Money::of('0.02'), 'mode' => AmountMode::Total, 'quantity' => 3])],
            'R$ 0,02 em 3x deixaria menos de R$ 0,01 por parcela',
        );
    }

    public function test_periodo_da_ultima_parcela_fora_do_intervalo(): void
    {
        $this->assertRecusada(
            [$this->compra(['quantity' => 2, 'firstPeriod' => Period::of(9999, 12)])],
            'intervalo de anos permitido',
        );

        $this->create->handle($this->compra(['quantity' => 1, 'firstPeriod' => Period::of(9999, 12)]));
        $this->assertSame('9999-12', $this->linhas()[0]->period);
    }

    public function test_devedor_inexistente(): void
    {
        $this->assertRecusada([$this->compra(['memberId' => 999_999])], 'Devedor #999999 não existe.');
    }

    public function test_origem_e_categoria_inexistentes(): void
    {
        $this->assertRecusada([$this->compra(['originId' => 999_999])], 'Origem #999999 não existe.');
        $this->assertRecusada([$this->compra(['categoryId' => 999_999])], 'Categoria #999999 não existe.');
    }

    public function test_entidades_arquivadas(): void
    {
        $fulano = Member::factory()->archived()->create(['name' => 'Fulano']);
        $itau = Origin::factory()->archived()->create(['name' => 'Itaú']);
        $saude = Category::factory()->archived()->create(['name' => 'Saúde']);

        $this->assertRecusada([$this->compra(['memberId' => $fulano->id])], 'Devedor «Fulano» está arquivado.');
        $this->assertRecusada([$this->compra(['originId' => $itau->id])], 'Origem «Itaú» está arquivada.');
        $this->assertRecusada([$this->compra(['categoryId' => $saude->id])], 'Categoria «Saúde» está arquivada.');
    }

    public function test_entidade_invalida_em_qualquer_compra_da_lista_recusa_todas(): void
    {
        $this->assertRecusada([
            $this->compra(),
            $this->compra(['originId' => 999_999]),
        ], 'Origem #999999');
    }

    public function test_aviso_nao_bloqueia_data_futura_nem_valor_alto(): void
    {
        // Alertas (seção 7.1) são do ProposalValidator; a Action só recusa o que impede gravar.
        $this->create->handle($this->compra([
            'amount' => Money::of('90000'),
            'dateBuy' => CarbonImmutable::parse('2030-01-01'),
            'firstPeriod' => Period::of(2026, 1),
        ]));

        $this->assertCount(1, $this->linhas());
    }
}
