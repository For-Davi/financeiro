<?php

namespace App\Ai\Tools\Support;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * Pedaços de schema que as tools de proposta repartem. As descrições valem como instrução ao modelo e ficam
 * curtas porque as definições das tools entram no prefixo cacheado de **toda** mensagem (ver
 * {@see MovementFilterSchema}).
 */
final class ProposalSchema
{
    /** Escopo de lançamentos que `propose_update_movements` e `propose_delete_movements` atingem. */
    public static function movementScope(JsonSchema $schema): array
    {
        return [
            'ids' => $schema->array()->items($schema->integer())
                ->description('Ids dos lançamentos atingidos (os que query_movements e list_installments devolvem). Nunca invente ids.'),
            'group_id' => $schema->string()
                ->description('Em vez de ids: o id (uuid) do grupo de parcelas. Sozinho atinge todas as parcelas ativas do grupo.'),
            'from_installment' => $schema->integer()
                ->description('Com group_id: primeira parcela atingida (sem to_installment, vai até a última).'),
            'to_installment' => $schema->integer()
                ->description('Com group_id: última parcela atingida.'),
        ];
    }

    /** `clear`: campos que o pedido quer **tirar** (em vez de trocar). */
    public static function clear(JsonSchema $schema, string $description, array $allowed): Type
    {
        return $schema->array()->items($schema->string()->enum($allowed))->description($description);
    }
}
