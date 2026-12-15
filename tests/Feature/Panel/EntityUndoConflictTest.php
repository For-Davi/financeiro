<?php

namespace Tests\Feature\Panel;

use App\Actions\Entities\ManageEntities;
use App\Domain\Actions\NewEntity;
use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RenameEntityProposal;
use App\Domain\Proposals\UndoProposal;
use App\Domain\Services\UndoPlanner;
use App\Models\Category;
use App\Models\Origin;
use App\Models\PendingAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/**
 * F6-06: o painel e o `/desfazer` do bot convivem. O desfazer só alcança o que o bot fez (a linha do painel não tem
 * pendência) e **recusa**, sem mudar nada, desfazer uma ação sobre um cadastro que o painel alterou depois: reverter
 * apagaria a edição. Nomes fictícios.
 */
class EntityUndoConflictTest extends TestCase
{
    use MakesPendingActions;
    use RefreshDatabase;

    private User $admin;

    private ManageEntities $entities;

    private UndoPlanner $planejador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
        $this->entities = app(ManageEntities::class);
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

    public function test_editar_pelo_painel_o_que_o_bot_renomeou_impede_desfazer_o_renomear(): void
    {
        $origem = Origin::factory()->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);
        $renomear = $this->confirmar(new RenameEntityProposal(EntityKind::Origin, $origem->id, 'Nu Pagamentos'));

        // O painel muda só o vencimento: o nome continua o que o bot deixou, mas a linha já não está como a ação a deixou.
        $this->entities->update($this->admin, $origem->id, NewEntity::origin('Nu Pagamentos', OriginKind::Card, 25));

        $this->assertSame(
            ["A origem #{$origem->id} mudou depois dessa ação: não dá para desfazer sem perder essa mudança."],
            $this->recusas($renomear),
        );
        $this->assertSame(['Nu Pagamentos', 25], [$origem->fresh()->name, $origem->fresh()->payday]);
    }

    public function test_arquivar_pelo_painel_o_que_o_bot_criou_impede_desfazer_a_criacao(): void
    {
        $criar = $this->confirmar(new CreateEntityProposal(NewEntity::category('Mercado')));
        $categoria = Category::query()->sole();

        $this->entities->archive($this->admin, EntityKind::Category, $categoria->id);

        $this->assertSame(
            ["A categoria #{$categoria->id} mudou depois dessa ação: não dá para desfazer sem perder essa mudança."],
            $this->recusas($criar),
        );
    }

    public function test_mudanca_do_painel_entre_o_preview_e_o_clique_e_recusada_sem_reverter_nada(): void
    {
        $categoria = Category::factory()->create(['name' => 'Mercadinho']);
        $renomear = $this->confirmar(new RenameEntityProposal(EntityKind::Category, $categoria->id, 'Supermercado'));
        $desfazer = $this->propor(new UndoProposal($renomear->id, $this->autor->id));

        $this->entities->archive($this->admin, EntityKind::Category, $categoria->id);

        $resultado = $this->servico->confirm($desfazer->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Refused, $resultado->status);
        $this->assertStringContainsString("#{$categoria->id} mudou depois dessa ação", (string) $resultado->message);
        $this->assertSame('Supermercado', $categoria->fresh()->name, 'nada foi revertido');
    }

    public function test_o_que_o_painel_fez_em_outro_cadastro_nao_atrapalha_o_desfazer(): void
    {
        $alvo = Category::factory()->create(['name' => 'Mercadinho']);
        $outra = Category::factory()->create(['name' => 'Farmácia']);
        $renomear = $this->confirmar(new RenameEntityProposal(EntityKind::Category, $alvo->id, 'Supermercado'));

        $this->entities->update($this->admin, $outra->id, NewEntity::category('Drogaria'));

        $desfazer = $this->propor(new UndoProposal($renomear->id, $this->autor->id));
        $resultado = $this->servico->confirm($desfazer->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status, (string) $resultado->message);
        $this->assertSame('Mercadinho', $alvo->fresh()->name);
        $this->assertSame('Drogaria', $outra->fresh()->name, 'o desfazer não mexe no que o painel fez');
    }

    public function test_o_desfazer_nao_alcanca_o_que_so_o_painel_fez(): void
    {
        $this->assertNull($this->planejador->lastUndoable($this->autor->id));

        $doBot = $this->confirmar(new CreateEntityProposal(NewEntity::category('Alfa')));
        $this->entities->create($this->admin, NewEntity::category('Beta'));

        $this->assertSame($doBot->id, $this->planejador->lastUndoable($this->autor->id)?->id, 'a última ação desfazível é a do bot');

        $desfazer = $this->propor(new UndoProposal($doBot->id, $this->autor->id));
        $resultado = $this->servico->confirm($desfazer->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status, (string) $resultado->message);
        $this->assertNotNull(Category::query()->where('name', 'Alfa')->sole()->archived_at);
        $this->assertNull(Category::query()->where('name', 'Beta')->sole()->archived_at, 'o cadastro do painel segue ativo');
    }
}
