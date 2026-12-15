<?php

namespace App\Actions\Ledger;

use RuntimeException;

/**
 * A gravação do painel passou nos erros, mas o `ProposalValidator` achou alertas (PROJETO.md, 7.1): nada foi gravado e
 * a tela mostra os avisos. Quem decide é o administrador, que confirma mandando a `signature` de volta.
 */
final class AlertsNeedConfirmation extends RuntimeException
{
    /** @param  list<string>  $messages os alertas, em português */
    public function __construct(public readonly array $messages, public readonly string $signature)
    {
        parent::__construct(implode("\n", $messages));
    }
}
