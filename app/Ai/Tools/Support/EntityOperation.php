<?php

namespace App\Ai\Tools\Support;

/**
 * O que `propose_entity_change` faz com um cadastro. Os quatro tipos de proposta de cadastro que a Fase 2
 * entregou (criar, renomear, arquivar, desarquivar). **Não há** "alterar tipo, vencimento ou titular de uma
 * origem que já existe": falta a Action (registrado como lacuna na F3-04).
 */
enum EntityOperation: string
{
    case Create = 'create';
    case Rename = 'rename';
    case Archive = 'archive';
    case Unarchive = 'unarchive';
}
