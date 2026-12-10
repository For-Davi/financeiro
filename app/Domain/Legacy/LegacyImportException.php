<?php

namespace App\Domain\Legacy;

use RuntimeException;

/**
 * A importação não pôde acontecer (trava de segurança ou linhas que não cabem no schema novo).
 * Quando é lançada, nada foi gravado: a transação é desfeita.
 */
final class LegacyImportException extends RuntimeException
{
    /** @param  list<string>  $problems um item por linha problemática, só com formato e ID */
    public function __construct(string $message, public readonly array $problems = [])
    {
        parent::__construct($message);
    }
}
