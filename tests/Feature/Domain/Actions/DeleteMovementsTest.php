<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\DeleteMovements;
use App\Domain\Actions\MovementChange;
use App\Domain\Actions\MovementScope;
use App\Models\Movement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Actions\Concerns\MakesMovementGroups;
use Tests\TestCase;

/** Exclusão (soft delete) com escopo (F2-03; PROJETO.md, 6.1 e 7, regra 6). Roda no banco financeiro_test. */
class DeleteMovementsTest extends TestCase
{
    use MakesMovementGroups;
    use RefreshDatabase;

    private DeleteMovements $delete;

    protected function setUp(): void
    {
        parent::setUp();

        $this->delete = app(DeleteMovements::class);
    }

    /** @return list<string> as parcelas que continuam ativas, em ordem natural (2/12 antes de 10/12) */
    private function ativas(): array
    {
        $parcelas = Movement::query()->pluck('installment')->all();

        sort($parcelas, SORT_NATURAL);

        return $parcelas;
    }

    /** @param  list<Movement>  $linhas */
    private function apagadas(array $linhas): int
    {
        return Movement::onlyTrashed()->whereKey(array_map(fn (Movement $m) => $m->id, $linhas))->count();
    }

    private function assertRecusada(MovementScope $escopo, string $trecho): void
    {
        $antes = $this->estadoDosLancamentos();

        try {
            $this->delete->handle($escopo);
            $this->fail('A exclusão deveria ter sido recusada.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertSame($antes, $this->estadoDosLancamentos(), 'nada pode ter sido apagado');
    }

    // ── escopos ────────────────────────────────────────────────────────────────

    public function test_so_esta_parcela(): void
    {
        $grupo = $this->makeGroup(3);

        $mudancas = $this->delete->handle(MovementScope::only($grupo[1]->id));

        $this->assertCount(1, $mudancas);
        $this->assertSame($grupo[1]->id, $mudancas[0]->id);
        $this->assertSame(['1/3', '3/3'], $this->ativas());
        $this->assertSame(1, $this->apagadas($grupo));
    }

    public function test_todas_do_grupo_e_nenhuma_de_outro(): void
    {
        $alvo = $this->makeGroup(4);
        $outro = $this->makeGroup(2);

        $mudancas = $this->delete->handle(MovementScope::group($alvo[0]->group_id));

        $this->assertCount(4, $mudancas);
        $this->assertSame(4, $this->apagadas($alvo));
        $this->assertSame(0, $this->apagadas($outro));
        $this->assertCount(2, Movement::query()->get());
    }

    public function test_a_partir_da_parcela_n(): void
    {
        $grupo = $this->makeGroup(6);

        $this->delete->handle(MovementScope::installments($grupo[0]->group_id, 4));

        $this->assertSame(['1/6', '2/6', '3/6'], $this->ativas());
    }

    public function test_parcelas_4_a_6_de_um_grupo_de_8(): void
    {
        $grupo = $this->makeGroup(8);

        $mudancas = $this->delete->handle(MovementScope::installments($grupo[0]->group_id, 4, 6));

        $this->assertSame(['4/8', '5/8', '6/8'], array_map(fn (MovementChange $c) => $c->after['installment'], $mudancas));
        $this->assertSame(['1/8', '2/8', '3/8', '7/8', '8/8'], $this->ativas());
    }

    public function test_ids_especificos_de_grupos_diferentes(): void
    {
        $a = $this->makeGroup(2);
        $b = $this->makeGroup(2);

        $this->delete->handle(MovementScope::ids([$a[0]->id, $b[1]->id]));

        $this->assertSame(1, $this->apagadas([$a[0]]));
        $this->assertSame(1, $this->apagadas([$b[1]]));
        $this->assertCount(2, Movement::query()->get());
    }

    public function test_lancamento_antigo_sem_grupo_apaga_por_id(): void
    {
        $avulso = Movement::factory()->withoutOrigin()->withoutCategory()->create(['group_id' => null, 'installment' => '2/5']);
        $outro = Movement::factory()->withoutOrigin()->withoutCategory()->create(['group_id' => null, 'installment' => '3/5']);

        $mudancas = $this->delete->handle(MovementScope::only($avulso->id));

        $this->assertNull($mudancas[0]->groupId());
        $this->assertSame([$outro->id], Movement::query()->pluck('id')->all());
    }

    // ── soft delete e o que a Action devolve ───────────────────────────────────

    public function test_e_soft_delete_a_linha_continua_no_banco(): void
    {
        $grupo = $this->makeGroup(1);

        $this->delete->handle(MovementScope::only($grupo[0]->id));

        $this->assertNull(Movement::query()->find($grupo[0]->id));
        $this->assertNotNull(Movement::withTrashed()->find($grupo[0]->id)?->deleted_at);
    }

    public function test_devolve_antes_sem_deleted_at_e_depois_so_com_ele_diferente(): void
    {
        $grupo = $this->makeGroup(1, attributes: ['value' => '55.50']);

        $mudanca = $this->delete->handle(MovementScope::only($grupo[0]->id))[0];
        $noBanco = Movement::withTrashed()->findOrFail($grupo[0]->id);

        $this->assertNull($mudanca->before['deleted_at']);
        $this->assertSame($noBanco->deleted_at->format('Y-m-d H:i:s'), $mudanca->after['deleted_at']);
        $this->assertSame(['deleted_at'], $this->camposAlterados($mudanca));
        $this->assertSame('55.50', $mudanca->before['value']);
        $this->assertSame($grupo[0]->group_id, $mudanca->groupId());
    }

    public function test_devolve_as_mudancas_na_ordem_das_parcelas(): void
    {
        $grupo = $this->makeGroup(11); // ids invertidos em relação às parcelas

        $mudancas = $this->delete->handle(MovementScope::group($grupo[0]->group_id));

        $this->assertSame(array_map(fn (Movement $m) => $m->id, $grupo), array_map(fn (MovementChange $c) => $c->id, $mudancas));
    }

    // ── o que é recusado (e nada é apagado) ────────────────────────────────────

    public function test_id_inexistente_recusa_tudo_inclusive_os_ids_que_existem(): void
    {
        $grupo = $this->makeGroup(2);

        $this->assertRecusada(MovementScope::ids([$grupo[0]->id, 999_999]), 'Lançamento #999999 não existe ou já foi apagado.');
        $this->assertSame(0, $this->apagadas($grupo));
    }

    public function test_apagar_duas_vezes_a_segunda_e_recusada(): void
    {
        $grupo = $this->makeGroup(2);
        $escopo = MovementScope::group($grupo[0]->group_id);

        $this->delete->handle($escopo);

        $this->assertRecusada($escopo, 'Esse grupo não tem lançamentos ativos.');
        $this->assertRecusada(MovementScope::only($grupo[0]->id), 'já foi apagado');
    }

    public function test_intervalo_sem_parcelas_ativas(): void
    {
        $grupo = $this->makeGroup(3);

        $this->assertRecusada(MovementScope::installments($grupo[0]->group_id, 5, 6), 'Nenhuma parcela ativa da 5 à 6 nesse grupo.');
    }

    public function test_grupo_desconhecido(): void
    {
        $this->makeGroup(2);

        $this->assertRecusada(MovementScope::group('0f8fad5b-d9cb-469f-a165-70867728950e'), 'Esse grupo não tem lançamentos ativos.');
    }

    public function test_parcela_ja_apagada_fica_de_fora_do_grupo_e_nao_e_apagada_de_novo(): void
    {
        $grupo = $this->makeGroup(3);
        $grupo[0]->delete();
        $primeiroApagadoEm = Movement::withTrashed()->findOrFail($grupo[0]->id)->deleted_at->format('Y-m-d H:i:s');

        $mudancas = $this->delete->handle(MovementScope::group($grupo[0]->group_id));

        $this->assertSame(['2/3', '3/3'], array_map(fn (MovementChange $c) => $c->after['installment'], $mudancas));
        $this->assertSame($primeiroApagadoEm, Movement::withTrashed()->findOrFail($grupo[0]->id)->deleted_at->format('Y-m-d H:i:s'));
    }
}
