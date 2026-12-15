<?php

namespace Tests\Feature\Panel;

use App\Actions\Ledger\DesiredMovement;
use App\Actions\Ledger\ManageMovements;
use App\Actions\Ledger\ManageReceipts;
use App\Actions\Ledger\Reach;
use App\Domain\Actions\NewReceipt;
use App\Domain\Enums\DecisionStatus;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\UndoProposal;
use App\Domain\Services\UndoPlanner;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Member;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/**
 * F6-07: o painel e o `/desfazer` do bot convivem nos lançamentos e recebimentos. O desfazer só alcança o que o bot fez (a
 * linha do painel não tem pendência) e **recusa**, sem mudar nada, desfazer uma ação sobre um registro que o painel
 * alterou ou apagou depois: reverter apagaria a edição. Nomes fictícios.
 */
class LedgerUndoConflictTest extends TestCase
{
    use MakesPendingActions;
    use RefreshDatabase;

    private User $admin;

    private Member $devedor;

    private ManageMovements $lancamentos;

    private ManageReceipts $recebimentos;

    private UndoPlanner $planejador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
        $this->devedor = Member::factory()->create(['name' => 'Beatriz']);
        $this->lancamentos = app(ManageMovements::class);
        $this->recebimentos = app(ManageReceipts::class);
        $this->planejador = app(UndoPlanner::class);
    }

    /** Propõe e confirma como o autor do bot; passa 1 minuto depois, para as ações terem horários diferentes. */
    private function confirmar(Proposal $proposta): PendingAction
    {
        $pendencia = $this->propor($proposta);
        $resultado = $this->servico->confirm($pendencia->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status, (string) $resultado->message);
        $this->travel(1)->minutes();

        return $pendencia->fresh();
    }

    /** @return list<string> as mensagens de erro de um desfazer que não pôde ser aceito */
    private function recusas(PendingAction $alvo): array
    {
        $resultado = $this->servico->propose($this->autor, $this->autor->telegram_id, new UndoProposal($alvo->id, $this->autor->id));

        $this->assertFalse($resultado->accepted(), 'o desfazer devia ser recusado');

        return $resultado->validation->errorMessages();
    }

    /** O lançamento como está, com o valor trocado: o resto igual (só o valor muda). */
    private function comValor(Movement $parcela, string $valor): DesiredMovement
    {
        return new DesiredMovement(
            Money::of($valor),
            $parcela->date_buy->toImmutable(),
            Period::parse($parcela->period),
            $parcela->member_id,
            $parcela->origin_id,
            $parcela->category_id,
            $parcela->description,
        );
    }

    private function recebimentoComValor(Receipt $recebimento, string $valor): NewReceipt
    {
        return new NewReceipt(Money::of($valor), Period::parse($recebimento->period), CarbonImmutable::parse($recebimento->date_receipt), $recebimento->member_id, $recebimento->description);
    }

    public function test_editar_pelo_painel_a_parcela_que_o_bot_lancou_impede_desfazer_o_lancamento(): void
    {
        $lancar = $this->confirmar($this->propostaDeLancar($this->devedor, '100', 3));
        [$p1, $p2, $p3] = Movement::query()->orderBy('id')->get()->all();

        $this->lancamentos->update($this->admin, $p2->id, Reach::Only, $this->comValor($p2, '150'));

        $this->assertSame(
            ["O lançamento #{$p2->id} mudou depois dessa ação: não dá para desfazer sem perder essa mudança."],
            $this->recusas($lancar),
        );
        $this->assertSame(3, Movement::query()->count(), 'nada foi desfeito');
        $this->assertSame('150.00', (string) $p2->fresh()->value);
    }

    public function test_apagar_pelo_painel_o_que_o_bot_lancou_impede_desfazer_o_lancamento(): void
    {
        $lancar = $this->confirmar($this->propostaDeLancar($this->devedor, '100', 2));
        [$p1, $p2] = Movement::query()->orderBy('id')->get()->all();

        $this->lancamentos->delete($this->admin, $p1->id, Reach::Group);

        $this->assertSame(
            ["Os lançamentos #{$p1->id}, #{$p2->id} mudaram depois dessa ação: não dá para desfazer sem perder essas mudanças."],
            $this->recusas($lancar),
        );
    }

    public function test_editar_pelo_painel_o_recebimento_que_o_bot_registrou_impede_desfazer_o_registro(): void
    {
        $registrar = $this->confirmar(new CreateReceiptsProposal($this->recebimento($this->devedor, '300')));
        $recebimento = Receipt::query()->sole();

        $this->recebimentos->update($this->admin, $recebimento->id, $this->recebimentoComValor($recebimento, '350'));

        $this->assertSame(
            ["O recebimento #{$recebimento->id} mudou depois dessa ação: não dá para desfazer sem perder essa mudança."],
            $this->recusas($registrar),
        );
        $this->assertSame('350.00', (string) $recebimento->fresh()->value);
    }

    public function test_mudanca_do_painel_entre_o_preview_e_o_clique_e_recusada_sem_reverter_nada(): void
    {
        $lancar = $this->confirmar($this->propostaDeLancar($this->devedor, '100', 1));
        $parcela = Movement::query()->sole();
        $desfazer = $this->propor(new UndoProposal($lancar->id, $this->autor->id));

        $this->lancamentos->delete($this->admin, $parcela->id, Reach::Only);

        $resultado = $this->servico->confirm($desfazer->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Refused, $resultado->status);
        $this->assertStringContainsString("#{$parcela->id} mudou depois dessa ação", (string) $resultado->message);
    }

    public function test_o_que_o_painel_fez_em_outra_compra_nao_atrapalha_o_desfazer(): void
    {
        $lancar = $this->confirmar($this->propostaDeLancar($this->devedor, '100', 2));
        $outra = Movement::factory()->for($this->devedor)->create(['value' => '10.00', 'period' => '2027-01', 'date_buy' => '2026-12-10', 'installment' => '1/1']);

        $this->lancamentos->update($this->admin, $outra->id, Reach::Only, $this->comValor($outra, '20'));

        $desfazer = $this->propor(new UndoProposal($lancar->id, $this->autor->id));
        $resultado = $this->servico->confirm($desfazer->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status, (string) $resultado->message);
        $this->assertSame([$outra->id], Movement::query()->pluck('id')->all(), 'só a compra do bot foi desfeita');
        $this->assertSame('20.00', (string) $outra->fresh()->value, 'o desfazer não mexe no que o painel fez');
    }

    public function test_o_desfazer_nao_alcanca_o_que_so_o_painel_fez(): void
    {
        $this->assertNull($this->planejador->lastUndoable($this->autor->id));

        $doBot = $this->confirmar($this->propostaDeLancar($this->devedor, '100', 1));
        $this->recebimentos->create($this->admin, $this->recebimento($this->devedor, '300'));

        $this->assertSame($doBot->id, $this->planejador->lastUndoable($this->autor->id)?->id, 'a última ação desfazível é a do bot');

        $desfazer = $this->propor(new UndoProposal($doBot->id, $this->autor->id));
        $resultado = $this->servico->confirm($desfazer->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status, (string) $resultado->message);
        $this->assertSame(0, Movement::query()->count(), 'o lançamento do bot foi desfeito');
        $this->assertSame(1, Receipt::query()->count(), 'o recebimento do painel segue lá');
    }
}
