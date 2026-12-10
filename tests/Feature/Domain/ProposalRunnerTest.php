<?php

namespace Tests\Feature\Domain;

use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\NewEntity;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\IssueCode;
use App\Domain\Enums\PendingType;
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
use App\Domain\Services\ProposalRunner;
use App\Domain\Support\Money;
use App\Models\Member;
use App\Models\Movement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/** A ponte entre uma proposta, o validador e a Action do tipo (F2-05). Banco `financeiro_test`; dados fictícios. */
class ProposalRunnerTest extends TestCase
{
    use MakesPendingActions;
    use RefreshDatabase;

    private ProposalRunner $executor;

    private Member $devedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        $this->executor = $this->app->make(ProposalRunner::class);
        $this->devedor = Member::factory()->create();
    }

    /** Uma proposta de um tipo que o executor não conhece (para provar que não engole em silêncio). */
    private function propostaDesconhecida(): Proposal
    {
        return new class implements Proposal
        {
            public function type(): PendingType
            {
                return PendingType::CreateMovements;
            }

            public function toPayload(): array
            {
                return [];
            }

            public static function fromPayload(array $data): Proposal
            {
                return new self;
            }
        };
    }

    public function test_valida_pelo_validador_do_tipo(): void
    {
        $resultado = $this->executor->validate($this->propostaDeLancar($this->devedor, '0.00'));

        $this->assertFalse($resultado->isValid());
        $this->assertTrue($resultado->has(IssueCode::ValueTooSmall));
    }

    public function test_valida_alteracao_e_exclusao_de_lancamentos_pelo_escopo_de_ids(): void
    {
        $inexistente = 987654;

        $this->assertTrue($this->executor->validate(new DeleteMovementsProposal([$inexistente]))->has(IssueCode::ScopeUnavailable));
        $this->assertTrue($this->executor->validate(new UpdateMovementsProposal([$inexistente], MovementPatch::none()->value(Money::of('1'))))->has(IssueCode::ScopeUnavailable));
    }

    public function test_valida_recebimentos(): void
    {
        $this->assertTrue($this->executor->validate(new CreateReceiptsProposal($this->recebimento($this->devedor, '0.00')))->has(IssueCode::ValueTooSmall));
        $this->assertTrue($this->executor->validate(new DeleteReceiptsProposal([987654]))->has(IssueCode::ScopeUnavailable));
        $this->assertTrue($this->executor->validate(new UpdateReceiptsProposal([987654], ReceiptPatch::none()->value(Money::of('1'))))->has(IssueCode::ScopeUnavailable));
    }

    public function test_propostas_de_entidade_nao_tem_pre_validacao(): void
    {
        $propostas = [
            new CreateEntityProposal(NewEntity::category('Mercado')),
            new RenameEntityProposal(EntityKind::Category, 987654, 'Outro'),
            new ArchiveEntityProposal(EntityKind::Category, 987654),
            new UnarchiveEntityProposal(EntityKind::Category, 987654),
        ];

        foreach ($propostas as $proposta) {
            $this->assertSame([], $this->executor->validate($proposta)->issues, $proposta::class);
        }
    }

    public function test_grava_pela_action_e_devolve_o_antes_e_depois(): void
    {
        $mudancas = $this->executor->execute($this->propostaDeLancar($this->devedor, '100', 2));

        $this->assertCount(2, $mudancas);
        $this->assertSame(2, Movement::query()->count());
        $this->assertNull($mudancas[0]->before);
        $this->assertSame('100.00', $mudancas[0]->after['value']);
    }

    public function test_executar_nao_escreve_auditoria(): void
    {
        $this->executor->execute($this->propostaDeLancar($this->devedor));

        // A auditoria é do PendingActionService, que sabe quem pediu e por qual pendência.
        $this->assertSame(0, $this->totalDeAuditorias());
    }

    public function test_proposta_de_tipo_desconhecido_nao_valida_em_silencio(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Proposta sem validação');

        $this->executor->validate($this->propostaDesconhecida());
    }

    public function test_proposta_de_tipo_desconhecido_nao_executa_em_silencio(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Proposta sem Action');

        $this->executor->execute($this->propostaDesconhecida());
    }
}
