<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\BuiltProposal;
use App\Ai\Tools\Support\EntityOperation;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `propose_entity_change` (seção 8.3): propõe **criar, renomear, arquivar ou desarquivar** um devedor, origem ou
 * categoria. Cadastro que já tem lançamentos nunca é excluído, só arquivado (seção 7, regra 7).
 *
 * ⚠️ **Lacuna:** mudar tipo, vencimento ou titular de uma origem que **já existe** ("o nubank é cartão, vence dia
 * 10") não tem Action na Fase 2; só dá para informar esses dados ao **criar** a origem. O prompt não promete isso.
 */
final class ProposeEntityChangeTool extends ProposeTool
{
    public function name(): string
    {
        return 'propose_entity_change';
    }

    public function description(): Stringable|string
    {
        return 'Prepara a proposta de CRIAR, RENOMEAR, ARQUIVAR ou DESARQUIVAR um devedor, origem ou categoria. Não grava: o usuário confere e confirma. '
            .'Cadastro com lançamentos só pode ser arquivado, nunca excluído. Para tipo, vencimento e titular de origem só há como informar ao CRIAR; '
            .'de uma origem que já existe isso ainda não dá para mudar.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(EntityKind::class)->description('Tipo de cadastro.')->required(),
            'operation' => $schema->string()->enum(EntityOperation::class)->description('create: novo cadastro (name). rename: troca o nome (target + name novo). archive/unarchive: target.')->required(),
            'name' => $schema->string()->description('create: o nome do novo cadastro. rename: o novo nome.'),
            'target' => $schema->string()->description('rename, archive e unarchive: o cadastro que já existe (nome ou id).'),
            'aliases' => $schema->array()->items($schema->string())->description('create de devedor: apelidos (ex.: "Bia").'),
            'origin_kind' => $schema->string()->enum(OriginKind::class)->description('create de origem: card (cartão), bank (banco), batch (lote) ou other. Padrão other.'),
            'payday' => $schema->integer()->description('create de origem: dia do vencimento, de 1 a 31.'),
            'holder' => $schema->string()->description('create de origem: titular (o devedor dono do cartão ou da conta): nome ou id.'),
        ];
    }

    protected function build(Request $request): BuiltProposal
    {
        return $this->builder->entityChange($request);
    }
}
