<?php

namespace Tests\Unit\Proposals;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\NewEntity;
use App\Domain\Actions\NewMovements;
use App\Domain\Actions\NewReceipt;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Domain\Enums\PendingType;
use App\Domain\Proposals\ArchiveEntityProposal;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\InvalidProposalPayload;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RenameEntityProposal;
use App\Domain\Proposals\UnarchiveEntityProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Cada proposta vira `payload` JSON e volta igual (F2-05). Puro: sem banco. O que passa pelo MySQL de
 * verdade está em `Feature/Models/PendingActionPayloadTest`.
 */
class ProposalPayloadTest extends TestCase
{
    private static function dia(string $data): CarbonImmutable
    {
        return CarbonImmutable::parse($data);
    }

    private static function lancamentos(): CreateMovementsProposal
    {
        return new CreateMovementsProposal(
            new NewMovements(Money::of('300'), AmountMode::Total, 3, Period::of(2027, 1), self::dia('2026-12-10'), 7, 2, 3, 'tênis do Fulano'),
            new NewMovements(Money::of('10.5'), AmountMode::PerInstallment, 1, Period::of(2026, 12), self::dia('2026-12-09'), 8),
        );
    }

    /** @return array<string, array{Proposal}> */
    public static function todas(): array
    {
        $patchDeLancamento = MovementPatch::none()
            ->value(Money::of('120'))
            ->dateBuy(self::dia('2026-12-01'))
            ->period(Period::of(2027, 2))
            ->member(3)
            ->origin(null)
            ->category(5)
            ->description('novo texto');

        return [
            'lançar compras' => [self::lancamentos()],
            'lançar compra sem nenhum item' => [new CreateMovementsProposal],
            'alterar lançamentos' => [new UpdateMovementsProposal([4, 5], $patchDeLancamento)],
            'alterar lançamentos deslocando o período' => [new UpdateMovementsProposal([4, 5, 6], MovementPatch::none()->shiftPeriod(-2))],
            'alterar lançamentos sem mudar nada' => [new UpdateMovementsProposal([4], MovementPatch::none())],
            'apagar lançamentos' => [new DeleteMovementsProposal([9, 3, 5])],
            'registrar recebimentos' => [new CreateReceiptsProposal(
                new NewReceipt(Money::of('300'), Period::of(2026, 12), self::dia('2026-12-10'), 7, 'pix'),
                new NewReceipt(Money::of('50.25'), Period::of(2027, 1), self::dia('2026-12-11'), 8),
            )],
            'alterar recebimentos' => [new UpdateReceiptsProposal([2, 3], ReceiptPatch::none()
                ->value(Money::of('250'))
                ->dateReceipt(self::dia('2026-12-02'))
                ->period(Period::of(2027, 2))
                ->member(3)
                ->description(null))],
            'apagar recebimentos' => [new DeleteReceiptsProposal([6, 7])],
            'criar devedor' => [new CreateEntityProposal(NewEntity::member('Beatriz', ['Bia', 'Bea']))],
            'criar origem' => [new CreateEntityProposal(NewEntity::origin('Nubank', OriginKind::Card, 10, 3))],
            'criar origem só com o nome' => [new CreateEntityProposal(NewEntity::origin('Caixinha'))],
            'criar categoria' => [new CreateEntityProposal(NewEntity::category('Mercado'))],
            'renomear' => [new RenameEntityProposal(EntityKind::Origin, 4, 'Nu Bank')],
            'arquivar' => [new ArchiveEntityProposal(EntityKind::Category, 2)],
            'desarquivar' => [new UnarchiveEntityProposal(EntityKind::Member, 1)],
        ];
    }

    #[DataProvider('todas')]
    public function test_cada_proposta_sobrevive_ao_json_do_banco(Proposal $proposta): void
    {
        /** @var array<string, mixed> $gravado */
        $gravado = json_decode(json_encode($proposta->toPayload(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        $lida = $proposta->type()->decode($gravado);

        $this->assertInstanceOf($proposta::class, $lida);
        $this->assertSame($proposta->type(), $lida->type());
        $this->assertSame($proposta->toPayload(), $lida->toPayload());
    }

    #[DataProvider('todas')]
    public function test_o_tipo_da_proposta_aponta_de_volta_para_a_propria_classe(Proposal $proposta): void
    {
        $this->assertSame($proposta::class, $proposta->type()->proposalClass());
    }

    public function test_lancamentos_formato_do_payload(): void
    {
        $this->assertSame([
            'purchases' => [
                [
                    'amount' => '300.00',
                    'mode' => 'total',
                    'quantity' => 3,
                    'first_period' => '2027-01',
                    'date_buy' => '2026-12-10',
                    'member_id' => 7,
                    'origin_id' => 2,
                    'category_id' => 3,
                    'description' => 'tênis do Fulano',
                ],
                [
                    'amount' => '10.50',
                    'mode' => 'per_installment',
                    'quantity' => 1,
                    'first_period' => '2026-12',
                    'date_buy' => '2026-12-09',
                    'member_id' => 8,
                    'origin_id' => null,
                    'category_id' => null,
                    'description' => null,
                ],
            ],
        ], self::lancamentos()->toPayload());
    }

    public function test_lancamentos_voltam_com_os_mesmos_dados(): void
    {
        $lida = PendingType::CreateMovements->decode(self::lancamentos()->toPayload());

        $this->assertInstanceOf(CreateMovementsProposal::class, $lida);
        $this->assertCount(2, $lida->purchases);

        [$primeira, $segunda] = $lida->purchases;

        $this->assertSame('300.00', $primeira->amount->amount());
        $this->assertSame(AmountMode::Total, $primeira->mode);
        $this->assertSame(3, $primeira->quantity);
        $this->assertSame('2027-01', $primeira->firstPeriod->value());
        $this->assertSame('2026-12-10', $primeira->dateBuy->toDateString());
        $this->assertSame([7, 2, 3], [$primeira->memberId, $primeira->originId, $primeira->categoryId]);
        $this->assertSame('tênis do Fulano', $primeira->description);

        $this->assertSame(AmountMode::PerInstallment, $segunda->mode);
        $this->assertNull($segunda->originId);
        $this->assertNull($segunda->categoryId);
        $this->assertNull($segunda->description);
    }

    public function test_alteracao_de_lancamento_guarda_so_o_que_muda(): void
    {
        $proposta = new UpdateMovementsProposal([4, 5], MovementPatch::none()->description('novo'));

        $this->assertSame(['ids' => [4, 5], 'changes' => ['description' => 'novo']], $proposta->toPayload());
    }

    public function test_alteracao_de_lancamento_guarda_o_limpar_como_nulo(): void
    {
        $proposta = new UpdateMovementsProposal([4], MovementPatch::none()->origin(null)->category(null)->description(null));

        $this->assertSame(
            ['ids' => [4], 'changes' => ['origin_id' => null, 'category_id' => null, 'description' => null]],
            $proposta->toPayload(),
        );

        $lida = PendingType::UpdateMovements->decode($proposta->toPayload());

        $this->assertInstanceOf(UpdateMovementsProposal::class, $lida);
        $this->assertTrue($lida->patch->has('origin_id'));
        $this->assertNull($lida->patch->get('origin_id'));
        $this->assertTrue($lida->patch->has('category_id'));
        $this->assertTrue($lida->patch->has('description'));
        $this->assertFalse($lida->patch->has('value'));
    }

    public function test_alteracao_de_lancamento_com_deslocamento_de_periodo(): void
    {
        $proposta = new UpdateMovementsProposal([4, 5], MovementPatch::none()->shiftPeriod(-2));

        $this->assertSame(['ids' => [4, 5], 'changes' => ['shift_months' => -2]], $proposta->toPayload());

        $lida = PendingType::UpdateMovements->decode($proposta->toPayload());

        $this->assertInstanceOf(UpdateMovementsProposal::class, $lida);
        $this->assertSame(-2, $lida->patch->get('shift_months'));
        $this->assertFalse($lida->patch->has('period'));
    }

    public function test_ids_repetidos_sao_ignorados_e_o_escopo_e_por_ids(): void
    {
        $proposta = new UpdateMovementsProposal([5, 5, 3], MovementPatch::none()->value(Money::of('1')));

        $this->assertSame([5, 3], $proposta->ids);
        $this->assertSame([5, 3], $proposta->scope()->ids);
        $this->assertTrue($proposta->scope()->isByIds());
        $this->assertSame([9, 3], (new DeleteMovementsProposal([9, 9, 3]))->scope()->ids);
    }

    public function test_lancamento_sem_ids_e_recusado_na_montagem_com_a_mensagem_da_action(): void
    {
        $this->expectException(ActionException::class);
        $this->expectExceptionMessage('Informe pelo menos um lançamento.');

        new DeleteMovementsProposal([]);
    }

    public function test_alteracao_de_lancamento_sem_ids_e_recusada_na_montagem(): void
    {
        $this->expectException(ActionException::class);

        new UpdateMovementsProposal([], MovementPatch::none());
    }

    public function test_payload_de_lancamento_sem_ids_e_payload_invalido(): void
    {
        $this->expectException(InvalidProposalPayload::class);
        $this->expectExceptionMessage('Informe pelo menos um lançamento.');

        PendingType::DeleteMovements->decode(['ids' => []]);
    }

    public function test_payload_com_periodo_e_deslocamento_juntos_e_invalido(): void
    {
        $this->expectException(InvalidProposalPayload::class);

        PendingType::UpdateMovements->decode([
            'ids' => [1],
            'changes' => ['period' => '2027-01', 'shift_months' => 1],
        ]);
    }

    public function test_recebimentos_formato_do_payload(): void
    {
        $proposta = new CreateReceiptsProposal(
            new NewReceipt(Money::of('300'), Period::of(2026, 12), self::dia('2026-12-10'), 7, 'pix'),
            new NewReceipt(Money::of('50.25'), Period::of(2027, 1), self::dia('2026-12-11'), 8),
        );

        $this->assertSame([
            'receipts' => [
                ['value' => '300.00', 'period' => '2026-12', 'date_receipt' => '2026-12-10', 'member_id' => 7, 'description' => 'pix'],
                ['value' => '50.25', 'period' => '2027-01', 'date_receipt' => '2026-12-11', 'member_id' => 8, 'description' => null],
            ],
        ], $proposta->toPayload());
    }

    public function test_alteracao_de_recebimento_guarda_so_o_que_muda_e_limpar_e_nulo(): void
    {
        $proposta = new UpdateReceiptsProposal([2, 2, 3], ReceiptPatch::none()->description(null));

        $this->assertSame([2, 3], $proposta->ids);
        $this->assertSame(['ids' => [2, 3], 'changes' => ['description' => null]], $proposta->toPayload());

        $lida = PendingType::UpdateReceipts->decode($proposta->toPayload());

        $this->assertInstanceOf(UpdateReceiptsProposal::class, $lida);
        $this->assertTrue($lida->patch->has('description'));
        $this->assertNull($lida->patch->get('description'));
        $this->assertFalse($lida->patch->has('value'));
    }

    public function test_recebimento_sem_ids_nao_e_recusado_aqui(): void
    {
        // Quem recusa é o ProposalValidator/Action ("Informe pelo menos um recebimento.").
        $this->assertSame([], (new UpdateReceiptsProposal([], ReceiptPatch::none()))->ids);
        $this->assertSame([], (new DeleteReceiptsProposal([]))->ids);
    }

    public function test_criar_entidade_leva_so_os_campos_do_tipo(): void
    {
        $this->assertSame(
            ['kind' => 'member', 'name' => 'Beatriz', 'aliases' => ['Bia', 'Bea']],
            (new CreateEntityProposal(NewEntity::member('Beatriz', ['Bia', 'Bea'])))->toPayload(),
        );

        $this->assertSame(
            ['kind' => 'origin', 'name' => 'Nubank', 'origin_kind' => 'card', 'payday' => 10, 'member_id' => 3],
            (new CreateEntityProposal(NewEntity::origin('Nubank', OriginKind::Card, 10, 3)))->toPayload(),
        );

        $this->assertSame(
            ['kind' => 'origin', 'name' => 'Caixinha', 'origin_kind' => 'other', 'payday' => null, 'member_id' => null],
            (new CreateEntityProposal(NewEntity::origin('Caixinha')))->toPayload(),
        );

        $this->assertSame(
            ['kind' => 'category', 'name' => 'Mercado'],
            (new CreateEntityProposal(NewEntity::category('Mercado')))->toPayload(),
        );
    }

    public function test_criar_entidade_volta_com_os_mesmos_dados(): void
    {
        $lida = PendingType::CreateEntity->decode(
            (new CreateEntityProposal(NewEntity::origin('Nubank', OriginKind::Card, 10, 3)))->toPayload(),
        );

        $this->assertInstanceOf(CreateEntityProposal::class, $lida);
        $this->assertSame(EntityKind::Origin, $lida->entity->kind);
        $this->assertSame('Nubank', $lida->entity->name);
        $this->assertSame(OriginKind::Card, $lida->entity->originKind);
        $this->assertSame(10, $lida->entity->payday);
        $this->assertSame(3, $lida->entity->memberId);
    }

    public function test_criar_devedor_limpa_os_apelidos_como_o_cadastro(): void
    {
        $proposta = new CreateEntityProposal(NewEntity::member('  Beatriz ', ['Bia', 'bia', '  ', 'Beatriz']));

        $this->assertSame('Beatriz', $proposta->entity->name);
        $this->assertSame(['Bia'], $proposta->entity->aliases);
    }

    public function test_renomear_limpa_os_espacos_do_nome(): void
    {
        $proposta = new RenameEntityProposal(EntityKind::Origin, 4, "  Nu \u{00A0} Bank ");

        $this->assertSame('Nu Bank', $proposta->name);
        $this->assertSame(['kind' => 'origin', 'id' => 4, 'name' => 'Nu Bank'], $proposta->toPayload());
    }

    public function test_arquivar_e_desarquivar_tem_o_mesmo_formato_e_tipos_diferentes(): void
    {
        $arquivar = new ArchiveEntityProposal(EntityKind::Category, 2);
        $desarquivar = new UnarchiveEntityProposal(EntityKind::Category, 2);

        $this->assertSame(['kind' => 'category', 'id' => 2], $arquivar->toPayload());
        $this->assertSame($arquivar->toPayload(), $desarquivar->toPayload());
        $this->assertSame(PendingType::ArchiveEntity, $arquivar->type());
        $this->assertSame(PendingType::UnarchiveEntity, $desarquivar->type());
    }

    /** @return array<string, array{PendingType, array<string, mixed>}> */
    public static function payloadsCorrompidos(): array
    {
        $compra = [
            'amount' => '10.00', 'mode' => 'total', 'quantity' => 1, 'first_period' => '2027-01',
            'date_buy' => '2026-12-10', 'member_id' => 1, 'origin_id' => null, 'category_id' => null, 'description' => null,
        ];

        return [
            'lançar: vazio' => [PendingType::CreateMovements, []],
            'lançar: itens não é lista' => [PendingType::CreateMovements, ['purchases' => 'x']],
            'lançar: sem valor' => [PendingType::CreateMovements, ['purchases' => [array_diff_key($compra, ['amount' => 1])]]],
            'lançar: modo desconhecido' => [PendingType::CreateMovements, ['purchases' => [['mode' => 'xyz'] + $compra]]],
            'lançar: quantidade em texto' => [PendingType::CreateMovements, ['purchases' => [['quantity' => '3'] + $compra]]],
            'lançar: data que não existe' => [PendingType::CreateMovements, ['purchases' => [['date_buy' => '2026-02-30'] + $compra]]],
            'lançar: competência inválida' => [PendingType::CreateMovements, ['purchases' => [['first_period' => '2027-13'] + $compra]]],
            'lançar: sem devedor' => [PendingType::CreateMovements, ['purchases' => [['member_id' => null] + $compra]]],
            'alterar: sem changes' => [PendingType::UpdateMovements, ['ids' => [1]]],
            'alterar: ids em texto' => [PendingType::UpdateMovements, ['ids' => ['1'], 'changes' => []]],
            'alterar: devedor nulo' => [PendingType::UpdateMovements, ['ids' => [1], 'changes' => ['member_id' => null]]],
            'alterar: valor em número' => [PendingType::UpdateMovements, ['ids' => [1], 'changes' => ['value' => 10]]],
            'apagar: sem ids' => [PendingType::DeleteMovements, []],
            'receber: sem competência' => [PendingType::CreateReceipts, ['receipts' => [['value' => '1.00', 'date_receipt' => '2026-12-10', 'member_id' => 1, 'description' => null]]]],
            'alterar recebimento: sem changes' => [PendingType::UpdateReceipts, ['ids' => [1]]],
            'alterar recebimento: data inválida' => [PendingType::UpdateReceipts, ['ids' => [1], 'changes' => ['date_receipt' => '10/12/2026']]],
            'apagar recebimento: ids em texto' => [PendingType::DeleteReceipts, ['ids' => ['1']]],
            'criar entidade: tipo desconhecido' => [PendingType::CreateEntity, ['kind' => 'xyz', 'name' => 'A']],
            'criar devedor: sem apelidos' => [PendingType::CreateEntity, ['kind' => 'member', 'name' => 'A']],
            'criar origem: tipo de origem desconhecido' => [PendingType::CreateEntity, ['kind' => 'origin', 'name' => 'A', 'origin_kind' => 'xyz', 'payday' => null, 'member_id' => null]],
            'criar categoria: sem nome' => [PendingType::CreateEntity, ['kind' => 'category']],
            'renomear: sem nome' => [PendingType::RenameEntity, ['kind' => 'origin', 'id' => 1]],
            'arquivar: id em texto' => [PendingType::ArchiveEntity, ['kind' => 'origin', 'id' => '1']],
            'desarquivar: sem tipo' => [PendingType::UnarchiveEntity, ['id' => 1]],
        ];
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('payloadsCorrompidos')]
    public function test_payload_corrompido_lanca_erro_proprio(PendingType $tipo, array $payload): void
    {
        $this->expectException(InvalidProposalPayload::class);

        $tipo->decode($payload);
    }
}
