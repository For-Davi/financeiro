<?php

namespace App\Domain\Enums;

/**
 * Resultado de resolver um nome digitado (seção 7, regra 5):
 *
 *  - Exact: uma única entidade bate exatamente (ignorando acento e caixa): pode seguir.
 *  - Candidates: várias batem exatamente (nome ambíguo, "escolha") ou nenhuma bate exatamente mas
 *    há parecidas ("você quis dizer…?"): o usuário decide, por botões.
 *  - None: nada parecido: o fluxo oferece criar a entidade na mesma confirmação.
 */
enum NameResolutionStatus: string
{
    case Exact = 'exact';
    case Candidates = 'candidates';
    case None = 'none';
}
