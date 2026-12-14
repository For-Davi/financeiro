<?php

namespace Tests\Feature\Domain;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\NewEntity;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\UndoOperation;
use App\Domain\Proposals\ArchiveEntityProposal;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RenameEntityProposal;
use App\Domain\Proposals\UnarchiveEntityProposal;
use App\Domain\Proposals\UndoProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use App\Domain\Services\DecisionResult;
use App\Domain\Services\UndoPlanner;
use App\Domain\Support\Money;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Models\TelegramUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Actions\Concerns\MakesMovementGroups;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/**
 * O `/desfazer` no domínio (F2-09), sem Telegram: reverter cada tipo de ação confirmada a partir do
 * `audit_logs`, escolher a última ação desfazível do usuário e recusar (sem mudar nada) quando a ação
 * não é dele, já foi desfeita ou as linhas mudaram depois. Banco `financeiro_test`; nomes fictícios.
 */
class UndoActionTest extends TestCase
{
    use MakesMovementGroups;
    use MakesPendingActions;
    use RefreshDatabase;

    private Member $devedor;

    private UndoPlanner $planejador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        $this->devedor = Member::factory()->create(['name' => 'Fulano']);
        $this->planejador = $this->app->make(UndoPlanner::class);
    }

    // ---------------------------------------------------------------------
    // apoio
    // ---------------------------------------------------------------------

    /** Propõe e confirma como o autor; passa 1 minuto depois, para as ações terem horários diferentes. */
    private function confirmar(Proposal $proposta): PendingAction
    {
        $pendencia = $this->propor($proposta);
        $resultado = $this->servico->confirm($pendencia->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status, (string) $resultado->message);
        $this->travel(1)->minutes();

        return $pendencia->fresh();
    }

    private function propostaDeDesfazer(?PendingAction $alvo = null): UndoProposal
    {
        $alvo ??= $this->planejador->lastUndoable($this->autor->id);

        $this->assertNotNull($alvo, 'devia haver uma ação para desfazer');

        return new UndoProposal($alvo->id, $this->autor->id);
    }

    /** Propõe o desfazer da ação (padrão: a última) e confirma. */
    private function desfazer(?PendingAction $alvo = null): DecisionResult
    {
        $pendencia = $this->propor($this->propostaDeDesfazer($alvo));

        return $this->servico->confirm($pendencia->id, $this->autor->telegram_id);
    }

    private function desfazerComSucesso(?PendingAction $alvo = null): DecisionResult
    {
        $resultado = $this->desfazer($alvo);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status, (string) $resultado->message);

        return $resultado;
    }

    /** @return list<string> as mensagens de erro de uma proposta de desfazer que não pôde ser aceita */
    private function recusas(UndoProposal $proposta): array
    {
        $resultado = $this->servico->propose($this->autor, $this->autor->telegram_id, $proposta);

        $this->assertFalse($resultado->accepted(), 'o desfazer devia ser recusado');

        return $resultado->validation->errorMessages();
    }

    /** @param  list<int>  $ids */
    private function lancamentosDe(array $ids): array
    {
        return Movement::query()->withTrashed()->whereKey($ids)->orderBy('id')->get()->all();
    }

    private function idsAuditados(PendingAction $pendencia): array
    {
        return AuditLog::query()->where('pending_action_id', $pendencia->id)->orderBy('id')->pluck('subject_id')->map(fn ($id): int => (int) $id)->all();
    }

    private function outroAdmin(): TelegramUser
    {
        $outro = TelegramUser::factory()->admin()->create();
        $this->tornarAdmin($outro);

        return $outro;
    }

    // ---------------------------------------------------------------------
    // lançamentos
    // ---------------------------------------------------------------------

    public function test_desfazer_um_lancamento_criado_apaga_todas_as_parcelas(): void
    {
        $criada = $this->confirmar($this->propostaDeLancar($this->devedor, '100', 3));

        $plano = $this->planejador->plan($this->propostaDeDesfazer());
        $this->assertTrue($plano->isValid());
        $this->assertSame([UndoOperation::Remove, UndoOperation::Remove, UndoOperation::Remove], array_map(fn ($p) => $p->operation, $plano->steps));

        $resultado = $this->desfazerComSucesso();

        $this->assertCount(3, $resultado->changes);
        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(3, $this->totalDeLancamentos(), 'nada é removido do banco: soft delete');
        $this->assertSame(PendingStatus::Confirmed, $criada->fresh()->status, 'a ação original segue confirmada');

        $desfeitas = AuditLog::query()->where('action', 'undo')->orderBy('id')->get();
        $this->assertCount(3, $desfeitas, 'uma linha de auditoria por parcela desfeita');
        $this->assertSame($this->idsAuditados($criada), $desfeitas->pluck('subject_id')->map(fn ($id): int => (int) $id)->all());

        foreach ($desfeitas as $log) {
            $this->assertSame('movement', $log->subject_type);
            $this->assertNull($log->before['deleted_at']);
            $this->assertNotNull($log->after['deleted_at']);
            $this->assertNotSame($criada->id, $log->pending_action_id, 'a linha pertence ao desfazer, não à ação original');
        }

        $this->assertSame(3, AuditLog::query()->where('action', 'create')->count(), 'o rastro original continua');
    }

    public function test_desfazer_apagar_restaura_as_parcelas(): void
    {
        $grupo = $this->makeGroup(2, '2027-01', $this->devedor);
        $ids = array_map(fn (Movement $m): int => (int) $m->id, $grupo);
        $antes = $this->estadoDosLancamentos();

        $this->confirmar(new DeleteMovementsProposal($ids));
        $this->assertSame(0, Movement::query()->count());

        $plano = $this->planejador->plan($this->propostaDeDesfazer());
        $this->assertSame([UndoOperation::Restore, UndoOperation::Restore], array_map(fn ($p) => $p->operation, $plano->steps));

        $this->desfazerComSucesso();

        $this->assertSame(2, Movement::query()->count());
        $this->assertSame($antes, $this->estadoDosLancamentos(), 'as linhas voltam exatamente como eram');
    }

    public function test_desfazer_alterar_devolve_os_campos(): void
    {
        $grupo = $this->makeGroup(2, '2027-01', $this->devedor, ['description' => 'antes']);
        $ids = array_map(fn (Movement $m): int => (int) $m->id, $grupo);
        $antes = $this->estadoDosLancamentos();

        $this->confirmar(new UpdateMovementsProposal($ids, MovementPatch::none()->description('depois')->value(Money::of('7'))));
        $this->assertSame(['depois'], Movement::query()->pluck('description')->unique()->values()->all());

        $plano = $this->planejador->plan($this->propostaDeDesfazer());
        $this->assertSame([UndoOperation::Revert, UndoOperation::Revert], array_map(fn ($p) => $p->operation, $plano->steps));

        $this->desfazerComSucesso();

        $this->assertSame($antes, $this->estadoDosLancamentos());
    }

    // ---------------------------------------------------------------------
    // recebimentos
    // ---------------------------------------------------------------------

    public function test_desfazer_registrar_recebimento_apaga_o_recebimento(): void
    {
        $this->confirmar(new CreateReceiptsProposal($this->recebimento($this->devedor, '300')));
        $this->assertSame(1, Receipt::query()->count());

        $this->desfazerComSucesso();

        $this->assertSame(0, Receipt::query()->count());
        $this->assertSame(1, $this->totalDeRecebimentos());
    }

    public function test_desfazer_alterar_recebimento_volta_o_valor(): void
    {
        $recebimento = Receipt::factory()->for($this->devedor)->create(['value' => '300.00', 'period' => '2026-12', 'date_receipt' => '2026-12-01']);

        $this->confirmar(new UpdateReceiptsProposal([$recebimento->id], ReceiptPatch::none()->value(Money::of('250'))));
        $this->assertSame('250.00', $recebimento->fresh()->value);

        $this->desfazerComSucesso();

        $this->assertSame('300.00', $recebimento->fresh()->value);
    }

    public function test_desfazer_apagar_recebimento_restaura(): void
    {
        $recebimento = Receipt::factory()->for($this->devedor)->create();

        $this->confirmar(new DeleteReceiptsProposal([$recebimento->id]));
        $this->assertSame(0, Receipt::query()->count());

        $this->desfazerComSucesso();

        $this->assertSame(1, Receipt::query()->count());
        $this->assertNull($recebimento->fresh()->deleted_at);
    }

    // ---------------------------------------------------------------------
    // entidades (nunca são excluídas)
    // ---------------------------------------------------------------------

    public function test_desfazer_criar_entidade_arquiva_em_vez_de_excluir(): void
    {
        $this->confirmar(new CreateEntityProposal(NewEntity::category('Mercado')));
        $categoria = Category::query()->where('name', 'Mercado')->sole();

        $plano = $this->planejador->plan($this->propostaDeDesfazer());
        $this->assertSame([UndoOperation::Archive], array_map(fn ($p) => $p->operation, $plano->steps));

        $this->desfazerComSucesso();

        $this->assertNotNull($categoria->fresh()->archived_at, 'a linha continua no banco, arquivada');

        $log = AuditLog::query()->where('action', 'undo')->sole();
        $this->assertSame('category', $log->subject_type);
        $this->assertNull($log->before['archived_at']);
        $this->assertNotNull($log->after['archived_at']);
    }

    public function test_desfazer_renomear_volta_o_nome(): void
    {
        $categoria = Category::factory()->create(['name' => 'Mercadinho']);

        $this->confirmar(new RenameEntityProposal(EntityKind::Category, $categoria->id, 'Supermercado'));

        $plano = $this->planejador->plan($this->propostaDeDesfazer());
        $this->assertSame([UndoOperation::Rename], array_map(fn ($p) => $p->operation, $plano->steps));

        $this->desfazerComSucesso();

        $this->assertSame('Mercadinho', $categoria->fresh()->name);
    }

    public function test_desfazer_arquivar_desarquiva_e_desfazer_desarquivar_arquiva(): void
    {
        $categoria = Category::factory()->create();

        $this->confirmar(new ArchiveEntityProposal(EntityKind::Category, $categoria->id));
        $this->assertNotNull($categoria->fresh()->archived_at);

        $this->desfazerComSucesso();
        $this->assertNull($categoria->fresh()->archived_at, 'arquivar desfeito = desarquivada');

        $this->travel(1)->minutes();
        $this->confirmar(new ArchiveEntityProposal(EntityKind::Category, $categoria->id));
        $this->confirmar(new UnarchiveEntityProposal(EntityKind::Category, $categoria->id));
        $this->assertNull($categoria->fresh()->archived_at);

        $this->desfazerComSucesso();
        $this->assertNotNull($categoria->fresh()->archived_at, 'desarquivar desfeito = arquivada de novo');
    }

    public function test_desfazer_renomear_recusa_se_o_nome_antigo_ja_e_de_outra(): void
    {
        $categoria = Category::factory()->create(['name' => 'Mercadinho']);
        $this->confirmar(new RenameEntityProposal(EntityKind::Category, $categoria->id, 'Supermercado'));
        Category::factory()->create(['name' => 'Mercadinho']);

        $resultado = $this->desfazer();

        $this->assertSame(DecisionStatus::Refused, $resultado->status);
        $this->assertSame('Supermercado', $categoria->fresh()->name, 'nada foi revertido');
    }

    // ---------------------------------------------------------------------
    // qual ação desfazer
    // ---------------------------------------------------------------------

    public function test_desfaz_a_ultima_acao_e_pedir_de_novo_volta_a_anterior(): void
    {
        $alfa = $this->confirmar(new CreateEntityProposal(NewEntity::category('Alfa')));
        $beta = $this->confirmar(new CreateEntityProposal(NewEntity::category('Beta')));

        $this->assertSame($beta->id, $this->planejador->lastUndoable($this->autor->id)?->id);

        $this->desfazerComSucesso();

        $this->assertNotNull(Category::query()->where('name', 'Beta')->sole()->archived_at);
        $this->assertNull(Category::query()->where('name', 'Alfa')->sole()->archived_at);
        $this->assertSame($alfa->id, $this->planejador->lastUndoable($this->autor->id)?->id, 'a ação já desfeita sai da fila');

        $this->travel(1)->minutes();
        $this->desfazerComSucesso();

        $this->assertNotNull(Category::query()->where('name', 'Alfa')->sole()->archived_at);
        $this->assertNull($this->planejador->lastUndoable($this->autor->id), 'não sobrou nada');
    }

    public function test_sem_nenhuma_acao_confirmada_nao_ha_o_que_desfazer(): void
    {
        $this->assertNull($this->planejador->lastUndoable($this->autor->id));
    }

    public function test_so_conta_acao_confirmada_com_linhas_no_log(): void
    {
        // pendente (ainda sem clique)
        $this->propor(new CreateEntityProposal(NewEntity::category('Pendente')));

        // cancelada
        $cancelada = $this->propor(new CreateEntityProposal(NewEntity::category('Cancelada')));
        $this->servico->cancel($cancelada->id, $this->autor->telegram_id);

        // confirmada que não mudou nada (sem linhas no log)
        $recebimento = Receipt::factory()->for($this->devedor)->create(['value' => '300.00', 'period' => '2026-12', 'date_receipt' => '2026-12-01']);
        $this->confirmar(new UpdateReceiptsProposal([$recebimento->id], ReceiptPatch::none()->value(Money::of('300'))));
        $this->assertSame(0, $this->totalDeAuditorias());

        $this->assertNull($this->planejador->lastUndoable($this->autor->id));
    }

    public function test_acao_de_outro_usuario_nao_e_candidata(): void
    {
        $outro = $this->outroAdmin();
        $dele = $this->propor(new CreateEntityProposal(NewEntity::category('Dele')), $outro);
        $this->servico->confirm($dele->id, $outro->telegram_id);
        $minha = $this->confirmar(new CreateEntityProposal(NewEntity::category('Minha')));

        $this->assertSame($minha->id, $this->planejador->lastUndoable($this->autor->id)?->id);
        $this->assertSame($dele->id, $this->planejador->lastUndoable($outro->id)?->id);
    }

    public function test_um_desfazer_nao_e_candidato_a_ser_desfeito(): void
    {
        $this->confirmar(new CreateEntityProposal(NewEntity::category('Unica')));
        $this->desfazerComSucesso();

        $this->assertNull($this->planejador->lastUndoable($this->autor->id), 'o desfazer não entra na fila do próprio desfazer');
    }

    // ---------------------------------------------------------------------
    // recusas
    // ---------------------------------------------------------------------

    public function test_nao_desfaz_um_desfazer(): void
    {
        $this->confirmar(new CreateEntityProposal(NewEntity::category('Unica')));
        $this->desfazerComSucesso();
        $desfazer = PendingAction::query()->where('type', 'undo')->sole();

        $erros = $this->recusas(new UndoProposal($desfazer->id, $this->autor->id));

        $this->assertSame(['Não dá para desfazer um desfazer. Se quiser a ação de volta, peça de novo.'], $erros);
    }

    public function test_nao_desfaz_duas_vezes_a_mesma_acao(): void
    {
        $alvo = $this->confirmar(new CreateEntityProposal(NewEntity::category('Unica')));
        $this->desfazerComSucesso($alvo);

        $this->assertSame(['Essa ação já foi desfeita.'], $this->recusas(new UndoProposal($alvo->id, $this->autor->id)));
    }

    public function test_duas_propostas_de_desfazer_a_mesma_acao_so_a_primeira_vale(): void
    {
        $alvo = $this->confirmar(new CreateEntityProposal(NewEntity::category('Unica')));
        $primeira = $this->propor(new UndoProposal($alvo->id, $this->autor->id));
        $segunda = $this->propor(new UndoProposal($alvo->id, $this->autor->id));

        $this->assertSame(DecisionStatus::Confirmed, $this->servico->confirm($primeira->id, $this->autor->telegram_id)->status);

        $resultado = $this->servico->confirm($segunda->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Refused, $resultado->status);
        $this->assertSame('Essa ação já foi desfeita.', $resultado->message);
        $this->assertSame(1, AuditLog::query()->where('action', 'undo')->count());
    }

    public function test_confirmar_o_desfazer_duas_vezes_desfaz_uma_vez_so(): void
    {
        $this->confirmar($this->propostaDeLancar($this->devedor, '100', 2));
        $pendencia = $this->propor($this->propostaDeDesfazer());

        $this->servico->confirm($pendencia->id, $this->autor->telegram_id);
        $segundo = $this->servico->confirm($pendencia->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::AlreadyHandled, $segundo->status);
        $this->assertSame(2, AuditLog::query()->where('action', 'undo')->count());
    }

    public function test_nao_desfaz_acao_de_outro_usuario(): void
    {
        $outro = $this->outroAdmin();
        $dele = $this->propor(new CreateEntityProposal(NewEntity::category('Dele')), $outro);
        $this->servico->confirm($dele->id, $outro->telegram_id);

        // Alguém tentando passar o alvo alheio com o próprio ID no payload: o alvo não é dele.
        $resultado = $this->servico->propose($this->autor, $this->autor->telegram_id, new UndoProposal($dele->id, $this->autor->id));

        $this->assertFalse($resultado->accepted());
        $this->assertSame(['Não encontrei a ação que seria desfeita.'], $resultado->validation->errorMessages());

        // E propor em nome de outro (authorId diferente de quem propõe) nem chega à validação.
        $this->expectException(ActionException::class);
        $this->expectExceptionMessage('Só dá para desfazer as suas próprias ações.');

        $this->servico->propose($this->autor, $this->autor->telegram_id, new UndoProposal($dele->id, $outro->id));
    }

    public function test_alvo_inexistente_ou_com_id_invalido_e_recusado(): void
    {
        $this->assertSame(['Não encontrei a ação que seria desfeita.'], $this->recusas(new UndoProposal('00000000-0000-4000-8000-000000000000', $this->autor->id)));
        $this->assertSame(['Não encontrei a ação que seria desfeita.'], $this->recusas(new UndoProposal('isto-nao-e-um-uuid', $this->autor->id)));
    }

    public function test_acao_que_ainda_nao_foi_confirmada_nao_se_desfaz(): void
    {
        $pendente = $this->propor(new CreateEntityProposal(NewEntity::category('Pendente')));

        $this->assertSame(['Essa ação não foi confirmada, então não há o que desfazer.'], $this->recusas(new UndoProposal($pendente->id, $this->autor->id)));
    }

    public function test_leitor_nao_pode_pedir_o_desfazer(): void
    {
        $alvo = $this->confirmar(new CreateEntityProposal(NewEntity::category('Unica')));
        $this->removerAdmins();

        $this->expectException(ActionException::class);
        $this->expectExceptionMessage('Só quem administra o bot pode pedir alterações.');

        $this->servico->propose($this->autor, $this->autor->telegram_id, new UndoProposal($alvo->id, $this->autor->id));
    }

    // ---------------------------------------------------------------------
    // conflitos: a linha mudou depois da ação
    // ---------------------------------------------------------------------

    public function test_parcela_alterada_depois_impede_desfazer_e_diz_qual(): void
    {
        $criada = $this->confirmar($this->propostaDeLancar($this->devedor, '100', 3));
        $ids = $this->idsAuditados($criada);

        Movement::query()->whereKey($ids[1])->update(['description' => 'mexi depois']);

        $erros = $this->recusas($this->propostaDeDesfazer());

        $this->assertSame(["O lançamento #{$ids[1]} mudou depois dessa ação: não dá para desfazer sem perder essa mudança."], $erros);
    }

    public function test_varias_parcelas_alteradas_listam_ate_cinco_e_resumem_o_resto(): void
    {
        $criada = $this->confirmar($this->propostaDeLancar($this->devedor, '10', 7));
        $ids = $this->idsAuditados($criada);

        Movement::query()->whereKey($ids)->update(['description' => 'mexi depois']);

        $listados = implode(', ', array_map(fn (int $id): string => "#{$id}", array_slice($ids, 0, 5)));

        $this->assertSame(
            ["Os lançamentos {$listados} e mais 2 mudaram depois dessa ação: não dá para desfazer sem perder essas mudanças."],
            $this->recusas($this->propostaDeDesfazer()),
        );
    }

    public function test_linha_apagada_depois_tambem_e_conflito(): void
    {
        $criada = $this->confirmar($this->propostaDeLancar($this->devedor, '100', 1));
        [$id] = $this->idsAuditados($criada);

        Movement::query()->whereKey($id)->firstOrFail()->delete();

        $this->assertSame(
            ["O lançamento #{$id} mudou depois dessa ação: não dá para desfazer sem perder essa mudança."],
            $this->recusas($this->propostaDeDesfazer()),
        );
    }

    public function test_mudanca_entre_o_preview_e_o_clique_e_recusada_sem_reverter_nada(): void
    {
        $criada = $this->confirmar($this->propostaDeLancar($this->devedor, '100', 3));
        $ids = $this->idsAuditados($criada);
        $pendencia = $this->propor($this->propostaDeDesfazer());

        Movement::query()->whereKey($ids[2])->update(['description' => 'mexi depois']);
        $antes = $this->estadoDosLancamentos();

        $resultado = $this->servico->confirm($pendencia->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Refused, $resultado->status);
        $this->assertStringContainsString("#{$ids[2]} mudou depois dessa ação", (string) $resultado->message);
        $this->assertSame($antes, $this->estadoDosLancamentos(), 'todas ou nenhuma: as outras parcelas também ficaram como estavam');
        $this->assertSame(0, AuditLog::query()->where('action', 'undo')->count());
        $this->assertSame(PendingStatus::Failed, $pendencia->fresh()->status);
    }

    public function test_nao_restaura_lancamento_de_devedor_arquivado(): void
    {
        $grupo = $this->makeGroup(2, '2027-01', $this->devedor);
        $this->confirmar(new DeleteMovementsProposal(array_map(fn (Movement $m): int => (int) $m->id, $grupo)));

        $this->arquivar($this->devedor);

        $this->assertSame(
            ['Não dá para desfazer: Devedor «Fulano» está arquivado.'],
            $this->recusas($this->propostaDeDesfazer()),
        );
    }

    public function test_desfazer_criar_nao_exige_devedor_ativo(): void
    {
        $this->confirmar($this->propostaDeLancar($this->devedor, '100', 1));

        $this->arquivar($this->devedor);

        $this->assertTrue($this->planejador->plan($this->propostaDeDesfazer())->isValid(), 'apagar a linha criada não depende do devedor');
    }

    public function test_um_desfazer_que_nao_acha_a_linha_conta_como_conflito(): void
    {
        $criada = $this->confirmar($this->propostaDeLancar($this->devedor, '100', 1));
        [$id] = $this->idsAuditados($criada);

        // Remoção física (que o sistema nunca faz): o plano acusa e não quebra.
        Movement::query()->withTrashed()->whereKey($id)->forceDelete();

        $erros = $this->recusas($this->propostaDeDesfazer());

        $this->assertCount(1, $erros);
        $this->assertStringContainsString("#{$id} mudou depois dessa ação", $erros[0]);
    }

    // ---------------------------------------------------------------------
    // F6-05: o painel também audita, e o /desfazer continua só do Telegram
    // ---------------------------------------------------------------------

    public function test_o_que_foi_feito_no_painel_nunca_e_desfeito_pelo_bot(): void
    {
        $this->assertNull($this->planejador->lastUndoable($this->autor->id));

        AuditLog::factory()->panel()->create(['subject_type' => 'movement']);
        $this->assertNull($this->planejador->lastUndoable($this->autor->id));

        $doBot = $this->confirmar($this->propostaDeLancar($this->devedor));
        AuditLog::factory()->panel()->create(['subject_type' => 'movement']);

        $this->assertSame($doBot->id, $this->planejador->lastUndoable($this->autor->id)?->id);
    }

    public function test_linha_mudada_pelo_painel_vira_conflito_no_desfazer(): void
    {
        $doBot = $this->confirmar($this->propostaDeLancar($this->devedor));
        $lancamento = Movement::query()->sole();

        $lancamento->forceFill(['value' => '1.00'])->save();
        AuditLog::factory()->panel()->create(['subject_type' => 'movement', 'subject_id' => $lancamento->id, 'action' => 'update']);

        $plano = $this->planejador->plan(new UndoProposal($doBot->id, $this->autor->id));

        $this->assertNotEmpty($plano->issues);
        $this->assertStringContainsString("#{$lancamento->id} mudou depois dessa ação", $plano->issues[0]->message);
    }
}
