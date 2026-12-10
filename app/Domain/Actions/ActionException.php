<?php

namespace App\Domain\Actions;

use DomainException;

/**
 * Uma regra de domínio impediu a gravação (entidade inexistente ou arquivada, lançamento que já foi
 * apagado, quantidade de parcelas fora do limite…). A mensagem está em português e pode ser
 * mostrada ao usuário do bot como está. Quando ela é lançada, **nada** foi gravado: toda Action
 * roda numa transação.
 *
 * O `ProposalValidator` (F2-04) acusa a maior parte disso na hora da proposta; as Actions repetem
 * a checagem porque a gravação acontece depois do clique e o banco pode ter mudado nesse meio
 * tempo (PROJETO.md, 4.2: "a gravação revalida tudo").
 */
final class ActionException extends DomainException {}
