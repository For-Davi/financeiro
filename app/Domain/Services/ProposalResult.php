<?php

namespace App\Domain\Services;

use App\Models\PendingAction;

/**
 * O resultado de propor ou revisar. Com erro de validação **nenhuma pendência é criada ou alterada**
 * (`pending` é `null`) e `validation` diz o que corrigir; sem erro, `pending` é a pendência já salva
 * e `validation` traz só alertas, para o preview mostrar.
 */
final readonly class ProposalResult
{
    public function __construct(
        public ?PendingAction $pending,
        public ValidationResult $validation,
    ) {}

    /** A proposta foi aceita e está salva, aguardando o clique. */
    public function accepted(): bool
    {
        return $this->pending !== null;
    }
}
