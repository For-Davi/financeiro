<?php

namespace App\Ai\Tools\Support;

use App\Domain\Services\ValidationResult;
use App\Models\PendingAction;

/**
 * Uma proposta que uma tool criou ou revisou, com os alertas calculados na hora. Se `pending->message_id` é
 * `null`, o preview ainda não foi enviado ao chat; se não, é a mesma mensagem que deve ser editada.
 */
final readonly class ProposedAction
{
    public function __construct(
        public PendingAction $pending,
        public ValidationResult $validation,
    ) {}
}
