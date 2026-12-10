<?php

namespace Tests\Feature\Models;

use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\PendingType;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\PendingAction;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\TestCase;
use Tests\Unit\Proposals\ProposalPayloadTest;

/**
 * O `payload` das propostas passa pela coluna JSON do MySQL e volta inteiro (F2-05). O MySQL
 * reordena as chaves dos objetos e normaliza o JSON; o que importa é a proposta reconstruída sair
 * igual. Roda no banco financeiro_test. Nomes e valores fictícios.
 */
class PendingActionPayloadTest extends TestCase
{
    use RefreshDatabase;

    #[DataProviderExternal(ProposalPayloadTest::class, 'todas')]
    public function test_cada_proposta_volta_igual_depois_de_passar_pelo_mysql(Proposal $proposta): void
    {
        $id = PendingAction::factory()
            ->create(['type' => $proposta->type(), 'payload' => $proposta->toPayload()])
            ->getKey();

        $lida = PendingAction::query()->findOrFail($id);

        $this->assertSame($proposta->type(), $lida->type);
        $this->assertSame($proposta->toPayload(), $lida->type->decode($lida->payload)->toPayload());
    }

    public function test_o_tipo_e_gravado_como_texto_e_lido_como_enum(): void
    {
        $id = PendingAction::factory()
            ->create(['type' => PendingType::DeleteReceipts, 'payload' => (new DeleteReceiptsProposal([1]))->toPayload()])
            ->getKey();

        $this->assertSame('delete_receipts', DB::table('pending_actions')->where('id', $id)->value('type'));
        $this->assertSame(PendingType::DeleteReceipts, PendingAction::query()->findOrFail($id)->type);
    }

    public function test_aceita_o_tipo_como_texto_na_criacao(): void
    {
        $pendencia = PendingAction::factory()->create(['type' => 'create_receipts']);

        $this->assertSame(PendingType::CreateReceipts, $pendencia->fresh()->type);
    }

    public function test_a_pendencia_padrao_da_factory_e_de_lancar_compras(): void
    {
        $this->assertSame(PendingType::CreateMovements, PendingAction::factory()->create()->fresh()->type);
    }

    public function test_dinheiro_e_texto_com_acento_nao_se_alteram_no_caminho(): void
    {
        $proposta = new CreateMovementsProposal(new NewMovements(
            Money::of('1234567890123.45'),
            AmountMode::Total,
            12,
            Period::of(2027, 1),
            CarbonImmutable::parse('2026-12-10'),
            7,
            null,
            null,
            'maçã, pão e açaí',
        ));

        $id = PendingAction::factory()
            ->create(['type' => $proposta->type(), 'payload' => $proposta->toPayload()])
            ->getKey();

        $pendencia = PendingAction::query()->findOrFail($id);
        $lida = $pendencia->type->decode($pendencia->payload);

        $this->assertInstanceOf(CreateMovementsProposal::class, $lida);
        $this->assertSame('1234567890123.45', $lida->purchases[0]->amount->amount());
        $this->assertSame('maçã, pão e açaí', $lida->purchases[0]->description);
        $this->assertNull($lida->purchases[0]->originId);
    }
}
