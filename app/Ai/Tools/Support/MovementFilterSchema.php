<?php

namespace App\Ai\Tools\Support;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * Os parâmetros de filtro que `query_movements` e `aggregate` repartem (seção 8.2). Nenhum é obrigatório e
 * todos se combinam com **E**. {@see ToolArguments::movementFilter()} lê estes mesmos nomes.
 *
 * As descrições valem como instrução ao modelo; ficam curtas porque as definições das tools entram no
 * prefixo cacheado de **toda** mensagem.
 */
final class MovementFilterSchema
{
    /** @return array<string, Type> */
    public static function fields(JsonSchema $schema): array
    {
        return [
            'member' => $schema->string()->description('Devedor: nome ou id.'),
            'origin' => $schema->string()->description('Origem (cartão, banco, lote): nome ou id.'),
            'category' => $schema->string()->description('Categoria: nome ou id.'),
            'period_from' => $schema->string()->description('Competência (mês de pagamento) inicial, inclusive: AAAA-MM.'),
            'period_to' => $schema->string()->description('Competência final, inclusive: AAAA-MM.'),
            'date_buy_from' => $schema->string()->description('Data da compra inicial, inclusive: dd/mm/aaaa.'),
            'date_buy_to' => $schema->string()->description('Data da compra final, inclusive: dd/mm/aaaa.'),
            'min_value' => $schema->string()->description('Valor mínimo POR PARCELA, ex.: 10,50.'),
            'max_value' => $schema->string()->description('Valor máximo POR PARCELA.'),
            'text' => $schema->string()->description('Trecho da descrição do lançamento.'),
            'installment_group' => $schema->string()->description('Id (uuid) do grupo de parcelas, como devolvido por list_installments.'),
        ];
    }
}
