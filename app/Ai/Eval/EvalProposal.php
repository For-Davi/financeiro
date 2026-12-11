<?php

namespace App\Ai\Eval;

use App\Domain\Enums\IssueCode;
use App\Domain\Enums\PendingType;
use App\Domain\Services\ValidationResult;

/**
 * Uma proposta que o modelo deixou em `pending_actions` durante a frase, como estava **no fim** (depois de uma revisão,
 * vale o payload revisado), com os alertas que o validador calculou.
 */
final readonly class EvalProposal
{
    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public string $id,
        public PendingType $type,
        public array $payload,
        public ValidationResult $validation,
    ) {}

    /** O validador (PHP) levantou este alerta ou erro? */
    public function has(IssueCode $code): bool
    {
        return $this->validation->has($code);
    }
}
