<?php

namespace Tests\Feature\Panel;

use App\Actions\Entities\ManageEntities;
use App\Domain\Actions\ActionException;
use App\Domain\Actions\EntityChange;
use App\Domain\Actions\NewEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\TestCase;

/**
 * F6-06: o que o administrador faz nos cadastros fica em `audit_logs`, com autor do painel e na mesma transação da
 * gravação, e a tela de histórico mostra em português. Nomes fictícios. (O conflito com o `/desfazer` do bot:
 * `EntityUndoConflictTest`.)
 */
class EntityAuditTest extends TestCase
{
    use RefreshDatabase;
    use SnapshotsDomainState;

    private User $admin;

    private ManageEntities $entities;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
        $this->entities = app(ManageEntities::class);
    }

    private function unicaLinha(): AuditLog
    {
        return AuditLog::query()->sole();
    }

    private function assertAutorDoPainel(AuditLog $log, EntityKind $kind, int $id, string $acao): void
    {
        $this->assertSame($this->admin->id, (int) $log->user_id);
        $this->assertNull($log->telegram_user_id);
        $this->assertNull($log->pending_action_id, 'linha do painel não tem pendência: o /desfazer do bot não a alcança');
        $this->assertNull($log->group_id);
        $this->assertSame($acao, $log->action);
        $this->assertSame($kind->value, $log->subject_type);
        $this->assertSame($id, $log->subject_id);
        $this->assertSame($this->admin->id, $log->panelUser->id);
    }

    /** @return list<array<string, mixed>> as linhas da tela de histórico, como o navegador as recebe */
    private function historicoVisto(?User $quem = null): array
    {
        return $this->actingAs($quem ?? User::factory()->viewer()->create())
            ->get('/historico')
            ->assertOk()
            ->viewData('page')['props']['entries']['data'];
    }

    // ------------------------------------------------------------ o que grava

    #[DataProvider('tipos')]
    public function test_criar_registra_o_cadastro_novo(EntityKind $kind): void
    {
        $this->entities->create($this->admin, $this->novaEntidade($kind, 'Nubank'));

        $criado = $kind->modelClass()::query()->sole();
        $log = $this->unicaLinha();

        $this->assertAutorDoPainel($log, $kind, (int) $criado->getKey(), 'create');
        $this->assertNull($log->before);
        $this->assertEquals(EntityChange::snapshot($criado), $log->after);
        $this->assertSame('Nubank', $log->after['name']);
    }

    public function test_criar_origem_registra_tipo_vencimento_e_titular(): void
    {
        $titular = Member::factory()->create(['name' => 'Fulano']);

        $this->entities->create($this->admin, NewEntity::origin('Nubank', OriginKind::Card, 10, $titular->id));

        $this->assertEquals(
            ['name' => 'Nubank', 'kind' => 'card', 'payday' => 10, 'member_id' => $titular->id, 'archived_at' => null],
            $this->unicaLinha()->after,
        );
    }

    public function test_editar_a_origem_registra_o_antes_e_o_depois(): void
    {
        $antigo = Member::factory()->create(['name' => 'Fulano']);
        $novo = Member::factory()->create(['name' => 'Beatriz']);
        $origem = Origin::factory()->for($antigo)->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);

        $this->entities->update($this->admin, $origem->id, NewEntity::origin('Nu Pagamentos', OriginKind::Bank, 25, $novo->id));

        $log = $this->unicaLinha();

        $this->assertAutorDoPainel($log, EntityKind::Origin, $origem->id, 'update');
        $this->assertEquals(['name' => 'Nubank', 'kind' => 'card', 'payday' => 10, 'member_id' => $antigo->id, 'archived_at' => null], $log->before);
        $this->assertEquals(['name' => 'Nu Pagamentos', 'kind' => 'bank', 'payday' => 25, 'member_id' => $novo->id, 'archived_at' => null], $log->after);
    }

    public function test_editar_o_devedor_registra_os_apelidos(): void
    {
        $devedor = Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz']);

        $this->entities->update($this->admin, $devedor->id, NewEntity::member('Beatriz', ['Bibi', 'Bea']));

        $log = $this->unicaLinha();

        $this->assertAutorDoPainel($log, EntityKind::Member, $devedor->id, 'update');
        $this->assertSame(['Bia'], $log->before['aliases']);
        $this->assertSame(['Bibi', 'Bea'], $log->after['aliases']);
    }

    #[DataProvider('tipos')]
    public function test_arquivar_e_desarquivar_registram_a_situacao(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->travelTo('2026-12-14 10:30:00');
        $this->entities->archive($this->admin, $kind, (int) $alvo->getKey());

        $arquivou = $this->unicaLinha();
        $this->assertAutorDoPainel($arquivou, $kind, (int) $alvo->getKey(), 'archive');
        $this->assertNull($arquivou->before['archived_at']);
        $this->assertSame('2026-12-14 10:30:00', $arquivou->after['archived_at']);

        $this->entities->unarchive($this->admin, $kind, (int) $alvo->getKey());

        $desarquivou = AuditLog::query()->orderByDesc('id')->first();
        $this->assertAutorDoPainel($desarquivou, $kind, (int) $alvo->getKey(), 'unarchive');
        $this->assertSame('2026-12-14 10:30:00', $desarquivou->before['archived_at']);
        $this->assertNull($desarquivou->after['archived_at']);
    }

    #[DataProvider('tipos')]
    public function test_salvar_sem_mudar_nada_nao_entra_no_historico(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank', ...($kind === EntityKind::Origin ? ['kind' => OriginKind::Card, 'payday' => 10, 'member_id' => null] : [])]);

        $desejado = match ($kind) {
            EntityKind::Member => NewEntity::member('Nubank'),
            EntityKind::Origin => NewEntity::origin('Nubank', OriginKind::Card, 10),
            EntityKind::Category => NewEntity::category('Nubank'),
        };

        $this->entities->update($this->admin, (int) $alvo->getKey(), $desejado);

        $this->assertSame(0, AuditLog::query()->count());
    }

    #[DataProvider('tipos')]
    public function test_acao_recusada_nao_registra_nada(EntityKind $kind): void
    {
        $this->criarEntidade($kind, ['name' => 'Itaú']);
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);
        $arquivado = $this->criarEntidade($kind, ['name' => 'Velho', 'archived_at' => now()]);
        $antes = $this->estadoDasEntidades();

        $this->assertThrows(fn () => $this->entities->create($this->admin, $this->novaEntidade($kind, 'Itaú')), ActionException::class);
        $this->assertThrows(fn () => $this->entities->update($this->admin, (int) $alvo->getKey(), $this->novaEntidade($kind, 'Itaú')), ActionException::class);
        $this->assertThrows(fn () => $this->entities->update($this->admin, (int) $arquivado->getKey(), $this->novaEntidade($kind, 'Novo')), ActionException::class);
        $this->assertThrows(fn () => $this->entities->archive($this->admin, $kind, (int) $arquivado->getKey()), ActionException::class);
        $this->assertThrows(fn () => $this->entities->unarchive($this->admin, $kind, (int) $alvo->getKey()), ActionException::class);

        $this->assertSame(0, AuditLog::query()->count());
        $this->assertSame($antes, $this->estadoDasEntidades());
    }

    // -------------------------------------------------------- uma transação só

    /** @return array<string, array{0: string}> */
    public static function acoes(): array
    {
        return ['criar' => ['criar'], 'editar' => ['editar'], 'arquivar' => ['arquivar'], 'desarquivar' => ['desarquivar']];
    }

    /** Ou a mudança e o registro ficam os dois, ou nenhum: nada muda sem deixar rastro. */
    #[DataProvider('acoes')]
    public function test_se_o_registro_falhar_a_mudanca_nao_fica(string $acao): void
    {
        $alvo = $this->criarEntidade(EntityKind::Category, ['name' => 'Nubank', ...($acao === 'desarquivar' ? ['archived_at' => now()] : [])]);
        $antes = $this->estadoDasEntidades();

        DB::listen(function ($consulta): void {
            if (str_starts_with($consulta->sql, 'insert into `audit_logs`')) {
                throw new RuntimeException('o histórico falhou');
            }
        });

        $this->assertThrows(fn () => match ($acao) {
            'criar' => $this->entities->create($this->admin, NewEntity::category('Outra')),
            'editar' => $this->entities->update($this->admin, $alvo->id, NewEntity::category('Outro nome')),
            'arquivar' => $this->entities->archive($this->admin, EntityKind::Category, $alvo->id),
            'desarquivar' => $this->entities->unarchive($this->admin, EntityKind::Category, $alvo->id),
        }, RuntimeException::class);

        $this->assertSame($antes, $this->estadoDasEntidades());
        $this->assertSame(0, AuditLog::query()->count());
    }

    // ------------------------------------------------------- tela de histórico

    public function test_o_historico_mostra_a_edicao_da_origem_em_portugues(): void
    {
        $antigo = Member::factory()->create(['name' => 'Fulano']);
        $novo = Member::factory()->create(['name' => 'Beatriz']);
        $origem = Origin::factory()->for($antigo)->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);

        $this->entities->update($this->admin, $origem->id, NewEntity::origin('Nu Pagamentos', OriginKind::Bank, 25, $novo->id));

        $linhas = $this->historicoVisto();

        $this->assertCount(1, $linhas);
        $this->assertSame('Ana', $linhas[0]['author']);
        $this->assertSame('panel', $linhas[0]['source']);
        $this->assertSame('Alterou', $linhas[0]['action']);
        $this->assertSame("Origem #{$origem->id}", $linhas[0]['subject']);
        $this->assertSame('Nu Pagamentos', $linhas[0]['summary']);
        $this->assertFalse($linhas[0]['is_new']);
        $this->assertSame([
            ['field' => 'Nome', 'from' => 'Nubank', 'to' => 'Nu Pagamentos'],
            ['field' => 'Tipo', 'from' => 'cartão', 'to' => 'banco'],
            ['field' => 'Dia de vencimento', 'from' => '10', 'to' => '25'],
            ['field' => 'Titular', 'from' => 'Fulano', 'to' => 'Beatriz'],
        ], $linhas[0]['changes']);
    }

    public function test_o_historico_mostra_os_apelidos_do_devedor(): void
    {
        $devedor = Member::factory()->create(['name' => 'Beatriz']);

        $this->entities->update($this->admin, $devedor->id, NewEntity::member('Beatriz', ['Bia']));
        $this->entities->update($this->admin, $devedor->id, NewEntity::member('Beatriz', ['Bibi', 'Bea']));

        $linhas = $this->historicoVisto();

        // Mais novos primeiro.
        $this->assertSame([['field' => 'Apelidos', 'from' => 'Bia', 'to' => 'Bibi, Bea']], $linhas[0]['changes']);
        $this->assertSame([['field' => 'Apelidos', 'from' => null, 'to' => 'Bia']], $linhas[1]['changes']);
    }

    public function test_o_historico_mostra_a_criacao_e_o_arquivamento(): void
    {
        $this->entities->create($this->admin, NewEntity::category('Mercado'));
        $categoria = Category::query()->sole();
        $this->entities->archive($this->admin, EntityKind::Category, $categoria->id);
        $this->entities->unarchive($this->admin, EntityKind::Category, $categoria->id);

        [$desarquivou, $arquivou, $criou] = $this->historicoVisto();

        $this->assertSame(['Criou', true, "Categoria #{$categoria->id}", 'Mercado'], [$criou['action'], $criou['is_new'], $criou['subject'], $criou['summary']]);
        $this->assertSame([['field' => 'Nome', 'from' => null, 'to' => 'Mercado']], $criou['changes']);

        $this->assertSame('Arquivou', $arquivou['action']);
        $this->assertSame([['field' => 'Situação', 'from' => 'Ativa', 'to' => 'Arquivada']], $arquivou['changes']);

        $this->assertSame('Desarquivou', $desarquivou['action']);
        $this->assertSame([['field' => 'Situação', 'from' => 'Arquivada', 'to' => 'Ativa']], $desarquivou['changes']);
    }

    public function test_o_administrador_tambem_ve_o_que_fez(): void
    {
        $this->entities->create($this->admin, NewEntity::category('Mercado'));

        $this->assertCount(1, $this->historicoVisto($this->admin));
    }
}
