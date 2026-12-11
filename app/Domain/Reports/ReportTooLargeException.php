<?php

namespace App\Domain\Reports;

use RuntimeException;

/** O recorte tem linhas demais para virar um PDF sem estourar a memória. A mensagem é em português e pode ir ao usuário. */
final class ReportTooLargeException extends RuntimeException
{
    public static function for(int $rows, int $max): self
    {
        return new self(sprintf(
            'Esse relatório teria %s linhas e o máximo é %s. Filtre por um devedor ou por um intervalo menor de competências.',
            number_format($rows, 0, ',', '.'),
            number_format($max, 0, ',', '.'),
        ));
    }
}
