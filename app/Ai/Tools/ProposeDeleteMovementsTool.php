<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\BuiltProposal;
use App\Ai\Tools\Support\ProposalSchema;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `propose_delete_movements` (seção 8.3): propõe **apagar** lançamentos. Apagar é *soft delete* e reversível pelo
 * `/desfazer` (seção 7, regra 6). O escopo — só uma parcela, todas do grupo, da parcela N em diante, de N a M,
 * ou ids específicos — chega como `ids` ou `group_id` (+ parcelas) e vira ids.
 */
final class ProposeDeleteMovementsTool extends ProposeTool
{
    public function name(): string
    {
        return 'propose_delete_movements';
    }

    public function description(): Stringable|string
    {
        return 'Prepara a proposta de APAGAR lançamentos (reversível). Não apaga: o usuário confere as linhas e confirma. '
            .'Escopo: ids específicos, ou group_id (todas as parcelas do grupo, ou de from_installment a to_installment). '
            .'Ache os ids ou o grupo antes com query_movements ou list_installments.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ProposalSchema::movementScope($schema);
    }

    protected function build(Request $request): BuiltProposal
    {
        return $this->builder->deleteMovements($request);
    }
}
