<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\MovementScope;
use App\Domain\Actions\UpdateMovements;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Actions\Concerns\MakesMovementGroups;
use Tests\TestCase;

/** Alteração de lançamentos (F2-03; PROJETO.md, 7, regra 6). Roda no banco financeiro_test. */
class UpdateMovementsTest extends TestCase
{
    use MakesMovementGroups;
    use RefreshDatabase;

    private UpdateMovements $update;

    protected function setUp(): void
    {
        parent::setUp();

        $this->update = app(UpdateMovements::class);
    }

    /** @param  list<Movement>  $linhas */
    private function valores(array $linhas): array
    {
        return array_map(fn (Movement $m) => Movement::query()->findOrFail($m->id)->value, $linhas);
    }

    private function assertRecusada(MovementScope $escopo, MovementPatch $patch, string $trecho): void
    {
        $antes = $this->estadoDosLancamentos();

        try {
            $this->update->handle($escopo, $patch);
            $this->fail('A alteração deveria ter sido recusada.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertSame($antes, $this->estadoDosLancamentos(), 'nada pode ter mudado');
    }

    // ── o que muda ─────────────────────────────────────────────────────────────

    public function test_muda_o_valor_de_uma_parcela_e_so_dela(): void
    {
        $grupo = $this->makeGroup(3, attributes: ['value' => '100.00']);

        $mudancas = $this->update->handle(MovementScope::only($grupo[1]->id), MovementPatch::none()->value(Money::of('120')));

        $this->assertCount(1, $mudancas);
        $this->assertSame($grupo[1]->id, $mudancas[0]->id);
        $this->assertSame('100.00', $mudancas[0]->before['value']);
        $this->assertSame('120.00', $mudancas[0]->after['value']);
        $this->assertSame(['value'], $this->camposAlterados($mudancas[0]));
        $this->assertSame(['100.00', '120.00', '100.00'], $this->valores($grupo));
    }

    public function test_muda_varios_campos_e_limpa_origem_e_descricao(): void
    {
        $origem = Origin::factory()->create();
        $categoria = Category::factory()->create();
        $outro = Member::factory()->create();
        $grupo = $this->makeGroup(1, attributes: [
            'origin_id' => $origem->id,
            'description' => 'antiga',
            'date_buy' => '2026-10-01', // fixa: a data sorteada da factory poderia coincidir com a nova
        ]);

        $patch = MovementPatch::none()
            ->origin(null)
            ->category($categoria->id)
            ->description('  nova  ')
            ->member($outro->id)
            ->dateBuy(CarbonImmutable::parse('2026-11-30'));

        $mudanca = $this->update->handle(MovementScope::only($grupo[0]->id), $patch)[0];

        $this->assertSame(['category_id', 'date_buy', 'description', 'member_id', 'origin_id'], $this->camposAlterados($mudanca));
        $this->assertSame($origem->id, $mudanca->before['origin_id']);
        $this->assertNull($mudanca->after['origin_id']);
        $this->assertSame($categoria->id, $mudanca->after['category_id']);
        $this->assertSame('nova', $mudanca->after['description']);
        $this->assertSame($outro->id, $mudanca->after['member_id']);
        $this->assertSame('2026-11-30', $mudanca->after['date_buy']);

        $linha = Movement::query()->findOrFail($grupo[0]->id);
        $this->assertNull($linha->origin_id);
        $this->assertSame($categoria->id, $linha->category_id);
    }

    public function test_descricao_em_branco_limpa(): void
    {
        $grupo = $this->makeGroup(1, attributes: ['description' => 'antiga']);

        $this->update->handle(MovementScope::only($grupo[0]->id), MovementPatch::none()->description('   '));

        $this->assertNull(Movement::query()->findOrFail($grupo[0]->id)->description);
    }

    public function test_grupo_inteiro_muda_todas_na_ordem_das_parcelas_sem_tocar_na_estrutura(): void
    {
        $grupo = $this->makeGroup(3, attributes: ['value' => '100.00']);

        $mudancas = $this->update->handle(MovementScope::group($grupo[0]->group_id), MovementPatch::none()->value(Money::of('90.50')));

        $this->assertSame(array_map(fn (Movement $m) => $m->id, $grupo), array_map(fn ($c) => $c->id, $mudancas));

        foreach ($mudancas as $i => $mudanca) {
            $this->assertSame(['value'], $this->camposAlterados($mudanca));
            $this->assertSame($grupo[0]->group_id, $mudanca->after['group_id']);
            $this->assertSame(($i + 1).'/3', $mudanca->after['installment']);
        }

        $this->assertSame(['90.50', '90.50', '90.50'], $this->valores($grupo));
    }

    public function test_a_partir_da_parcela_n_deixa_as_anteriores_como_estavam(): void
    {
        $grupo = $this->makeGroup(5, attributes: ['value' => '100.00']);

        $mudancas = $this->update->handle(
            MovementScope::installments($grupo[0]->group_id, 3),
            MovementPatch::none()->value(Money::of('80')),
        );

        $this->assertCount(3, $mudancas);
        $this->assertSame(['100.00', '100.00', '80.00', '80.00', '80.00'], $this->valores($grupo));
    }

    public function test_devolve_so_as_linhas_que_de_fato_mudaram(): void
    {
        $origem = Origin::factory()->create();
        $grupo = $this->makeGroup(3, attributes: ['value' => '100.00']);
        $grupo[1]->update(['origin_id' => $origem->id]);

        $mudancas = $this->update->handle(MovementScope::group($grupo[0]->group_id), MovementPatch::none()->origin($origem->id));

        $this->assertSame([$grupo[0]->id, $grupo[2]->id], array_map(fn ($c) => $c->id, $mudancas));
    }

    public function test_pedido_que_nao_muda_nada_devolve_lista_vazia(): void
    {
        $grupo = $this->makeGroup(2, attributes: ['value' => '100.00', 'description' => null]);
        $antes = $this->estadoDosLancamentos();

        $mudancas = $this->update->handle(
            MovementScope::group($grupo[0]->group_id),
            MovementPatch::none()->value(Money::of('100'))->description(null),
        );

        $this->assertSame([], $mudancas);
        $this->assertSame($antes, $this->estadoDosLancamentos());
    }

    // ── período ────────────────────────────────────────────────────────────────

    public function test_periodo_exato_de_um_so_lancamento(): void
    {
        $grupo = $this->makeGroup(3, '2027-01');

        $mudanca = $this->update->handle(MovementScope::only($grupo[1]->id), MovementPatch::none()->period(Period::of(2027, 5)))[0];

        $this->assertSame(['period'], $this->camposAlterados($mudanca));
        $this->assertSame('2027-02', $mudanca->before['period']);
        $this->assertSame('2027-05', $mudanca->after['period']);
    }

    public function test_periodo_exato_em_varias_linhas_e_recusado_e_aponta_o_deslocamento(): void
    {
        $grupo = $this->makeGroup(3);

        $this->assertRecusada(
            MovementScope::group($grupo[0]->group_id),
            MovementPatch::none()->period(Period::of(2027, 5)),
            'informe o deslocamento em meses',
        );
    }

    public function test_deslocar_o_periodo_mantem_o_intervalo_entre_as_parcelas_e_vira_o_ano(): void
    {
        $grupo = $this->makeGroup(3, '2026-11');

        $this->update->handle(MovementScope::group($grupo[0]->group_id), MovementPatch::none()->shiftPeriod(1));

        $this->assertSame(
            ['2026-12', '2027-01', '2027-02'],
            array_map(fn (Movement $m) => Movement::query()->findOrFail($m->id)->period, $grupo),
        );
    }

    public function test_deslocar_para_tras(): void
    {
        $grupo = $this->makeGroup(2, '2027-01');

        $this->update->handle(MovementScope::group($grupo[0]->group_id), MovementPatch::none()->shiftPeriod(-2));

        $this->assertSame(
            ['2026-11', '2026-12'],
            array_map(fn (Movement $m) => Movement::query()->findOrFail($m->id)->period, $grupo),
        );
    }

    public function test_deslocar_zero_meses_nao_muda_nada(): void
    {
        $grupo = $this->makeGroup(2);

        $this->assertSame([], $this->update->handle(MovementScope::group($grupo[0]->group_id), MovementPatch::none()->shiftPeriod(0)));
    }

    public function test_deslocamento_que_estoura_o_intervalo_desfaz_tudo_inclusive_as_linhas_ja_mudadas(): void
    {
        $grupo = $this->makeGroup(2, '2027-01');
        // A parcela 2 (processada depois da 1) tem um período impossível de recuar.
        $grupo[1]->update(['period' => '0001-01']);

        $this->assertRecusada(
            MovementScope::group($grupo[0]->group_id),
            MovementPatch::none()->shiftPeriod(-1),
            'sairia do intervalo permitido',
        );
    }

    // ── o que é recusado ───────────────────────────────────────────────────────

    public function test_patch_vazio(): void
    {
        $grupo = $this->makeGroup(1);

        $this->assertRecusada(MovementScope::only($grupo[0]->id), MovementPatch::none(), 'nada para alterar');
    }

    public function test_valor_zero_ou_negativo(): void
    {
        $grupo = $this->makeGroup(1);

        $this->assertRecusada(MovementScope::only($grupo[0]->id), MovementPatch::none()->value(Money::of('0')), 'pelo menos R$ 0,01');
        $this->assertRecusada(MovementScope::only($grupo[0]->id), MovementPatch::none()->value(Money::of('-1')), 'pelo menos R$ 0,01');
    }

    public function test_lancamento_que_nao_existe_ou_foi_apagado(): void
    {
        $grupo = $this->makeGroup(2);
        $grupo[1]->delete();

        $this->assertRecusada(MovementScope::ids([$grupo[0]->id, 999_999]), MovementPatch::none()->value(Money::of('5')), '#999999');
        $this->assertRecusada(MovementScope::only($grupo[1]->id), MovementPatch::none()->value(Money::of('5')), 'já foi apagado');
    }

    public function test_entidades_inexistentes(): void
    {
        $grupo = $this->makeGroup(2);
        $escopo = MovementScope::group($grupo[0]->group_id);

        $this->assertRecusada($escopo, MovementPatch::none()->member(999_999), 'Devedor #999999 não existe.');
        $this->assertRecusada($escopo, MovementPatch::none()->origin(999_999), 'Origem #999999 não existe.');
        $this->assertRecusada($escopo, MovementPatch::none()->category(999_999), 'Categoria #999999 não existe.');
    }

    public function test_entidades_arquivadas(): void
    {
        $grupo = $this->makeGroup(2);
        $escopo = MovementScope::group($grupo[0]->group_id);
        $fulano = Member::factory()->archived()->create(['name' => 'Fulano']);
        $itau = Origin::factory()->archived()->create(['name' => 'Itaú']);
        $saude = Category::factory()->archived()->create(['name' => 'Saúde']);

        $this->assertRecusada($escopo, MovementPatch::none()->member($fulano->id), 'Devedor «Fulano» está arquivado.');
        $this->assertRecusada($escopo, MovementPatch::none()->origin($itau->id), 'Origem «Itaú» está arquivada.');
        $this->assertRecusada($escopo, MovementPatch::none()->category($saude->id), 'Categoria «Saúde» está arquivada.');
    }

    public function test_limpar_origem_nao_exige_entidade(): void
    {
        $origem = Origin::factory()->archived()->create();
        $grupo = $this->makeGroup(1, attributes: ['origin_id' => $origem->id]);

        $mudancas = $this->update->handle(MovementScope::only($grupo[0]->id), MovementPatch::none()->origin(null));

        $this->assertCount(1, $mudancas, 'tirar uma origem arquivada do lançamento é permitido');
        $this->assertNull(Movement::query()->findOrFail($grupo[0]->id)->origin_id);
    }

    public function test_alterar_nao_mexe_nas_parcelas_de_outro_grupo(): void
    {
        $alvo = $this->makeGroup(2, attributes: ['value' => '100.00']);
        $outro = $this->makeGroup(2, attributes: ['value' => '100.00']);

        $this->update->handle(MovementScope::group($alvo[0]->group_id), MovementPatch::none()->value(Money::of('1')));

        $this->assertSame(['100.00', '100.00'], $this->valores($outro));
    }
}
