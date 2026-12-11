<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\BuiltProposal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/** `propose_delete_receipt` (seção 8.3): propõe **apagar** recebimentos (*soft delete*, reversível pelo `/desfazer`). */
final class ProposeDeleteReceiptTool extends ProposeTool
{
    public function name(): string
    {
        return 'propose_delete_receipt';
    }

    public function description(): Stringable|string
    {
        return 'Prepara a proposta de APAGAR recebimentos (reversível). Não apaga: o usuário confere e confirma. Ache os ids antes com query_receipts.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ids' => $schema->array()->items($schema->integer())->description('Ids dos recebimentos a apagar (os que query_receipts devolve). Nunca invente ids.')->required(),
        ];
    }

    protected function build(Request $request): BuiltProposal
    {
        return $this->builder->deleteReceipts($request);
    }
}
