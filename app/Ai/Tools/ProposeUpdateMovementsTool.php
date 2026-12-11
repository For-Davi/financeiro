<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\BuiltProposal;
use App\Ai\Tools\Support\ProposalSchema;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `propose_update_movements` (seção 8.3): propõe **alterar** lançamentos que já existem. O escopo (ids, ou um
 * grupo, ou parcelas de um grupo) é resolvido em ids na hora de propor, para a tabela mostrar exatamente as
 * linhas atingidas. Campo que não vem não muda; para **tirar** origem, categoria ou descrição, é `clear`.
 */
final class ProposeUpdateMovementsTool extends ProposeTool
{
    public function name(): string
    {
        return 'propose_update_movements';
    }

    public function description(): Stringable|string
    {
        return 'Prepara a proposta de ALTERAR lançamentos que já existem (valor, datas, competência, devedor, origem, categoria, descrição). '
            .'Não grava: o usuário confere e confirma. Ache os ids antes com query_movements ou list_installments. '
            .'Só entra o que mudar; para tirar origem, categoria ou descrição use clear.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ProposalSchema::movementScope($schema) + [
            'value' => $schema->string()->description('Novo valor POR PARCELA (vale para todas as linhas atingidas).'),
            'date_buy' => $schema->string()->description('Nova data da compra: dd/mm/aaaa.'),
            'period' => $schema->string()->description('Nova competência AAAA-MM, só para UM lançamento. Para vários, use shift_months.'),
            'shift_months' => $schema->integer()->description('Adianta (positivo) ou antecipa (negativo) a competência em meses, mantendo o intervalo entre as parcelas.'),
            'member' => $schema->string()->description('Novo devedor: nome ou id.'),
            'origin' => $schema->string()->description('Nova origem: nome ou id.'),
            'category' => $schema->string()->description('Nova categoria: nome ou id.'),
            'description' => $schema->string()->description('Nova descrição.'),
            'clear' => ProposalSchema::clear($schema, 'Campos a TIRAR do lançamento (ficam vazios).', ['origin', 'category', 'description']),
        ];
    }

    protected function build(Request $request): BuiltProposal
    {
        return $this->builder->updateMovements($request);
    }
}
