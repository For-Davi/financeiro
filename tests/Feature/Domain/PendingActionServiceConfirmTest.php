<?php

namespace Tests\Feature\Domain;

use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\InvalidProposalPayload;
use App\Domain\Services\DecisionResult;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/**
 * Confirmar e cancelar uma proposta (F2-05): grava uma vez só, respeita prazo e autor, e a gravação
 * junto com o `audit_logs` é uma transação só. Banco `financeiro_test`; nomes e IDs fictícios.
 */
class PendingActionServiceConfirmTest extends TestCase
{
    use MakesPendingActions;
    use RefreshDatabase;

    private Member $devedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        $this->devedor = Member::factory()->create();
    }

    private function confirmar(PendingAction $pendencia): DecisionResult
    {
        return $this->servico->confirm($pendencia->id, $this->autor->telegram_id);
    }

    // ---------------------------------------------------------------------
    // confirmar
    // ---------------------------------------------------------------------

    public function test_confirmar_grava_as_parcelas(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, '100', 3));

        $resultado = $this->confirmar($pendencia);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status);
        $this->assertTrue($resultado->changedSomething());
        $this->assertNull($resultado->message);
        $this->assertCount(3, $resultado->changes);
        $this->assertSame(3, $this->totalDeLancamentos());
        $this->assertSame(
            ['1/3' => '2027-01', '2/3' => '2027-02', '3/3' => '2027-03'],
            Movement::query()->orderBy('period')->pluck('period', 'installment')->all(),
        );
    }

    public function test_confirmar_marca_a_pendencia_e_guarda_um_resumo_do_que_foi_gravado(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, '100', 2));

        $resultado = $this->confirmar($pendencia);

        $salva = $pendencia->fresh();

        $this->assertSame(PendingStatus::Confirmed, $salva->status);
        $this->assertSame('2026-12-10 12:00:00', $salva->executed_at->toDateTimeString());
        $this->assertSame(PendingStatus::Confirmed, $resultado->pending->status);
        // `result` é JSON no MySQL, que reordena as chaves: compara o conteúdo, não a ordem.
        $this->assertEquals(
            ['subject_type' => 'movement', 'ids' => array_map(fn ($c) => $c->id, $resultado->changes)],
            $salva->result,
        );
    }

    public function test_confirmar_escreve_uma_linha_de_auditoria_por_parcela(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, '100', 3));

        $resultado = $this->confirmar($pendencia);

        $logs = AuditLog::query()->orderBy('subject_id')->get();

        $ids = array_map(fn ($mudanca) => $mudanca->id, $resultado->changes);
        sort($ids);

        $this->assertCount(3, $logs);
        $this->assertSame($ids, $logs->pluck('subject_id')->all());

        foreach ($logs as $log) {
            $this->assertSame($pendencia->id, $log->pending_action_id);
            $this->assertSame($this->autor->id, (int) $log->telegram_user_id);
            $this->assertSame('create', $log->action);
            $this->assertSame('movement', $log->subject_type);
            $this->assertNull($log->before);
            $this->assertSame('100.00', $log->after['value']);
        }

        // As três parcelas são de uma compra só: mesmo grupo, preenchido.
        $this->assertCount(1, $logs->pluck('group_id')->unique());
        $this->assertNotNull($logs[0]->group_id);
        $this->assertSame($logs[0]->group_id, Movement::query()->firstOrFail()->group_id);
    }

    public function test_varias_compras_na_mesma_confirmacao_gravam_todas(): void
    {
        $outro = Member::factory()->create();
        $pendencia = $this->propor(new CreateMovementsProposal(
            $this->compra($this->devedor, '10', 2),
            $this->compra($outro, '20'),
        ));

        $resultado = $this->confirmar($pendencia);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status);
        $this->assertSame(3, $this->totalDeLancamentos());
        $this->assertSame(3, $this->totalDeAuditorias());
    }

    // ---------------------------------------------------------------------
    // idempotência
    // ---------------------------------------------------------------------

    public function test_clique_duplo_grava_uma_vez_so(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, '100', 3));

        $primeiro = $this->confirmar($pendencia);
        $segundo = $this->confirmar($pendencia);

        $this->assertSame(DecisionStatus::Confirmed, $primeiro->status);
        $this->assertSame(DecisionStatus::AlreadyHandled, $segundo->status);
        $this->assertFalse($segundo->changedSomething());
        $this->assertSame(PendingStatus::Confirmed, $segundo->pending->status);
        $this->assertSame([], $segundo->changes);
        $this->assertSame(3, $this->totalDeLancamentos());
        $this->assertSame(3, $this->totalDeAuditorias());
    }

    public function test_cancelar_depois_de_confirmar_nao_desfaz_nada(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->confirmar($pendencia);

        $resultado = $this->servico->cancel($pendencia->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::AlreadyHandled, $resultado->status);
        $this->assertSame(PendingStatus::Confirmed, $pendencia->fresh()->status);
        $this->assertSame(1, $this->totalDeLancamentos());
    }

    public function test_confirmar_depois_de_cancelar_nao_grava(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->servico->cancel($pendencia->id, $this->autor->telegram_id);

        $resultado = $this->confirmar($pendencia);

        $this->assertSame(DecisionStatus::AlreadyHandled, $resultado->status);
        $this->assertSame(PendingStatus::Cancelled, $resultado->pending->status);
        $this->assertSame(0, $this->totalDeLancamentos());
        $this->assertSame(0, $this->totalDeAuditorias());
    }

    // ---------------------------------------------------------------------
    // prazo
    // ---------------------------------------------------------------------

    public function test_no_ultimo_segundo_do_prazo_ainda_confirma(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:29:59'));

        $this->assertSame(DecisionStatus::Confirmed, $this->confirmar($pendencia)->status);
    }

    public function test_no_instante_do_vencimento_ja_expirou(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:30:00'));
        $resultado = $this->confirmar($pendencia);

        $this->assertSame(DecisionStatus::Expired, $resultado->status);
        $this->assertSame(PendingStatus::Expired, $resultado->pending->status);
        $this->assertSame(0, $this->totalDeLancamentos());
        $this->assertSame(0, $this->totalDeAuditorias());
        $this->assertNull($pendencia->fresh()->executed_at);
    }

    public function test_vencida_nunca_confirma_mesmo_sem_a_varredura_ter_passado(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->travelTo(CarbonImmutable::parse('2026-12-11 09:00:00'));

        // O `pending:expire` ainda não rodou: a linha continua `pending` no banco.
        $this->assertSame(PendingStatus::Pending, $pendencia->fresh()->status);

        $this->assertSame(DecisionStatus::Expired, $this->confirmar($pendencia)->status);
        $this->assertSame(PendingStatus::Expired, $pendencia->fresh()->status);
        $this->assertSame(0, $this->totalDeLancamentos());
    }

    public function test_cancelar_depois_do_prazo_tambem_diz_que_expirou(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 13:00:00'));

        $resultado = $this->servico->cancel($pendencia->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Expired, $resultado->status);
        $this->assertSame(PendingStatus::Expired, $pendencia->fresh()->status);
    }

    public function test_revisar_recomeca_o_prazo_e_a_confirmacao_vale_ate_o_novo_prazo(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:25:00'));
        $this->servico->revise($pendencia->id, $this->autor->telegram_id, $this->propostaDeLancar($this->devedor, '5'));

        // Passou das 12:30 do prazo original, mas o novo vai até 12:55.
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:40:00'));

        $this->assertSame(DecisionStatus::Confirmed, $this->confirmar($pendencia)->status);
        $this->assertSame('5.00', Movement::query()->firstOrFail()->value);
    }

    // ---------------------------------------------------------------------
    // quem pode decidir
    // ---------------------------------------------------------------------

    public function test_outro_admin_nao_confirma_a_proposta_dos_outros(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $outro = TelegramUser::factory()->admin()->create();
        $this->tornarAdmin($outro);

        $resultado = $this->servico->confirm($pendencia->id, $outro->telegram_id);

        $this->assertSame(DecisionStatus::Forbidden, $resultado->status);
        $this->assertNull($resultado->pending);
        $this->assertSame(PendingStatus::Pending, $pendencia->fresh()->status);
        $this->assertSame(0, $this->totalDeLancamentos());
    }

    public function test_outro_admin_nao_cancela_a_proposta_dos_outros(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $outro = TelegramUser::factory()->admin()->create();
        $this->tornarAdmin($outro);

        $this->assertSame(DecisionStatus::Forbidden, $this->servico->cancel($pendencia->id, $outro->telegram_id)->status);
        $this->assertSame(PendingStatus::Pending, $pendencia->fresh()->status);
    }

    public function test_o_autor_que_perdeu_o_acesso_de_admin_nao_confirma(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->removerAdmins();

        $resultado = $this->confirmar($pendencia);

        $this->assertSame(DecisionStatus::Forbidden, $resultado->status);
        $this->assertSame(0, $this->totalDeLancamentos());
        $this->assertSame(PendingStatus::Pending, $pendencia->fresh()->status);
    }

    public function test_quem_so_le_nao_confirma_mesmo_sendo_o_autor_da_linha(): void
    {
        // Pendência de um usuário que hoje é só leitor (a lista de admins do .env mudou).
        $leitor = TelegramUser::factory()->viewer()->create();
        config(['financeiro.telegram.allowed_ids' => [$leitor->telegram_id]]);
        $pendencia = PendingAction::factory()->create([
            'telegram_user_id' => $leitor->id,
            'chat_id' => $leitor->telegram_id,
            'payload' => $this->propostaDeLancar($this->devedor)->toPayload(),
        ]);

        $resultado = $this->servico->confirm($pendencia->id, $leitor->telegram_id);

        $this->assertSame(DecisionStatus::Forbidden, $resultado->status);
        $this->assertSame(0, $this->totalDeLancamentos());
    }

    public function test_proposta_que_nao_existe(): void
    {
        $this->assertSame(
            DecisionStatus::NotFound,
            $this->servico->confirm('00000000-0000-7000-8000-000000000000', $this->autor->telegram_id)->status,
        );
        $this->assertSame(
            DecisionStatus::NotFound,
            $this->servico->confirm('nao-e-um-uuid', $this->autor->telegram_id)->status,
        );
        $this->assertSame(
            DecisionStatus::NotFound,
            $this->servico->cancel('00000000-0000-7000-8000-000000000000', $this->autor->telegram_id)->status,
        );
    }

    // ---------------------------------------------------------------------
    // recusa pela regra de domínio
    // ---------------------------------------------------------------------

    public function test_se_a_regra_recusar_na_gravacao_nada_fica_e_a_proposta_falha_com_o_motivo(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, '100', 3));

        // Depois de proposta e antes do clique, o devedor foi arquivado.
        $this->arquivar($this->devedor);

        $resultado = $this->confirmar($pendencia);

        $this->assertSame(DecisionStatus::Refused, $resultado->status);
        $this->assertFalse($resultado->changedSomething());
        $this->assertNotNull($resultado->message);
        $this->assertSame([], $resultado->changes);
        $this->assertSame(0, $this->totalDeLancamentos());
        $this->assertSame(0, $this->totalDeAuditorias());

        $salva = $pendencia->fresh();

        $this->assertSame(PendingStatus::Failed, $salva->status);
        $this->assertNotNull($salva->executed_at);
        $this->assertSame(['error' => $resultado->message], $salva->result);
        $this->assertSame(PendingStatus::Failed, $resultado->pending->status);
    }

    public function test_depois_de_falhar_o_clique_seguinte_nao_tenta_de_novo(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->arquivar($this->devedor);
        $this->confirmar($pendencia);

        $segundo = $this->confirmar($pendencia);

        $this->assertSame(DecisionStatus::AlreadyHandled, $segundo->status);
        $this->assertSame(PendingStatus::Failed, $segundo->pending->status);
    }

    public function test_tudo_ou_nada_se_a_segunda_compra_for_recusada_a_primeira_nao_fica(): void
    {
        $outro = Member::factory()->create();
        $pendencia = $this->propor(new CreateMovementsProposal(
            $this->compra($this->devedor, '10'),
            $this->compra($outro, '20'),
        ));
        $this->arquivar($outro);

        $resultado = $this->confirmar($pendencia);

        $this->assertSame(DecisionStatus::Refused, $resultado->status);
        $this->assertSame(0, $this->totalDeLancamentos());
        $this->assertSame(0, $this->totalDeAuditorias());
        $this->assertSame(PendingStatus::Failed, $pendencia->fresh()->status);
    }

    public function test_payload_corrompido_falha_a_proposta_e_e_reportado(): void
    {
        Exceptions::fake();

        $pendencia = PendingAction::factory()->create([
            'telegram_user_id' => $this->autor->id,
            'chat_id' => $this->autor->telegram_id,
            'type' => PendingType::CreateMovements,
            'payload' => [],
        ]);

        $resultado = $this->confirmar($pendencia);

        $this->assertSame(DecisionStatus::Refused, $resultado->status);
        $this->assertSame('Não consegui ler esta proposta. Faça o pedido de novo.', $resultado->message);
        $this->assertSame(PendingStatus::Failed, $pendencia->fresh()->status);
        $this->assertSame(0, $this->totalDeLancamentos());
        Exceptions::assertReported(InvalidProposalPayload::class);
    }

    // ---------------------------------------------------------------------
    // uma transação só
    // ---------------------------------------------------------------------

    public function test_erro_inesperado_na_auditoria_desfaz_a_gravacao_e_a_pendencia_segue_pendente(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, '100', 3));

        // O banco "cai" justo na hora de gravar a auditoria.
        DB::listen(function ($consulta): void {
            if (str_contains($consulta->sql, 'audit_logs')) {
                throw new RuntimeException('falha simulada do banco');
            }
        });

        try {
            $this->confirmar($pendencia);
            $this->fail('O erro inesperado devia subir.');
        } catch (RuntimeException $e) {
            $this->assertSame('falha simulada do banco', $e->getMessage());
        }

        // Nem as parcelas, nem a reivindicação: dá para tentar de novo.
        $this->assertSame(0, $this->totalDeLancamentos());
        $salva = $pendencia->fresh();
        $this->assertSame(PendingStatus::Pending, $salva->status);
        $this->assertNull($salva->executed_at);
        $this->assertNull($salva->result);
    }

    public function test_depois_de_um_erro_inesperado_o_novo_clique_funciona(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $falhar = true;

        DB::listen(function ($consulta) use (&$falhar): void {
            if ($falhar && str_contains($consulta->sql, 'audit_logs')) {
                throw new RuntimeException('falha simulada do banco');
            }
        });

        try {
            $this->confirmar($pendencia);
        } catch (RuntimeException) {
            // esperado
        }

        $falhar = false;

        $this->assertSame(DecisionStatus::Confirmed, $this->confirmar($pendencia)->status);
        $this->assertSame(1, $this->totalDeLancamentos());
        $this->assertSame(1, $this->totalDeAuditorias());
    }

    // ---------------------------------------------------------------------
    // cancelar
    // ---------------------------------------------------------------------

    public function test_cancelar_encerra_sem_gravar_nada(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, '100', 3));

        $resultado = $this->servico->cancel($pendencia->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Cancelled, $resultado->status);
        $this->assertTrue($resultado->changedSomething());
        $this->assertSame(PendingStatus::Cancelled, $resultado->pending->status);
        $this->assertSame(PendingStatus::Cancelled, $pendencia->fresh()->status);
        $this->assertNull($pendencia->fresh()->executed_at);
        $this->assertSame(0, $this->totalDeLancamentos());
        $this->assertSame(0, $this->totalDeAuditorias());
    }

    public function test_cancelar_duas_vezes_e_seguro(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->servico->cancel($pendencia->id, $this->autor->telegram_id);

        $segundo = $this->servico->cancel($pendencia->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::AlreadyHandled, $segundo->status);
        $this->assertSame(PendingStatus::Cancelled, $segundo->pending->status);
    }
}
