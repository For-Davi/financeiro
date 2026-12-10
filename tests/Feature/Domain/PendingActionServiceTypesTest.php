<?php

namespace Tests\Feature\Domain;

use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\NewEntity;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Domain\Proposals\ArchiveEntityProposal;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RenameEntityProposal;
use App\Domain\Proposals\UnarchiveEntityProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use App\Domain\Services\DecisionResult;
use App\Domain\Support\Money;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\PendingAction;
use App\Models\Receipt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Actions\Concerns\MakesMovementGroups;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/**
 * Confirmar cada um dos 10 tipos de proposta (F2-05): o que foi gravado no domínio e o que foi para
 * o `audit_logs` (a base do `/desfazer`). Banco `financeiro_test`; nomes e valores fictícios.
 */
class PendingActionServiceTypesTest extends TestCase
{
    use MakesMovementGroups;
    use MakesPendingActions;
    use RefreshDatabase;

    private Member $devedor;

    private PendingAction $ultima;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        $this->devedor = Member::factory()->create(['name' => 'Fulano']);
    }

    /** Propõe, confirma como o autor e exige que tenha dado certo. */
    private function confirmar(Proposal $proposta): DecisionResult
    {
        $this->ultima = $this->propor($proposta);

        $resultado = $this->servico->confirm($this->ultima->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status, (string) $resultado->message);

        return $resultado;
    }

    /** @return Collection<int, AuditLog> */
    private function auditoria(): Collection
    {
        return AuditLog::query()->orderBy('id')->get();
    }

    // ---------------------------------------------------------------------
    // lançamentos
    // ---------------------------------------------------------------------

    public function test_alterar_lancamentos(): void
    {
        $grupo = $this->makeGroup(3, '2027-01', $this->devedor, ['description' => 'antes']);
        $ids = array_map(fn (Movement $m): int => (int) $m->id, $grupo);

        $resultado = $this->confirmar(new UpdateMovementsProposal($ids, MovementPatch::none()->description('depois')));

        $this->assertCount(3, $resultado->changes);
        $this->assertSame(['depois'], Movement::query()->pluck('description')->unique()->values()->all());

        $logs = $this->auditoria();

        $this->assertCount(3, $logs);

        foreach ($logs as $log) {
            $this->assertSame('update', $log->action);
            $this->assertSame('movement', $log->subject_type);
            $this->assertSame($this->ultima->id, $log->pending_action_id);
            $this->assertSame($grupo[0]->group_id, $log->group_id);
            $this->assertSame('antes', $log->before['description']);
            $this->assertSame('depois', $log->after['description']);
        }
    }

    public function test_apagar_lancamentos_e_soft_delete_com_o_estado_no_log(): void
    {
        $grupo = $this->makeGroup(2, '2027-01', $this->devedor);
        $ids = array_map(fn (Movement $m): int => (int) $m->id, $grupo);

        $this->confirmar(new DeleteMovementsProposal($ids));

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(2, $this->totalDeLancamentos());

        foreach ($this->auditoria() as $log) {
            $this->assertSame('delete', $log->action);
            $this->assertSame('movement', $log->subject_type);
            $this->assertNull($log->before['deleted_at']);
            $this->assertNotNull($log->after['deleted_at']);
        }
    }

    // ---------------------------------------------------------------------
    // recebimentos
    // ---------------------------------------------------------------------

    public function test_registrar_recebimentos(): void
    {
        $resultado = $this->confirmar(new CreateReceiptsProposal(
            $this->recebimento($this->devedor, '300'),
            $this->recebimento($this->devedor, '50'),
        ));

        $this->assertCount(2, $resultado->changes);
        $this->assertSame(2, $this->totalDeRecebimentos());

        $logs = $this->auditoria();

        $this->assertSame(['300.00', '50.00'], $logs->map(fn (AuditLog $l): string => $l->after['value'])->all());

        foreach ($logs as $log) {
            $this->assertSame('create', $log->action);
            $this->assertSame('receipt', $log->subject_type);
            $this->assertNull($log->before);
            $this->assertNull($log->group_id);
        }

        // `result` é JSON no MySQL, que reordena as chaves: compara o conteúdo, não a ordem.
        $this->assertEquals(
            ['subject_type' => 'receipt', 'ids' => $logs->pluck('subject_id')->all()],
            $this->ultima->fresh()->result,
        );
    }

    public function test_alterar_recebimentos(): void
    {
        $recebimento = Receipt::factory()->for($this->devedor)->create([
            'value' => '300.00',
            'period' => '2026-12',
            'date_receipt' => '2026-12-01',
        ]);

        $this->confirmar(new UpdateReceiptsProposal([$recebimento->id], ReceiptPatch::none()->value(Money::of('250'))));

        $this->assertSame('250.00', $recebimento->fresh()->value);

        $log = $this->auditoria()->sole();

        $this->assertSame('update', $log->action);
        $this->assertSame('receipt', $log->subject_type);
        $this->assertSame($recebimento->id, $log->subject_id);
        $this->assertSame('300.00', $log->before['value']);
        $this->assertSame('250.00', $log->after['value']);
    }

    public function test_alteracao_que_nao_muda_nada_confirma_sem_auditoria(): void
    {
        $recebimento = Receipt::factory()->for($this->devedor)->create([
            'value' => '300.00',
            'period' => '2026-12',
            'date_receipt' => '2026-12-01',
        ]);

        $resultado = $this->confirmar(new UpdateReceiptsProposal([$recebimento->id], ReceiptPatch::none()->value(Money::of('300'))));

        $this->assertSame([], $resultado->changes);
        $this->assertSame(0, $this->totalDeAuditorias());
        $this->assertEquals(['subject_type' => null, 'ids' => []], $this->ultima->fresh()->result);
    }

    public function test_apagar_recebimentos(): void
    {
        $recebimento = Receipt::factory()->for($this->devedor)->create();

        $this->confirmar(new DeleteReceiptsProposal([$recebimento->id]));

        $this->assertSame(0, Receipt::query()->count());
        $this->assertSame(1, $this->totalDeRecebimentos());

        $log = $this->auditoria()->sole();

        $this->assertSame('delete', $log->action);
        $this->assertNull($log->before['deleted_at']);
        $this->assertNotNull($log->after['deleted_at']);
    }

    // ---------------------------------------------------------------------
    // entidades
    // ---------------------------------------------------------------------

    public function test_criar_devedor(): void
    {
        $this->confirmar(new CreateEntityProposal(NewEntity::member('Beatriz', ['Bia'])));

        $criado = Member::query()->where('name', 'Beatriz')->sole();

        $this->assertSame(['Bia'], $criado->aliases);

        $log = $this->auditoria()->sole();

        $this->assertSame('create', $log->action);
        $this->assertSame('member', $log->subject_type);
        $this->assertSame($criado->id, $log->subject_id);
        $this->assertNull($log->before);
        $this->assertSame('Beatriz', $log->after['name']);
        $this->assertSame(['Bia'], $log->after['aliases']);
        $this->assertEquals(['subject_type' => 'member', 'ids' => [$criado->id]], $this->ultima->fresh()->result);
    }

    public function test_criar_origem_com_titular(): void
    {
        $this->confirmar(new CreateEntityProposal(NewEntity::origin('Nubank', OriginKind::Card, 10, $this->devedor->id)));

        $criada = Origin::query()->where('name', 'Nubank')->sole();

        $this->assertSame(10, (int) $criada->payday);
        $this->assertSame($this->devedor->id, (int) $criada->member_id);

        $log = $this->auditoria()->sole();

        $this->assertSame('origin', $log->subject_type);
        $this->assertSame($criada->id, $log->subject_id);
        $this->assertSame('card', $log->after['kind']);
        $this->assertSame(10, $log->after['payday']);
        $this->assertSame($this->devedor->id, $log->after['member_id']);
    }

    public function test_criar_categoria(): void
    {
        $this->confirmar(new CreateEntityProposal(NewEntity::category('Mercado')));

        $criada = Category::query()->where('name', 'Mercado')->sole();

        $log = $this->auditoria()->sole();

        $this->assertSame('category', $log->subject_type);
        $this->assertSame($criada->id, $log->subject_id);
        $this->assertSame('Mercado', $log->after['name']);
    }

    public function test_renomear_entidade_conta_como_alteracao(): void
    {
        $categoria = Category::factory()->create(['name' => 'Mercadinho']);

        $this->confirmar(new RenameEntityProposal(EntityKind::Category, $categoria->id, 'Supermercado'));

        $this->assertSame('Supermercado', $categoria->fresh()->name);

        $log = $this->auditoria()->sole();

        $this->assertSame('update', $log->action);
        $this->assertSame('category', $log->subject_type);
        $this->assertSame('Mercadinho', $log->before['name']);
        $this->assertSame('Supermercado', $log->after['name']);
    }

    public function test_arquivar_e_desarquivar(): void
    {
        $categoria = Category::factory()->create();

        $this->confirmar(new ArchiveEntityProposal(EntityKind::Category, $categoria->id));

        $this->assertNotNull($categoria->fresh()->archived_at);

        $this->confirmar(new UnarchiveEntityProposal(EntityKind::Category, $categoria->id));

        $this->assertNull($categoria->fresh()->archived_at);

        [$arquivou, $desarquivou] = $this->auditoria()->all();

        $this->assertSame('archive', $arquivou->action);
        $this->assertNull($arquivou->before['archived_at']);
        $this->assertNotNull($arquivou->after['archived_at']);

        $this->assertSame('unarchive', $desarquivou->action);
        $this->assertNotNull($desarquivou->before['archived_at']);
        $this->assertNull($desarquivou->after['archived_at']);
    }

    public function test_entidade_que_nao_existe_mais_e_recusada_na_gravacao(): void
    {
        $pendencia = $this->propor(new ArchiveEntityProposal(EntityKind::Category, 987654));

        $resultado = $this->servico->confirm($pendencia->id, $this->autor->telegram_id);

        // Propostas de entidade não são pré-validadas: a Action recusa aqui, com mensagem em português.
        $this->assertSame(DecisionStatus::Refused, $resultado->status);
        $this->assertNotNull($resultado->message);
        $this->assertSame(0, $this->totalDeAuditorias());
    }

    public function test_nome_repetido_e_recusado_na_gravacao(): void
    {
        Category::factory()->create(['name' => 'Mercado']);
        $pendencia = $this->propor(new CreateEntityProposal(NewEntity::category('Mercado')));

        $resultado = $this->servico->confirm($pendencia->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Refused, $resultado->status);
        $this->assertSame(1, Category::query()->count());
    }
}
