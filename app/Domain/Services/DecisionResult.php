<?php

namespace App\Domain\Services;

use App\Domain\Actions\EntityChange;
use App\Domain\Actions\MovementChange;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Enums\DecisionStatus;
use App\Models\PendingAction;

/**
 * A resposta de {@see PendingActionService::confirm()} e de `cancel()`. O serviço não fala com o
 * Telegram: quem edita a mensagem e responde ao callback (F2-07) decide o texto pelo `status`.
 *
 *  - `pending`: a pendência como ficou (`null` em `Forbidden` e `NotFound`, para não confirmar a
 *    ninguém que ela existe);
 *  - `message`: só em `Refused`, a recusa da regra de domínio, em português e mostrável;
 *  - `changes`: só em `Confirmed`, o antes/depois de cada linha gravada.
 */
final readonly class DecisionResult
{
    /** @param  list<MovementChange|ReceiptChange|EntityChange>  $changes */
    private function __construct(
        public DecisionStatus $status,
        public ?PendingAction $pending = null,
        public ?string $message = null,
        public array $changes = [],
    ) {}

    /** @param  list<MovementChange|ReceiptChange|EntityChange>  $changes */
    public static function confirmed(PendingAction $pending, array $changes): self
    {
        return new self(DecisionStatus::Confirmed, $pending, changes: $changes);
    }

    public static function cancelled(PendingAction $pending): self
    {
        return new self(DecisionStatus::Cancelled, $pending);
    }

    public static function refused(PendingAction $pending, string $message): self
    {
        return new self(DecisionStatus::Refused, $pending, $message);
    }

    public static function alreadyHandled(PendingAction $pending): self
    {
        return new self(DecisionStatus::AlreadyHandled, $pending);
    }

    public static function expired(PendingAction $pending): self
    {
        return new self(DecisionStatus::Expired, $pending);
    }

    public static function forbidden(): self
    {
        return new self(DecisionStatus::Forbidden);
    }

    public static function notFound(): self
    {
        return new self(DecisionStatus::NotFound);
    }

    /** Este clique gravou ou cancelou de fato (e não só encontrou a proposta já resolvida). */
    public function changedSomething(): bool
    {
        return $this->status === DecisionStatus::Confirmed || $this->status === DecisionStatus::Cancelled;
    }
}
