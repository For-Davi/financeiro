<?php

namespace App\Domain\Services;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\ArchiveEntity;
use App\Domain\Actions\CreateEntity;
use App\Domain\Actions\CreateMovements;
use App\Domain\Actions\CreateReceipt;
use App\Domain\Actions\DeleteMovements;
use App\Domain\Actions\DeleteReceipt;
use App\Domain\Actions\EntityChange;
use App\Domain\Actions\MovementChange;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Actions\RenameEntity;
use App\Domain\Actions\UnarchiveEntity;
use App\Domain\Actions\UndoPendingAction;
use App\Domain\Actions\UpdateMovements;
use App\Domain\Actions\UpdateReceipt;
use App\Domain\Proposals\ArchiveEntityProposal;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RenameEntityProposal;
use App\Domain\Proposals\UnarchiveEntityProposal;
use App\Domain\Proposals\UndoProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * Liga uma {@see Proposal} ao que existe do outro lado: o {@see ProposalValidator} (na hora de
 * propor) e a Action certa (na hora de confirmar). É o único lugar que conhece o par
 * "tipo de proposta → Action", para o {@see PendingActionService} cuidar só do ciclo de vida.
 */
final class ProposalRunner
{
    public function __construct(
        private readonly ProposalValidator $validator,
        private readonly Container $container,
    ) {}

    /**
     * Erros e alertas da seção 7.1. Propostas de entidade não têm pré-validação (decisão da F2-04):
     * as Actions recusam na gravação, com mensagem em português. O desfazer é conferido pelo
     * {@see UndoPlanner} (a ação ainda é desfazível e as linhas continuam como ela as deixou).
     */
    public function validate(Proposal $proposal): ValidationResult
    {
        return match (true) {
            $proposal instanceof CreateMovementsProposal => $this->validator->createMovements(...$proposal->purchases),
            $proposal instanceof UpdateMovementsProposal => $this->validator->updateMovements($proposal->scope(), $proposal->patch),
            $proposal instanceof DeleteMovementsProposal => $this->validator->deleteMovements($proposal->scope()),
            $proposal instanceof CreateReceiptsProposal => $this->validator->createReceipts(...$proposal->receipts),
            $proposal instanceof UpdateReceiptsProposal => $this->validator->updateReceipts($proposal->ids, $proposal->patch),
            $proposal instanceof DeleteReceiptsProposal => $this->validator->deleteReceipts($proposal->ids),
            $proposal instanceof CreateEntityProposal,
            $proposal instanceof RenameEntityProposal,
            $proposal instanceof ArchiveEntityProposal,
            $proposal instanceof UnarchiveEntityProposal => ValidationResult::of([]),
            $proposal instanceof UndoProposal => $this->action(UndoPlanner::class)->plan($proposal)->validation(),
            default => throw new LogicException('Proposta sem validação: '.$proposal::class),
        };
    }

    /**
     * Grava, pela Action do tipo, e devolve o antes/depois de cada linha. Deve rodar dentro de uma
     * transação aberta por quem chama (junto com a auditoria): a Action também abre a sua, que vira
     * um ponto de salvamento.
     *
     * @return list<MovementChange|ReceiptChange|EntityChange>
     *
     * @throws ActionException uma regra de domínio recusou; nada foi gravado
     */
    public function execute(Proposal $proposal): array
    {
        return match (true) {
            $proposal instanceof CreateMovementsProposal => $this->action(CreateMovements::class)->handle(...$proposal->purchases),
            $proposal instanceof UpdateMovementsProposal => $this->action(UpdateMovements::class)->handle($proposal->scope(), $proposal->patch),
            $proposal instanceof DeleteMovementsProposal => $this->action(DeleteMovements::class)->handle($proposal->scope()),
            $proposal instanceof CreateReceiptsProposal => $this->action(CreateReceipt::class)->handle(...$proposal->receipts),
            $proposal instanceof UpdateReceiptsProposal => $this->action(UpdateReceipt::class)->handle($proposal->ids, $proposal->patch),
            $proposal instanceof DeleteReceiptsProposal => $this->action(DeleteReceipt::class)->handle($proposal->ids),
            $proposal instanceof CreateEntityProposal => [$this->action(CreateEntity::class)->handle($proposal->entity)],
            $proposal instanceof RenameEntityProposal => [$this->action(RenameEntity::class)->handle($proposal->kind, $proposal->id, $proposal->name)],
            $proposal instanceof ArchiveEntityProposal => [$this->action(ArchiveEntity::class)->handle($proposal->kind, $proposal->id)],
            $proposal instanceof UnarchiveEntityProposal => [$this->action(UnarchiveEntity::class)->handle($proposal->kind, $proposal->id)],
            $proposal instanceof UndoProposal => $this->action(UndoPendingAction::class)->handle($proposal),
            default => throw new LogicException('Proposta sem Action: '.$proposal::class),
        };
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function action(string $class): object
    {
        return $this->container->make($class);
    }
}
