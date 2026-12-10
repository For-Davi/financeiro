<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\UndoPendingAction;
use App\Domain\Enums\PendingType;

/**
 * Desfazer uma ação já confirmada ({@see UndoPendingAction}): `targetId` é a `pending_actions.id` dela e
 * `authorId` (`telegram_users.id`) é quem a confirmou e agora pede o desfazer. Só se desfaz a **própria**
 * ação; a conferência acontece quando se propõe e de novo quando se confirma.
 *
 * O desfazer segue o mesmo ciclo de qualquer alteração (preview, ✅/❌, prazo, idempotência), então o
 * usuário vê o que será revertido antes de decidir. O que muda em cada linha sai do `audit_logs` da
 * ação alvo, não do payload: o payload só aponta para ela.
 */
final readonly class UndoProposal implements Proposal
{
    public function __construct(public string $targetId, public int $authorId) {}

    public function type(): PendingType
    {
        return PendingType::Undo;
    }

    public function toPayload(): array
    {
        return ['target' => $this->targetId, 'author_id' => $this->authorId];
    }

    public static function fromPayload(array $data): self
    {
        $reader = new PayloadReader($data);

        return new self($reader->string('target'), $reader->int('author_id'));
    }
}
