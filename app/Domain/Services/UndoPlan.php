<?php

namespace App\Domain\Services;

use App\Models\PendingAction;

/**
 * O que o `/desfazer` faria com uma ação confirmada, já conferido contra o banco de agora: os passos
 * (uma linha cada) e os problemas que impedem desfazer. Sem problema nenhum, {@see self::isValid()}.
 * Todo problema de um plano é **erro** (não há alerta no desfazer): ou dá para reverter tudo, ou nada.
 */
final readonly class UndoPlan
{
    /**
     * @param  list<UndoStep>  $steps
     * @param  list<ProposalIssue>  $issues
     */
    public function __construct(
        public ?PendingAction $target,
        public array $steps,
        public array $issues,
    ) {}

    public function isValid(): bool
    {
        return $this->issues === [];
    }

    public function validation(): ValidationResult
    {
        return ValidationResult::of($this->issues);
    }
}
