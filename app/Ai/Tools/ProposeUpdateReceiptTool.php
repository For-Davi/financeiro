<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\BuiltProposal;
use App\Ai\Tools\Support\ProposalSchema;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/** `propose_update_receipt` (seção 8.3): propõe **alterar** recebimentos que já existem, escolhidos por id. */
final class ProposeUpdateReceiptTool extends ProposeTool
{
    public function name(): string
    {
        return 'propose_update_receipt';
    }

    public function description(): Stringable|string
    {
        return 'Prepara a proposta de ALTERAR recebimentos que já existem (valor, data, competência, devedor, descrição). Não grava: o usuário confere e confirma. '
            .'Ache os ids antes com query_receipts. Só entra o que mudar; para tirar a descrição use clear.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ids' => $schema->array()->items($schema->integer())->description('Ids dos recebimentos (os que query_receipts devolve). Nunca invente ids.')->required(),
            'value' => $schema->string()->description('Novo valor recebido (vale para todos os escolhidos).'),
            'date_receipt' => $schema->string()->description('Nova data do recebimento: dd/mm/aaaa.'),
            'period' => $schema->string()->description('Nova competência que o pagamento quita: AAAA-MM.'),
            'member' => $schema->string()->description('Novo devedor: nome ou id.'),
            'description' => $schema->string()->description('Nova descrição.'),
            'clear' => ProposalSchema::clear($schema, 'Campos a TIRAR do recebimento.', ['description']),
        ];
    }

    protected function build(Request $request): BuiltProposal
    {
        return $this->builder->updateReceipts($request);
    }
}
