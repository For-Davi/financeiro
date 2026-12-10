<?php

namespace Tests\Feature\Domain;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\NewEntity;
use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\IssueCode;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Domain\Proposals\ArchiveEntityProposal;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/** Propor e revisar uma proposta (F2-05): o que vira pendência, o que é recusado e nada vai ao domínio. */
class PendingActionServiceProposeTest extends TestCase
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

    // ---------------------------------------------------------------------
    // propor
    // ---------------------------------------------------------------------

    public function test_proposta_valida_vira_uma_pendencia_aguardando_o_clique(): void
    {
        $proposta = $this->propostaDeLancar($this->devedor, '300', 3);

        $resultado = $this->servico->propose($this->autor, 777, $proposta);

        $this->assertTrue($resultado->accepted());

        $pendencia = PendingAction::query()->findOrFail($resultado->pending->id);

        $this->assertSame(PendingStatus::Pending, $pendencia->status);
        $this->assertSame(PendingType::CreateMovements, $pendencia->type);
        $this->assertSame($this->autor->id, (int) $pendencia->telegram_user_id);
        $this->assertSame(777, $pendencia->chat_id);
        $this->assertNull($pendencia->message_id);
        $this->assertNull($pendencia->executed_at);
        $this->assertNull($pendencia->result);
        $this->assertSame($proposta->toPayload(), $pendencia->proposal()->toPayload());
    }

    public function test_o_prazo_padrao_e_de_30_minutos(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $this->assertSame('2026-12-10 12:30:00', $pendencia->fresh()->expires_at->toDateTimeString());
    }

    public function test_o_prazo_vem_da_configuracao(): void
    {
        config(['financeiro.rules.pending_ttl_minutes' => 5]);

        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $this->assertSame('2026-12-10 12:05:00', $pendencia->fresh()->expires_at->toDateTimeString());
    }

    public function test_propor_nao_grava_nada_no_dominio_nem_na_auditoria(): void
    {
        $this->propor($this->propostaDeLancar($this->devedor, '100', 3));
        $this->propor(new CreateReceiptsProposal($this->recebimento($this->devedor)));
        $this->propor(new CreateEntityProposal(NewEntity::category('Mercado')));

        $this->assertSame(0, $this->totalDeLancamentos());
        $this->assertSame(0, $this->totalDeRecebimentos());
        $this->assertSame(0, $this->totalDeAuditorias());
        $this->assertSame(0, Category::query()->count());
        $this->assertSame(3, PendingAction::query()->count());
    }

    public function test_alerta_nao_impede_a_proposta_e_volta_no_resultado(): void
    {
        // 18/12 está a 8 dias de hoje (10/12): passa do limite de 7 dias.
        $proposta = new CreateMovementsProposal(
            new NewMovements(
                Money::of('100'),
                AmountMode::PerInstallment,
                1,
                Period::of(2027, 1),
                CarbonImmutable::parse('2026-12-18'),
                $this->devedor->id,
            ),
        );

        $resultado = $this->servico->propose($this->autor, 1, $proposta);

        $this->assertTrue($resultado->accepted());
        $this->assertTrue($resultado->validation->has(IssueCode::DateTooFarAhead));
        $this->assertSame(1, PendingAction::query()->count());
    }

    public function test_erro_de_validacao_nao_cria_pendencia(): void
    {
        $resultado = $this->servico->propose($this->autor, 1, $this->propostaDeLancar($this->devedor, '0.00'));

        $this->assertFalse($resultado->accepted());
        $this->assertNull($resultado->pending);
        $this->assertTrue($resultado->validation->has(IssueCode::ValueTooSmall));
        $this->assertSame(0, PendingAction::query()->count());
    }

    public function test_devedor_arquivado_e_recusado_na_proposta(): void
    {
        $arquivado = Member::factory()->create();
        $this->arquivar($arquivado);

        $resultado = $this->servico->propose($this->autor, 1, $this->propostaDeLancar($arquivado));

        $this->assertFalse($resultado->accepted());
        $this->assertTrue($resultado->validation->has(IssueCode::EntityUnavailable));
        $this->assertSame(0, PendingAction::query()->count());
    }

    public function test_proposta_de_entidade_passa_sem_pre_validacao(): void
    {
        $resultado = $this->servico->propose($this->autor, 1, new ArchiveEntityProposal(EntityKind::Category, 987654));

        // Quem recusa uma categoria que não existe é a Action, na confirmação.
        $this->assertTrue($resultado->accepted());
        $this->assertSame([], $resultado->validation->issues);
    }

    public function test_so_admin_propoe(): void
    {
        $leitor = TelegramUser::factory()->viewer()->create();
        config(['financeiro.telegram.allowed_ids' => [$leitor->telegram_id]]);

        $this->expectException(ActionException::class);
        $this->expectExceptionMessage('Só quem administra o bot pode pedir alterações.');

        try {
            $this->servico->propose($leitor, $leitor->telegram_id, $this->propostaDeLancar($this->devedor));
        } finally {
            $this->assertSame(0, PendingAction::query()->count());
        }
    }

    public function test_quem_nao_esta_no_env_nao_propoe_mesmo_com_role_admin_no_banco(): void
    {
        // A autoridade é o .env: a coluna `role` é só registro.
        $intruso = TelegramUser::factory()->admin()->create();

        $this->expectException(ActionException::class);

        $this->servico->propose($intruso, $intruso->telegram_id, $this->propostaDeLancar($this->devedor));
    }

    // ---------------------------------------------------------------------
    // ativas, mensagem e revalidação
    // ---------------------------------------------------------------------

    public function test_ativas_do_chat_so_traz_as_que_esperam_o_clique_e_nao_venceram(): void
    {
        $aberta = $this->propor($this->propostaDeLancar($this->devedor));
        $cancelada = $this->propor($this->propostaDeLancar($this->devedor, '5'));
        $this->servico->cancel($cancelada->id, $this->autor->telegram_id);
        $venceu = PendingAction::factory()->create([
            'telegram_user_id' => $this->autor->id,
            'chat_id' => $this->autor->telegram_id,
            'expires_at' => now()->subMinute(),
        ]);
        $outroChat = PendingAction::factory()->create(['telegram_user_id' => $this->autor->id, 'chat_id' => 424242]);

        $ativas = $this->servico->activeForChat($this->autor->telegram_id);

        $this->assertSame([$aberta->id], $ativas->pluck('id')->all());
        $this->assertNotContains($venceu->id, $ativas->pluck('id')->all());
        $this->assertNotContains($outroChat->id, $ativas->pluck('id')->all());
    }

    public function test_ativas_do_chat_vem_da_mais_antiga_para_a_mais_nova(): void
    {
        $primeira = $this->propor($this->propostaDeLancar($this->devedor, '1'));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:01:00'));
        $segunda = $this->propor($this->propostaDeLancar($this->devedor, '2'));

        $this->assertSame(
            [$primeira->id, $segunda->id],
            $this->servico->activeForChat($this->autor->telegram_id)->pluck('id')->all(),
        );
    }

    public function test_guarda_o_id_da_mensagem_do_preview(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $this->servico->bindMessage($pendencia, 5551);

        $this->assertSame(5551, $pendencia->fresh()->message_id);
    }

    public function test_revalida_uma_pendencia_aberta_com_o_banco_de_agora(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->assertSame([], $this->servico->revalidate($pendencia)->issues);

        $this->arquivar($this->devedor);

        $this->assertTrue($this->servico->revalidate($pendencia->fresh())->has(IssueCode::EntityUnavailable));
    }

    // ---------------------------------------------------------------------
    // revisar
    // ---------------------------------------------------------------------

    public function test_revisar_troca_o_conteudo_e_recomeca_o_prazo(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, '100', 1));

        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:20:00'));
        $nova = $this->propostaDeLancar($this->devedor, '100', 12);

        $resultado = $this->servico->revise($pendencia->id, $this->autor->telegram_id, $nova);

        $this->assertTrue($resultado->accepted());

        $salva = PendingAction::query()->findOrFail($pendencia->id);

        $this->assertSame($nova->toPayload(), $salva->proposal()->toPayload());
        $this->assertSame('2026-12-10 12:50:00', $salva->expires_at->toDateTimeString());
        $this->assertSame(PendingStatus::Pending, $salva->status);
        $this->assertSame(1, PendingAction::query()->count());
    }

    public function test_revisar_com_erro_deixa_a_proposta_como_estava(): void
    {
        $original = $this->propostaDeLancar($this->devedor, '100', 3);
        $pendencia = $this->propor($original);

        $resultado = $this->servico->revise($pendencia->id, $this->autor->telegram_id, $this->propostaDeLancar($this->devedor, '0.00', 3));

        $this->assertFalse($resultado->accepted());
        $this->assertTrue($resultado->validation->has(IssueCode::ValueTooSmall));
        $this->assertSame($original->toPayload(), $pendencia->fresh()->proposal()->toPayload());
        $this->assertSame('2026-12-10 12:30:00', $pendencia->fresh()->expires_at->toDateTimeString());
    }

    public function test_revisar_devolve_os_alertas_da_nova_versao(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, '100', 1));

        $resultado = $this->servico->revise($pendencia->id, $this->autor->telegram_id, $this->propostaDeLancar($this->devedor, '100', 61));

        $this->assertTrue($resultado->accepted());
        $this->assertTrue($resultado->validation->has(IssueCode::ManyInstallments));
    }

    public function test_nao_da_para_trocar_o_tipo_da_proposta(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $this->expectException(ActionException::class);
        $this->expectExceptionMessage('Não dá para trocar o tipo de uma proposta');

        $this->servico->revise($pendencia->id, $this->autor->telegram_id, new CreateReceiptsProposal($this->recebimento($this->devedor)));
    }

    public function test_so_o_autor_revisa_e_a_resposta_nao_revela_que_a_proposta_existe(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $outro = TelegramUser::factory()->admin()->create();
        $this->tornarAdmin($outro);

        try {
            $this->servico->revise($pendencia->id, $outro->telegram_id, $this->propostaDeLancar($this->devedor, '5'));
            $this->fail('Devia ter recusado.');
        } catch (ActionException $e) {
            $this->assertSame('Não encontrei essa proposta.', $e->getMessage());
        }

        $this->assertSame('100.00', $pendencia->fresh()->payload['purchases'][0]['amount']);
    }

    public function test_revisar_uma_proposta_que_nao_existe(): void
    {
        $this->expectException(ActionException::class);
        $this->expectExceptionMessage('Não encontrei essa proposta.');

        $this->servico->revise('00000000-0000-7000-8000-000000000000', $this->autor->telegram_id, $this->propostaDeLancar($this->devedor));
    }

    public function test_revisar_proposta_que_o_autor_deixou_de_poder_escrever(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->removerAdmins();

        $this->expectException(ActionException::class);
        $this->expectExceptionMessage('Não encontrei essa proposta.');

        $this->servico->revise($pendencia->id, $this->autor->telegram_id, $this->propostaDeLancar($this->devedor, '5'));
    }

    public function test_nao_revisa_proposta_ja_resolvida(): void
    {
        $casos = [
            'confirmada' => [fn (PendingAction $p) => $this->servico->confirm($p->id, $this->autor->telegram_id), 'Essa proposta já foi confirmada.'],
            'cancelada' => [fn (PendingAction $p) => $this->servico->cancel($p->id, $this->autor->telegram_id), 'Essa proposta já foi cancelada.'],
        ];

        foreach ($casos as $nome => [$resolver, $mensagem]) {
            $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
            $resolver($pendencia);

            try {
                $this->servico->revise($pendencia->id, $this->autor->telegram_id, $this->propostaDeLancar($this->devedor, '5'));
                $this->fail("Devia ter recusado a proposta $nome.");
            } catch (ActionException $e) {
                $this->assertSame($mensagem, $e->getMessage(), $nome);
            }
        }
    }

    public function test_nao_revisa_proposta_que_falhou(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->arquivar($this->devedor);
        $this->servico->confirm($pendencia->id, $this->autor->telegram_id);
        $this->assertSame(PendingStatus::Failed, $pendencia->fresh()->status);

        $this->expectException(ActionException::class);
        $this->expectExceptionMessage('Essa proposta foi recusada na gravação e está encerrada.');

        $this->servico->revise($pendencia->id, $this->autor->telegram_id, $this->propostaDeLancar(Member::factory()->create()));
    }

    public function test_revisar_depois_do_prazo_recusa_e_encerra_a_proposta(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:31:00'));

        try {
            $this->servico->revise($pendencia->id, $this->autor->telegram_id, $this->propostaDeLancar($this->devedor, '5'));
            $this->fail('Devia ter recusado.');
        } catch (ActionException $e) {
            $this->assertSame('Essa proposta expirou. Faça o pedido de novo.', $e->getMessage());
        }

        $this->assertSame(PendingStatus::Expired, $pendencia->fresh()->status);
        $this->assertSame('100.00', $pendencia->fresh()->payload['purchases'][0]['amount']);
    }

    public function test_revisar_alteracao_de_lancamento_mantem_o_tipo(): void
    {
        $lancamento = Movement::factory()->for($this->devedor)->withoutOrigin()->withoutCategory()->create();
        $pendencia = $this->propor(new UpdateMovementsProposal([$lancamento->id], MovementPatch::none()->description('antes')));

        $this->servico->revise($pendencia->id, $this->autor->telegram_id, new UpdateMovementsProposal([$lancamento->id], MovementPatch::none()->description('depois')));

        $this->assertSame(PendingType::UpdateMovements, $pendencia->fresh()->type);
        $this->assertSame(
            ['ids' => [$lancamento->id], 'changes' => ['description' => 'depois']],
            $pendencia->fresh()->payload,
        );
    }
}
