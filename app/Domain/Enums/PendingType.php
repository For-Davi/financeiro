<?php

namespace App\Domain\Enums;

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
use App\Domain\Proposals\UndoProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;

/**
 * O que uma proposta (`pending_actions.type`) pede para gravar quando o admin confirmar. Cada tipo
 * tem uma classe em `App\Domain\Proposals` que sabe virar `payload` JSON e voltar, e uma Action em
 * `App\Domain\Actions` que grava.
 *
 * Os valores cabem em `varchar(50)` e não mudam depois de gravados (já estão em linhas do banco).
 */
enum PendingType: string
{
    case CreateMovements = 'create_movements';
    case UpdateMovements = 'update_movements';
    case DeleteMovements = 'delete_movements';
    case CreateReceipts = 'create_receipts';
    case UpdateReceipts = 'update_receipts';
    case DeleteReceipts = 'delete_receipts';
    case CreateEntity = 'create_entity';
    case RenameEntity = 'rename_entity';
    case ArchiveEntity = 'archive_entity';
    case UnarchiveEntity = 'unarchive_entity';
    case Undo = 'undo';

    /** @return class-string<Proposal> */
    public function proposalClass(): string
    {
        return match ($this) {
            self::CreateMovements => CreateMovementsProposal::class,
            self::UpdateMovements => UpdateMovementsProposal::class,
            self::DeleteMovements => DeleteMovementsProposal::class,
            self::CreateReceipts => CreateReceiptsProposal::class,
            self::UpdateReceipts => UpdateReceiptsProposal::class,
            self::DeleteReceipts => DeleteReceiptsProposal::class,
            self::CreateEntity => CreateEntityProposal::class,
            self::RenameEntity => RenameEntityProposal::class,
            self::ArchiveEntity => ArchiveEntityProposal::class,
            self::UnarchiveEntity => UnarchiveEntityProposal::class,
            self::Undo => UndoProposal::class,
        };
    }

    /** O que a proposta faz, em português: é como o agente de IA enxerga a pendência (F3-02). */
    public function label(): string
    {
        return match ($this) {
            self::CreateMovements => 'lançar compras',
            self::UpdateMovements => 'alterar lançamentos',
            self::DeleteMovements => 'apagar lançamentos',
            self::CreateReceipts => 'registrar recebimentos',
            self::UpdateReceipts => 'alterar recebimentos',
            self::DeleteReceipts => 'apagar recebimentos',
            self::CreateEntity => 'criar cadastro',
            self::RenameEntity => 'renomear cadastro',
            self::ArchiveEntity => 'arquivar cadastro',
            self::UnarchiveEntity => 'desarquivar cadastro',
            self::Undo => 'desfazer a última ação',
        };
    }

    /** O `action` que a confirmação deste tipo grava em `audit_logs` (renomear conta como alterar). */
    public function auditAction(): AuditAction
    {
        return match ($this) {
            self::CreateMovements, self::CreateReceipts, self::CreateEntity => AuditAction::Create,
            self::UpdateMovements, self::UpdateReceipts, self::RenameEntity => AuditAction::Update,
            self::DeleteMovements, self::DeleteReceipts => AuditAction::Delete,
            self::ArchiveEntity => AuditAction::Archive,
            self::UnarchiveEntity => AuditAction::Unarchive,
            self::Undo => AuditAction::Undo,
        };
    }

    /**
     * Reconstrói a proposta a partir do `payload` gravado (o que {@see Proposal::toPayload()} devolveu).
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws InvalidProposalPayload se o payload não tem o formato do tipo
     */
    public function decode(array $payload): Proposal
    {
        return $this->proposalClass()::fromPayload($payload);
    }
}
