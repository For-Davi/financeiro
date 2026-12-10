<?php

namespace Tests\Unit\Telegram;

use App\Domain\Actions\EntityChange;
use App\Domain\Actions\MovementChange;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Domain\Services\DecisionResult;
use App\Models\PendingAction;
use App\Telegram\Formatters\DecisionText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Os textos de como terminou um clique (F2-07): o aviso do alto da tela e a linha que fecha a mensagem.
 * Sem banco e sem Telegram: só objetos.
 */
class DecisionTextTest extends TestCase
{
    private function pendencia(PendingType $tipo, PendingStatus $status = PendingStatus::Confirmed): PendingAction
    {
        return new PendingAction(['type' => $tipo, 'status' => $status]);
    }

    /** @return list<MovementChange> */
    private function lancamentos(int $quantos): array
    {
        return array_map(fn (int $i): MovementChange => new MovementChange($i, null, ['value' => '10.00']), $quantos > 0 ? range(1, $quantos) : []);
    }

    /** @return list<ReceiptChange> */
    private function recebimentos(int $quantos): array
    {
        return array_map(fn (int $i): ReceiptChange => new ReceiptChange($i, null, ['value' => '10.00']), $quantos > 0 ? range(1, $quantos) : []);
    }

    // ------------------------------------------------------------ ✅ confirmado

    /** @return array<string, array{0: PendingType, 1: int, 2: string}> */
    public static function confirmacoes(): array
    {
        return [
            'criar 1 lançamento' => [PendingType::CreateMovements, 1, '✅ Confirmado: 1 lançamento gravado.'],
            'criar 3 lançamentos (parcelas)' => [PendingType::CreateMovements, 3, '✅ Confirmado: 3 lançamentos gravados.'],
            'alterar 1 lançamento' => [PendingType::UpdateMovements, 1, '✅ Confirmado: 1 lançamento alterado.'],
            'alterar 2 lançamentos' => [PendingType::UpdateMovements, 2, '✅ Confirmado: 2 lançamentos alterados.'],
            'alterar sem mudar nada' => [PendingType::UpdateMovements, 0, '✅ Confirmado: nada mudou, os lançamentos já estavam assim.'],
            'apagar 1 lançamento' => [PendingType::DeleteMovements, 1, '✅ Confirmado: 1 lançamento apagado.'],
            'apagar 3 lançamentos' => [PendingType::DeleteMovements, 3, '✅ Confirmado: 3 lançamentos apagados.'],
            'registrar 1 recebimento' => [PendingType::CreateReceipts, 1, '✅ Confirmado: 1 recebimento registrado.'],
            'registrar 2 recebimentos' => [PendingType::CreateReceipts, 2, '✅ Confirmado: 2 recebimentos registrados.'],
            'alterar 1 recebimento' => [PendingType::UpdateReceipts, 1, '✅ Confirmado: 1 recebimento alterado.'],
            'alterar recebimento sem mudar' => [PendingType::UpdateReceipts, 0, '✅ Confirmado: nada mudou, os recebimentos já estavam assim.'],
            'apagar 2 recebimentos' => [PendingType::DeleteReceipts, 2, '✅ Confirmado: 2 recebimentos apagados.'],
        ];
    }

    #[DataProvider('confirmacoes')]
    public function test_o_rodape_de_confirmado_diz_o_que_foi_gravado(PendingType $tipo, int $quantos, string $esperado): void
    {
        $recibo = in_array($tipo, [PendingType::CreateReceipts, PendingType::UpdateReceipts, PendingType::DeleteReceipts], true);
        $mudancas = $recibo ? $this->recebimentos($quantos) : $this->lancamentos($quantos);

        $resultado = DecisionResult::confirmed($this->pendencia($tipo), $mudancas);

        $this->assertSame($esperado, DecisionText::footer($resultado));
        $this->assertSame('Confirmado ✅', DecisionText::toast($resultado));
        $this->assertFalse(DecisionText::alert($resultado));
    }

    /** @return array<string, array{0: PendingType, 1: EntityKind, 2: string}> */
    public static function entidades(): array
    {
        return [
            'devedor cadastrado' => [PendingType::CreateEntity, EntityKind::Member, '✅ Confirmado: devedor cadastrado.'],
            'origem cadastrada' => [PendingType::CreateEntity, EntityKind::Origin, '✅ Confirmado: origem cadastrada.'],
            'categoria renomeada' => [PendingType::RenameEntity, EntityKind::Category, '✅ Confirmado: categoria renomeada.'],
            'devedor renomeado' => [PendingType::RenameEntity, EntityKind::Member, '✅ Confirmado: devedor renomeado.'],
            'origem arquivada' => [PendingType::ArchiveEntity, EntityKind::Origin, '✅ Confirmado: origem arquivada.'],
            'devedor desarquivado' => [PendingType::UnarchiveEntity, EntityKind::Member, '✅ Confirmado: devedor desarquivado.'],
            'categoria desarquivada' => [PendingType::UnarchiveEntity, EntityKind::Category, '✅ Confirmado: categoria desarquivada.'],
        ];
    }

    #[DataProvider('entidades')]
    public function test_o_rodape_de_entidade_concorda_o_genero(PendingType $tipo, EntityKind $tipoDeEntidade, string $esperado): void
    {
        $resultado = DecisionResult::confirmed($this->pendencia($tipo), [new EntityChange($tipoDeEntidade, 1, null, ['name' => 'X'])]);

        $this->assertSame($esperado, DecisionText::footer($resultado));
    }

    // ------------------------------------------------------------ ❌ ⛔ ⌛

    public function test_cancelado(): void
    {
        $resultado = DecisionResult::cancelled($this->pendencia(PendingType::CreateMovements, PendingStatus::Cancelled));

        $this->assertSame('❌ Cancelado. Nada foi gravado.', DecisionText::footer($resultado));
        $this->assertSame('Cancelado.', DecisionText::toast($resultado));
        $this->assertFalse(DecisionText::alert($resultado));
    }

    public function test_recusado_mostra_o_motivo_e_e_o_unico_que_vira_alerta(): void
    {
        $resultado = DecisionResult::refused($this->pendencia(PendingType::CreateMovements, PendingStatus::Failed), 'Devedor arquivado.');

        $this->assertSame('⛔ Não gravei nada: Devedor arquivado.', DecisionText::footer($resultado));
        $this->assertSame('Não gravei nada: Devedor arquivado.', DecisionText::toast($resultado));
        $this->assertTrue(DecisionText::alert($resultado));
    }

    public function test_motivo_muito_longo_e_cortado_no_aviso_e_no_rodape(): void
    {
        $resultado = DecisionResult::refused($this->pendencia(PendingType::CreateMovements, PendingStatus::Failed), str_repeat('x', 1000));

        $this->assertLessThanOrEqual(200, mb_strlen(DecisionText::toast($resultado)), 'o Telegram aceita até 200 no aviso');
        $this->assertLessThanOrEqual(400, mb_strlen((string) DecisionText::footer($resultado)));
        $this->assertStringEndsWith('…', DecisionText::toast($resultado));
    }

    public function test_expirado(): void
    {
        $resultado = DecisionResult::expired($this->pendencia(PendingType::CreateMovements, PendingStatus::Expired));

        $this->assertSame('⌛ Esta proposta expirou sem confirmação. Faça o pedido de novo.', DecisionText::footer($resultado));
        $this->assertSame('Essa proposta expirou. Faça o pedido de novo.', DecisionText::toast($resultado));
        $this->assertFalse(DecisionText::alert($resultado));
    }

    // ------------------------------------------------------------ cliques que não mudam nada

    /** @return array<string, array{0: PendingStatus, 1: string}> */
    public static function jaResolvidas(): array
    {
        return [
            'confirmada' => [PendingStatus::Confirmed, 'Essa proposta já foi confirmada.'],
            'cancelada' => [PendingStatus::Cancelled, 'Essa proposta já foi cancelada.'],
            'recusada' => [PendingStatus::Failed, 'Essa proposta foi recusada na gravação e está encerrada.'],
            'expirada' => [PendingStatus::Expired, 'Essa proposta expirou. Faça o pedido de novo.'],
        ];
    }

    #[DataProvider('jaResolvidas')]
    public function test_clique_repetido_so_avisa_e_nao_reescreve_a_mensagem(PendingStatus $status, string $aviso): void
    {
        $resultado = DecisionResult::alreadyHandled($this->pendencia(PendingType::CreateMovements, $status));

        $this->assertSame($aviso, DecisionText::toast($resultado));
        $this->assertNull(DecisionText::footer($resultado), 'o primeiro clique já fechou a mensagem');
        $this->assertFalse(DecisionText::alert($resultado));
    }

    public function test_quem_nao_pode_nao_descobre_se_a_proposta_existe(): void
    {
        $proibido = DecisionResult::forbidden();
        $inexistente = DecisionResult::notFound();

        $this->assertSame(DecisionText::toast($inexistente), DecisionText::toast($proibido), 'o mesmo aviso nos dois casos');
        $this->assertSame('Não encontrei essa proposta.', DecisionText::toast($proibido));
        $this->assertNull(DecisionText::footer($proibido));
        $this->assertNull(DecisionText::footer($inexistente));
    }

    public function test_nenhum_aviso_passa_do_limite_do_telegram(): void
    {
        $pendencia = $this->pendencia(PendingType::CreateMovements);

        foreach ([
            DecisionResult::confirmed($pendencia, []),
            DecisionResult::cancelled($pendencia),
            DecisionResult::refused($pendencia, str_repeat('é', 5000)),
            DecisionResult::alreadyHandled($pendencia),
            DecisionResult::expired($pendencia),
            DecisionResult::forbidden(),
            DecisionResult::notFound(),
        ] as $resultado) {
            $this->assertLessThanOrEqual(200, mb_strlen(DecisionText::toast($resultado)), $resultado->status->value);
        }
    }

    public function test_todo_status_tem_aviso(): void
    {
        $pendencia = $this->pendencia(PendingType::CreateMovements);
        $resultados = [
            DecisionStatus::Confirmed->value => DecisionResult::confirmed($pendencia, []),
            DecisionStatus::Cancelled->value => DecisionResult::cancelled($pendencia),
            DecisionStatus::Refused->value => DecisionResult::refused($pendencia, 'x'),
            DecisionStatus::AlreadyHandled->value => DecisionResult::alreadyHandled($pendencia),
            DecisionStatus::Expired->value => DecisionResult::expired($pendencia),
            DecisionStatus::Forbidden->value => DecisionResult::forbidden(),
            DecisionStatus::NotFound->value => DecisionResult::notFound(),
        ];

        $this->assertCount(count(DecisionStatus::cases()), $resultados, 'um caso novo em DecisionStatus pede texto novo aqui');

        foreach ($resultados as $resultado) {
            $this->assertNotSame('', DecisionText::toast($resultado));
        }
    }
}
