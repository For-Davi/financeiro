<?php

namespace App\Ai\Tools\Support;

use App\Domain\Proposals\Proposal;

/**
 * O que o {@see ProposalArguments} monta a partir dos argumentos do modelo: a proposta e os **avisos do
 * sistema** que o modelo precisa repassar ao usuário (hoje: "a data da compra não foi dita, assumi hoje").
 */
final readonly class BuiltProposal
{
    /** @param  list<string>  $notes */
    public function __construct(
        public Proposal $proposal,
        public array $notes = [],
    ) {}
}
