<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\BuiltProposal;
use App\Ai\Tools\Support\ProposalArguments;
use App\Domain\Enums\AmountMode;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `propose_movements` (seção 8.3): propõe **lançar** uma ou mais compras, cada uma à vista ou em parcelas. As
 * parcelas, o arredondamento (a última absorve os centavos) e as competências são do `CreateMovements`; a tool só
 * diz o valor, o modo (por parcela × total), a quantidade e a primeira competência.
 */
final class ProposeMovementsTool extends ProposeTool
{
    public function name(): string
    {
        return 'propose_movements';
    }

    public function description(): Stringable|string
    {
        return 'Prepara a proposta de LANÇAR uma ou mais compras de devedores (à vista ou parceladas). Não grava: o usuário confere '
            .'a tabela e confirma com um botão. Devedor, origem e categoria por nome ou id. "3x de 100" é value_mode per_installment; '
            .'"300 em 3x" é total. Sem data da compra, omita date_buy (o sistema assume hoje e avisa).';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'items' => $schema->array()->min(1)->max(ProposalArguments::MAX_ITEMS)->items($schema->object([
                'value' => $schema->string()->description('Valor em reais como o usuário disse (100 ou 100,50). É o de cada parcela ou o total, conforme value_mode.')->required(),
                'value_mode' => $schema->string()->enum(AmountMode::class)->description('per_installment: o valor é o de CADA parcela ("3x de 100"). total: é o da compra inteira ("300 em 3x"). Obrigatório se quantity > 1.'),
                'quantity' => $schema->integer()->description('Número de parcelas (padrão 1, à vista).'),
                'first_period' => $schema->string()->description('Competência (mês de pagamento) da primeira parcela: AAAA-MM. A pessoa não disse? Não pergunte: assuma o mês seguinte ao da data da compra e avise na resposta que assumiu.')->required(),
                'date_buy' => $schema->string()->description('Data da compra: dd/mm/aaaa. Não foi dita? Omita.'),
                'member' => $schema->string()->description('Devedor: nome ou id.')->required(),
                'origin' => $schema->string()->description('Origem (cartão, banco, lote): nome ou id.'),
                'category' => $schema->string()->description('Categoria: nome ou id.'),
                'description' => $schema->string()->description('Descrição curta da compra.'),
            ]))->description('As compras a lançar, de uma a '.ProposalArguments::MAX_ITEMS.'. Uma só confirmação vale para todas.')->required(),
        ];
    }

    protected function build(Request $request): BuiltProposal
    {
        return $this->builder->createMovements($request);
    }
}
