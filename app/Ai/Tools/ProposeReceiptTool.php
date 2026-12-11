<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\BuiltProposal;
use App\Ai\Tools\Support\ProposalArguments;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `propose_receipt` (seção 8.3): propõe **registrar** um ou mais recebimentos (dinheiro que o devedor pagou). A
 * competência que o pagamento quita é sempre exigida: "recebimento sem período → pergunta a competência"
 * (seção 7, regra 4) é do agente, e a tool recusa sem ela em vez de adivinhar.
 */
final class ProposeReceiptTool extends ProposeTool
{
    public function name(): string
    {
        return 'propose_receipt';
    }

    public function description(): Stringable|string
    {
        return 'Prepara a proposta de REGISTRAR um ou mais recebimentos (dinheiro que o devedor pagou). Não grava: o usuário confere e confirma. '
            .'A competência (period) é obrigatória: se o usuário não disse que mês o pagamento quita, pergunte antes. Sem data do recebimento, omita date_receipt (o sistema assume hoje e avisa).';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'items' => $schema->array()->min(1)->max(ProposalArguments::MAX_ITEMS)->items($schema->object([
                'member' => $schema->string()->description('Devedor que pagou: nome ou id.')->required(),
                'value' => $schema->string()->description('Quanto entrou, em reais (300 ou 300,00).')->required(),
                'period' => $schema->string()->description('Competência (mês) que o pagamento quita: AAAA-MM.')->required(),
                'date_receipt' => $schema->string()->description('Dia em que o dinheiro entrou: dd/mm/aaaa. Não foi dito? Omita.'),
                'description' => $schema->string()->description('Observação curta.'),
            ]))->description('Os recebimentos a registrar, de um a '.ProposalArguments::MAX_ITEMS.'. Uma só confirmação vale para todos.')->required(),
        ];
    }

    protected function build(Request $request): BuiltProposal
    {
        return $this->builder->createReceipts($request);
    }
}
