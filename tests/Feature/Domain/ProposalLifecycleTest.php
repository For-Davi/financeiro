<?php

namespace Tests\Feature\Domain;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\NewEntity;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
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
use App\Domain\Services\UndoPlanner;
use App\Domain\Support\Money;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Models\TelegramUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/**
 * O ciclo de vida de **cada tipo de proposta** (F2-10): as mesmas garantias para todos os tipos, em vez de
 * só para o lançamento. Para cada `PendingType`:
 *
 *  - **idempotência:** confirmar duas vezes grava uma vez só (o 2º clique não muda nada nem audita);
 *  - **corrida:** dois cliques que passaram da leitura juntos deixam só um gravar (o `UPDATE` condicional
 *    da seção 4.2 é a trava; a leitura do segundo clique ainda via a proposta como `pending`);
 *  - **expiração:** proposta vencida nunca grava, mesmo sem a varredura ter passado;
 *  - **permissões:** leitor e outro administrador não propõem, não confirmam e não cancelam a proposta
 *    dos outros;
 *  - **desfazer:** confirmar e desfazer devolve o que o usuário enxerga ao estado anterior.
 *
 * Os provedores vêm de `PendingType::cases()` e o `match` de {@see self::montar()} não tem `default`: um tipo
 * novo faz estes testes quebrarem até alguém dizer como exercitá-lo. Só nomes fictícios.
 */
class ProposalLifecycleTest extends TestCase
{
    use MakesPendingActions;
    use RefreshDatabase;

    private Member $devedor;

    private Member $arquivado;

    private Category $extra;

    private Receipt $recebimentoGravado;

    /** @var list<int> as 3 parcelas de R$ 100,00 de um mesmo grupo */
    private array $parcelas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();

        $this->devedor = Member::factory()->create(['name' => 'Beatriz']);
        $this->arquivado = Member::factory()->create(['name' => 'Carlos']);
        $this->arquivar($this->arquivado);
        $origem = Origin::factory()->create(['name' => 'Nubank']);
        $categoria = Category::factory()->create(['name' => 'Mercado']);
        $this->extra = Category::factory()->create(['name' => 'Extra']);

        $this->parcelas = Movement::factory()
            ->for($this->devedor)->for($origem)->for($categoria)
            ->installments(3, '2027-01')
            ->create(['value' => '100.00', 'date_buy' => '2026-12-10', 'description' => null])
            ->pluck('id')->all();

        $this->recebimentoGravado = Receipt::factory()->for($this->devedor)->create([
            'value' => '300.00',
            'period' => '2026-12',
            'date_receipt' => '2026-12-10',
            'description' => null,
        ]);
    }

    // ---------------------------------------------------------------------
    // apoio
    // ---------------------------------------------------------------------

    /** @return array<string, array{PendingType}> todos os tipos */
    public static function todosOsTipos(): array
    {
        $tipos = [];

        foreach (PendingType::cases() as $tipo) {
            $tipos[$tipo->value] = [$tipo];
        }

        return $tipos;
    }

    /** @return array<string, array{PendingType}> os tipos que o desfazer sabe reverter (um desfazer não se desfaz) */
    public static function tiposDesfaziveis(): array
    {
        return array_filter(self::todosOsTipos(), fn (array $caso): bool => $caso[0] !== PendingType::Undo);
    }

    /**
     * Uma proposta do tipo, que **muda** alguma coisa quando confirmada, sobre os dados do `setUp()`.
     * Sem `default` de propósito: tipo novo precisa ser listado aqui.
     */
    private function montar(PendingType $tipo): Proposal
    {
        return match ($tipo) {
            PendingType::CreateMovements => $this->propostaDeLancar($this->devedor, '100', 3),
            PendingType::UpdateMovements => new UpdateMovementsProposal(
                $this->parcelas,
                MovementPatch::none()->value(Money::of('120'))->description('ajustado'),
            ),
            PendingType::DeleteMovements => new DeleteMovementsProposal($this->parcelas),
            PendingType::CreateReceipts => new CreateReceiptsProposal($this->recebimento($this->devedor, '250')),
            PendingType::UpdateReceipts => new UpdateReceiptsProposal(
                [$this->recebimentoGravado->id],
                ReceiptPatch::none()->value(Money::of('280'))->description('conferido'),
            ),
            PendingType::DeleteReceipts => new DeleteReceiptsProposal([$this->recebimentoGravado->id]),
            PendingType::CreateEntity => new CreateEntityProposal(NewEntity::category('Viagem')),
            PendingType::RenameEntity => new RenameEntityProposal(EntityKind::Category, $this->extra->id, 'Lazer'),
            PendingType::ArchiveEntity => new ArchiveEntityProposal(EntityKind::Category, $this->extra->id),
            PendingType::UnarchiveEntity => new UnarchiveEntityProposal(EntityKind::Member, $this->arquivado->id),
            PendingType::Undo => $this->desfazerUmLancamento(),
        };
    }

    /** Confirma um lançamento de verdade e devolve a proposta de desfazê-lo. */
    private function desfazerUmLancamento(): UndoProposal
    {
        $alvo = $this->propor($this->propostaDeLancar($this->devedor, '50', 2));
        $this->assertSame(DecisionStatus::Confirmed, $this->servico->confirm($alvo->id, $this->autor->telegram_id)->status);
        $this->travel(1)->minutes();

        return new UndoProposal($alvo->id, $this->autor->id);
    }

    /**
     * Tudo o que está nas tabelas de domínio, inclusive o que foi apagado (soft delete) ou arquivado.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function completo(): array
    {
        return [
            'movements' => $this->linhas(Movement::query()->withTrashed()),
            'receipts' => $this->linhas(Receipt::query()->withTrashed()),
            'members' => $this->linhas(Member::query()),
            'origins' => $this->linhas(Origin::query()),
            'categories' => $this->linhas(Category::query()),
        ];
    }

    /**
     * O que o usuário enxerga: sem o apagado e sem o arquivado; e sem `updated_at` (um desfazer mexe nele).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function visivel(): array
    {
        return [
            'movements' => $this->linhas(Movement::query(), semHorario: true),
            'receipts' => $this->linhas(Receipt::query(), semHorario: true),
            'members' => $this->linhas(Member::query()->whereNull('archived_at'), semHorario: true),
            'origins' => $this->linhas(Origin::query()->whereNull('archived_at'), semHorario: true),
            'categories' => $this->linhas(Category::query()->whereNull('archived_at'), semHorario: true),
        ];
    }

    /**
     * @param  Builder<covariant Model>  $consulta
     * @return list<array<string, mixed>>
     */
    private function linhas(Builder $consulta, bool $semHorario = false): array
    {
        return $consulta->orderBy('id')->get()
            ->map(fn (Model $linha): array => $semHorario ? Arr::except($linha->getAttributes(), ['updated_at']) : $linha->getAttributes())
            ->all();
    }

    private function confirmar(PendingAction $pendencia): DecisionStatus
    {
        return $this->servico->confirm($pendencia->id, $this->autor->telegram_id)->status;
    }

    // ---------------------------------------------------------------------
    // o conjunto de tipos
    // ---------------------------------------------------------------------

    #[DataProvider('todosOsTipos')]
    public function test_cada_tipo_montado_aqui_e_do_tipo_certo_e_e_aceito(PendingType $tipo): void
    {
        $proposta = $this->montar($tipo);

        $this->assertSame($tipo, $proposta->type());
        $this->propor($proposta);
    }

    // ---------------------------------------------------------------------
    // idempotência
    // ---------------------------------------------------------------------

    #[DataProvider('todosOsTipos')]
    public function test_confirmar_duas_vezes_grava_uma_vez_so(PendingType $tipo): void
    {
        $proposta = $this->montar($tipo);
        $antes = $this->completo();
        $auditoriasAntes = $this->totalDeAuditorias();
        $pendencia = $this->propor($proposta);

        $this->assertSame(DecisionStatus::Confirmed, $this->confirmar($pendencia));
        $depoisDoPrimeiro = $this->completo();
        $auditorias = $this->totalDeAuditorias();

        $this->assertNotEquals($antes, $depoisDoPrimeiro, 'a confirmação tinha que mudar alguma coisa');
        $this->assertGreaterThan($auditoriasAntes, $auditorias, 'e deixar rastro no audit_logs');

        $this->assertSame(DecisionStatus::AlreadyHandled, $this->confirmar($pendencia));
        $this->assertSame(DecisionStatus::AlreadyHandled, $this->confirmar($pendencia));

        $this->assertEquals($depoisDoPrimeiro, $this->completo(), 'o clique repetido não pode mudar nada');
        $this->assertSame($auditorias, $this->totalDeAuditorias(), 'nem auditar de novo');
        $this->assertSame(PendingStatus::Confirmed, $pendencia->fresh()->status);
    }

    #[DataProvider('todosOsTipos')]
    public function test_dois_cliques_que_leram_a_proposta_ainda_pendente_so_deixam_um_gravar(PendingType $tipo): void
    {
        $proposta = $this->montar($tipo);
        $antes = $this->completo();
        $auditorias = $this->totalDeAuditorias();
        $pendencia = $this->propor($proposta);

        // Depois que o serviço lê a pendência (ainda `pending`) e antes do UPDATE condicional, "o outro
        // clique" confirma: só a linha do banco muda, o objeto que o serviço já leu continua `pending`.
        $armado = true;
        PendingAction::retrieved(function (PendingAction $lida) use (&$armado, $pendencia): void {
            if ($armado && $lida->getKey() === $pendencia->getKey()) {
                $armado = false;

                DB::table('pending_actions')->where('id', $pendencia->id)->update(['status' => PendingStatus::Confirmed->value]);
            }
        });

        $resultado = $this->servico->confirm($pendencia->id, $this->autor->telegram_id);

        $this->assertFalse($armado, 'a corrida simulada tinha que ter acontecido');
        $this->assertSame(DecisionStatus::AlreadyHandled, $resultado->status, 'quem perdeu a corrida não grava');
        $this->assertEquals($antes, $this->completo(), 'e não deixa nada no domínio');
        $this->assertSame($auditorias, $this->totalDeAuditorias(), 'nem no audit_logs');
    }

    // ---------------------------------------------------------------------
    // expiração
    // ---------------------------------------------------------------------

    #[DataProvider('todosOsTipos')]
    public function test_proposta_vencida_nunca_grava_mesmo_sem_a_varredura(PendingType $tipo): void
    {
        $proposta = $this->montar($tipo);
        $antes = $this->completo();
        $auditorias = $this->totalDeAuditorias();
        $pendencia = $this->propor($proposta);

        $this->travel(31)->minutes();

        $this->assertSame(DecisionStatus::Expired, $this->confirmar($pendencia));
        $this->assertEquals($antes, $this->completo());
        $this->assertSame($auditorias, $this->totalDeAuditorias());
        $this->assertSame(PendingStatus::Expired, $pendencia->fresh()->status);

        // O clique seguinte repete o aviso de que venceu (não vira "já resolvida") e continua sem gravar.
        $this->assertSame(DecisionStatus::Expired, $this->confirmar($pendencia));
        $this->assertEquals($antes, $this->completo());
        $this->assertSame($auditorias, $this->totalDeAuditorias());
    }

    // ---------------------------------------------------------------------
    // permissões
    // ---------------------------------------------------------------------

    #[DataProvider('todosOsTipos')]
    public function test_leitor_nao_propoe_e_ninguem_mexe_na_proposta_dos_outros(PendingType $tipo): void
    {
        $proposta = $this->montar($tipo);
        $antes = $this->completo();
        $auditorias = $this->totalDeAuditorias();

        $outroAdmin = TelegramUser::factory()->admin()->create();
        $this->tornarAdmin($outroAdmin);
        $leitor = TelegramUser::factory()->viewer()->create();
        config(['financeiro.telegram.allowed_ids' => [$leitor->telegram_id]]);

        try {
            $this->servico->propose($leitor, $leitor->telegram_id, $proposta);
            $this->fail('O leitor não pode propor.');
        } catch (ActionException $e) {
            $this->assertSame('Só quem administra o bot pode pedir alterações.', $e->getMessage());
        }

        $this->assertSame(0, PendingAction::query()->where('telegram_user_id', $leitor->id)->count());

        $pendencia = $this->propor($proposta);

        foreach ([$leitor, $outroAdmin] as $intruso) {
            $this->assertSame(DecisionStatus::Forbidden, $this->servico->confirm($pendencia->id, $intruso->telegram_id)->status);
            $this->assertSame(DecisionStatus::Forbidden, $this->servico->cancel($pendencia->id, $intruso->telegram_id)->status);
        }

        $this->assertEquals($antes, $this->completo());
        $this->assertSame($auditorias, $this->totalDeAuditorias());
        $this->assertSame(PendingStatus::Pending, $pendencia->fresh()->status, 'a proposta segue aberta para o autor');

        $this->assertSame(DecisionStatus::Confirmed, $this->confirmar($pendencia), 'e o autor ainda confirma');
    }

    #[DataProvider('todosOsTipos')]
    public function test_quem_perdeu_o_acesso_de_admin_nao_confirma_a_propria_proposta(PendingType $tipo): void
    {
        $proposta = $this->montar($tipo);
        $antes = $this->completo();
        $pendencia = $this->propor($proposta);

        $this->removerAdmins();

        $this->assertSame(DecisionStatus::Forbidden, $this->confirmar($pendencia));
        $this->assertEquals($antes, $this->completo());
    }

    // ---------------------------------------------------------------------
    // desfazer
    // ---------------------------------------------------------------------

    #[DataProvider('tiposDesfaziveis')]
    public function test_confirmar_e_desfazer_devolve_o_que_o_usuario_enxerga(PendingType $tipo): void
    {
        $proposta = $this->montar($tipo);
        $antes = $this->visivel();
        $pendencia = $this->propor($proposta);

        $this->assertSame(DecisionStatus::Confirmed, $this->confirmar($pendencia));
        $this->assertNotEquals($antes, $this->visivel(), 'a confirmação tinha que mudar alguma coisa visível');

        $this->travel(1)->minutes();

        $alvo = app(UndoPlanner::class)->lastUndoable($this->autor->id);
        $this->assertNotNull($alvo, 'a ação confirmada tem que ser a candidata a desfazer');
        $this->assertSame($pendencia->id, $alvo->id);

        $desfazer = $this->propor(new UndoProposal($alvo->id, $this->autor->id));

        $this->assertSame(DecisionStatus::Confirmed, $this->confirmar($desfazer));
        $this->assertEquals($antes, $this->visivel(), 'o desfazer devolve o estado de antes');
    }

    #[DataProvider('tiposDesfaziveis')]
    public function test_nenhuma_linha_some_do_banco_nem_na_confirmacao_nem_no_desfazer(PendingType $tipo): void
    {
        $antes = $this->idsDeTudo();

        $pendencia = $this->propor($this->montar($tipo));
        $this->confirmar($pendencia);
        $this->assertSame([], $this->idsQueSumiram($antes), 'depois de confirmar');

        $this->travel(1)->minutes();
        $this->confirmar($this->propor(new UndoProposal($pendencia->id, $this->autor->id)));
        $this->assertSame([], $this->idsQueSumiram($antes), 'depois de desfazer: apagar é soft delete e entidade nunca é excluída');
    }

    /** @return array<string, list<int>> os IDs de todas as linhas de domínio, inclusive apagadas e arquivadas */
    private function idsDeTudo(): array
    {
        return [
            'movements' => Movement::query()->withTrashed()->orderBy('id')->pluck('id')->all(),
            'receipts' => Receipt::query()->withTrashed()->orderBy('id')->pluck('id')->all(),
            'members' => Member::query()->orderBy('id')->pluck('id')->all(),
            'origins' => Origin::query()->orderBy('id')->pluck('id')->all(),
            'categories' => Category::query()->orderBy('id')->pluck('id')->all(),
        ];
    }

    /**
     * @param  array<string, list<int>>  $antes
     * @return list<string> "tabela#id" de cada linha que existia em `$antes` e não existe mais
     */
    private function idsQueSumiram(array $antes): array
    {
        $agora = $this->idsDeTudo();
        $sumiram = [];

        foreach ($antes as $tabela => $ids) {
            foreach (array_diff($ids, $agora[$tabela]) as $id) {
                $sumiram[] = "{$tabela}#{$id}";
            }
        }

        return $sumiram;
    }
}
