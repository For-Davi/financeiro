<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\ArchiveEntity;
use App\Domain\Actions\UnarchiveEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Services\NameResolver;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\TestCase;

/** Desarquivar devedor, origem e categoria (F2-03). Roda no banco financeiro_test. Só nomes fictícios. */
class UnarchiveEntityTest extends TestCase
{
    use RefreshDatabase;
    use SnapshotsDomainState;

    private UnarchiveEntity $unarchive;

    protected function setUp(): void
    {
        parent::setUp();

        $this->unarchive = app(UnarchiveEntity::class);
    }

    private function assertRecusado(EntityKind $kind, int $id, string $trecho): void
    {
        $antes = $this->estadoDasEntidades();

        try {
            $this->unarchive->handle($kind, $id);
            $this->fail('O desarquivamento deveria ter sido recusado.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertSame($antes, $this->estadoDasEntidades(), 'nada pode ter mudado');
    }

    #[DataProvider('tipos')]
    public function test_desarquiva_e_devolve_antes_e_depois(EntityKind $kind): void
    {
        $entidade = $this->criarEntidade($kind, ['name' => 'Nubank', 'archived_at' => now()]);

        $mudanca = $this->unarchive->handle($kind, $entidade->id);

        $this->assertSame($kind, $mudanca->kind);
        $this->assertSame($entidade->id, $mudanca->id);
        $this->assertNotNull($mudanca->before['archived_at']);
        $this->assertNull($mudanca->after['archived_at']);
        $this->assertSame(['archived_at'], $this->camposAlterados($mudanca));
        $this->assertFalse($kind->modelClass()::query()->findOrFail($entidade->id)->isArchived());
    }

    #[DataProvider('tipos')]
    public function test_volta_ao_catalogo_e_a_resolucao_de_nomes(EntityKind $kind): void
    {
        $entidade = $this->criarEntidade($kind, ['name' => 'Nubank', 'archived_at' => now()]);

        $this->unarchive->handle($kind, $entidade->id);

        $resolucao = app(NameResolver::class)->resolve($kind, 'nubank');

        $this->assertTrue($resolucao->isExact());
        $this->assertSame($entidade->id, $resolucao->entity()->id);
    }

    #[DataProvider('tipos')]
    public function test_arquivar_e_desarquivar_devolve_a_entidade_ao_estado_de_antes(EntityKind $kind): void
    {
        $entidade = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $arquivou = app(ArchiveEntity::class)->handle($kind, $entidade->id);
        $desarquivou = $this->unarchive->handle($kind, $entidade->id);

        $this->assertSame($arquivou->before, $desarquivou->after);
        $this->assertSame($arquivou->after, $desarquivou->before);
    }

    public function test_so_a_entidade_pedida_volta(): void
    {
        $alvo = $this->criarEntidade(EntityKind::Category, ['name' => 'Mercado', 'archived_at' => now()]);
        $outra = $this->criarEntidade(EntityKind::Category, ['name' => 'Saúde', 'archived_at' => now()]);

        $this->unarchive->handle(EntityKind::Category, $alvo->id);

        $this->assertFalse($alvo->fresh()->isArchived());
        $this->assertTrue($outra->fresh()->isArchived());
    }

    // ── o nome pode ter sido tomado enquanto estava arquivada ──────────────────

    #[DataProvider('tipos')]
    public function test_nome_ja_tomado_por_outra_ativa_recusa_o_desarquivamento(EntityKind $kind): void
    {
        $arquivada = $this->criarEntidade($kind, ['name' => 'Itaú', 'archived_at' => now()]);
        $this->criarEntidade($kind, ['name' => 'ITAU']);
        $label = $kind->label();

        $this->assertRecusado($kind, $arquivada->id, "Não dá para desarquivar {$label} «Itaú»: já existe {$label} «ITAU» com esse nome.");
    }

    #[DataProvider('tipos')]
    public function test_de_duas_arquivadas_com_o_mesmo_nome_so_a_primeira_a_voltar_fica_ativa(EntityKind $kind): void
    {
        $primeira = $this->criarEntidade($kind, ['name' => 'Itaú', 'archived_at' => now()]);
        $segunda = $this->criarEntidade($kind, ['name' => 'Itaú', 'archived_at' => now()]);

        $this->unarchive->handle($kind, $primeira->id);

        $this->assertRecusado($kind, $segunda->id, 'já existe');
    }

    public function test_apelido_ja_tomado_por_outro_devedor_ativo_recusa_o_desarquivamento(): void
    {
        $arquivado = Member::factory()->archived()->withAliases('Bia')->create(['name' => 'Ana']);
        Member::factory()->withAliases('bia')->create(['name' => 'Beatriz']);

        $this->assertRecusado(
            EntityKind::Member,
            $arquivado->id,
            'Não dá para desarquivar devedor «Ana»: já existe devedor «Beatriz» com esse apelido.',
        );
    }

    #[DataProvider('tipos')]
    public function test_nome_de_outra_arquivada_ou_so_parecido_nao_bloqueia(EntityKind $kind): void
    {
        $arquivada = $this->criarEntidade($kind, ['name' => 'Nubank', 'archived_at' => now()]);
        $this->criarEntidade($kind, ['name' => 'Nubank', 'archived_at' => now()]);
        $this->criarEntidade($kind, ['name' => 'Nu Bank']);

        $mudanca = $this->unarchive->handle($kind, $arquivada->id);

        $this->assertNull($mudanca->after['archived_at']);
    }

    // ── o que é recusado (e nada muda) ─────────────────────────────────────────

    #[DataProvider('tipos')]
    public function test_entidade_que_nao_esta_arquivada_e_recusada(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);
        $final = $kind->isFeminine() ? 'arquivada' : 'arquivado';

        $this->assertRecusado($kind, $alvo->id, ucfirst($kind->label())." «Nubank» não está {$final}.");
    }

    #[DataProvider('tipos')]
    public function test_entidade_inexistente_e_recusada(EntityKind $kind): void
    {
        $this->assertRecusado($kind, 999_999, ucfirst($kind->label()).' #999999 não existe.');
    }
}
