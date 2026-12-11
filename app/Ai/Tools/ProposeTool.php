<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\BuiltProposal;
use App\Ai\Tools\Support\ProposalArguments;
use App\Ai\Tools\Support\ProposalSession;
use App\Ai\Tools\Support\ProposalSummary;
use App\Domain\Services\PendingActionService;
use Laravel\Ai\Tools\Request;

/**
 * Uma tool `propose_*`: lê os argumentos do modelo, monta a proposta do tipo dela ({@see ProposalArguments}) e a
 * propõe. Cada subclasse só diz o nome, o schema e **qual montagem** usar; o resto é igual ({@see WriteTool}).
 */
abstract class ProposeTool extends WriteTool
{
    public function __construct(
        ProposalSession $session,
        PendingActionService $proposals,
        ProposalSummary $summary,
        protected readonly ProposalArguments $builder,
    ) {
        parent::__construct($session, $proposals, $summary);
    }

    abstract protected function build(Request $request): BuiltProposal;

    protected function run(Request $request): array
    {
        $built = $this->build($request);

        return $this->report(
            $this->proposals->propose($this->session->author, $this->session->chatId, $built->proposal),
            $built,
            revised: false,
        );
    }
}
