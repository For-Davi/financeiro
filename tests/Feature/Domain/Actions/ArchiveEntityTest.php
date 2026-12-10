<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\ActiveEntityGuard;
use App\Domain\Actions\ArchiveEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Services\NameResolver;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\TestCase;

/** Arquivar devedor, origem e categoria (F2-03; PROJETO.md, 7, regra 7). Roda no banco financeiro_test. Só nomes fictícios. */
class ArchiveEntityTest extends TestCase
{
    use RefreshDatabase;
    use SnapshotsDomainState;

    private ArchiveEntity $archive;

    protected function setUp(): void
    {
        parent::setUp();

        $this->archive = app(ArchiveEntity::class);
    }

    private function assertRecusado(EntityKind $kind, int $id, string $trecho): void
    {
        $antes = $this->estadoDasEntidades();

        try {
            $this->archive->handle($kind, $id);
            $this->fail('O arquivamento deveria ter sido recusado.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertSame($antes, $this->estadoDasEntidades(), 'nada pode ter mudado');
    }

    #[DataProvider('tipos')]
    public function test_arquiva_e_devolve_antes_e_depois(EntityKind $kind): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 15:30:00'));
        $entidade = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $mudanca = $this->archive->handle($kind, $entidade->id);

        $this->assertSame($kind, $mudanca->kind);
        $this->assertSame($entidade->id, $mudanca->id);
        $this->assertNull($mudanca->before['archived_at']);
        $this->assertSame('2026-12-10 15:30:00', $mudanca->after['archived_at']);
        $this->assertSame(['archived_at'], $this->camposAlterados($mudanca));
        $this->assertTrue($kind->modelClass()::query()->findOrFail($entidade->id)->isArchived());
    }

    #[DataProvider('tipos')]
    public function test_so_a_entidade_pedida_e_arquivada(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);
        $outra = $this->criarEntidade($kind, ['name' => 'Itaú']);

        $this->archive->handle($kind, $alvo->id);

        $this->assertFalse($kind->modelClass()::query()->findOrFail($outra->id)->isArchived());
    }

    #[DataProvider('tipos')]
    public function test_sai_do_catalogo_e_da_resolucao_de_nomes_mas_a_linha_fica(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->archive->handle($kind, $alvo->id);

        $this->assertSame([], $kind->modelClass()::query()->active()->pluck('id')->all());
        $this->assertTrue(app(NameResolver::class)->resolve($kind, 'Nubank')->isNone());
        $this->assertTrue(app(NameResolver::class)->resolve($kind, 'Nubank', includeArchived: true)->isExact());
        $this->assertNotNull($kind->modelClass()::query()->find($alvo->id), 'nunca é excluída');
    }

    #[DataProvider('tipos')]
    public function test_depois_de_arquivada_nao_aceita_lancamentos_novos(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->archive->handle($kind, $alvo->id);

        $this->expectException(ActionException::class);
        $this->expectExceptionMessage(ucfirst($kind->label()).' «Nubank» está arquivad');

        app(ActiveEntityGuard::class)->assertActive($kind, [$alvo->id]);
    }

    public function test_entidade_em_uso_e_arquivada_e_o_historico_continua_apontando_para_ela(): void
    {
        $devedor = Member::factory()->create(['name' => 'Fulano']);
        $lancamento = Movement::factory()->for($devedor)->create();
        $recebimento = Receipt::factory()->for($devedor)->create();

        $this->archive->handle(EntityKind::Member, $devedor->id);

        $this->assertSame($devedor->id, Movement::query()->findOrFail($lancamento->id)->member_id);
        $this->assertSame($devedor->id, Receipt::query()->findOrFail($recebimento->id)->member_id);
        $this->assertSame('Fulano', Movement::query()->findOrFail($lancamento->id)->member->name);
    }

    public function test_arquivar_o_titular_nao_arquiva_as_origens_dele(): void
    {
        $titular = Member::factory()->create();
        $origem = Origin::factory()->for($titular)->create();

        $this->archive->handle(EntityKind::Member, $titular->id);

        $this->assertFalse(Origin::query()->findOrFail($origem->id)->isArchived());
    }

    public function test_o_resto_dos_campos_nao_muda(): void
    {
        $devedor = Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz']);

        $mudanca = $this->archive->handle(EntityKind::Member, $devedor->id);

        $this->assertSame(['Bia'], Member::query()->findOrFail($devedor->id)->aliases);
        $this->assertSame($mudanca->before['aliases'], $mudanca->after['aliases']);
        $this->assertSame('Beatriz', $mudanca->after['name']);
    }

    // ── o que é recusado (e nada muda) ─────────────────────────────────────────

    #[DataProvider('tipos')]
    public function test_arquivar_de_novo_e_recusado_sem_mudar_a_data(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);
        $this->archive->handle($kind, $alvo->id);
        $final = $kind->isFeminine() ? 'arquivada' : 'arquivado';

        $this->travel(1)->hours();

        $this->assertRecusado($kind, $alvo->id, ucfirst($kind->label())." «Nubank» já está {$final}.");
    }

    #[DataProvider('tipos')]
    public function test_entidade_inexistente_e_recusada(EntityKind $kind): void
    {
        $this->assertRecusado($kind, 999_999, ucfirst($kind->label()).' #999999 não existe.');
    }

    #[DataProvider('tipos')]
    public function test_so_o_tipo_pedido_e_procurado(EntityKind $kind): void
    {
        // O ID de uma entidade de outro tipo não pode ser confundido com o de uma do tipo pedido.
        foreach (EntityKind::cases() as $outro) {
            if ($outro !== $kind) {
                $id = $this->criarEntidade($outro, ['name' => 'Do outro tipo'])->getKey();

                $this->assertRecusado($kind, $id, ucfirst($kind->label())." #{$id} não existe.");
            }
        }
    }
}
