<?php

namespace App\Ai\Tools;

/**
 * Base das tools de **leitura** (PROJETO.md, 8.2): consultam o banco com filtros tipados e devolvem um
 * JSON em texto ao modelo. Nada de SQL livre e nada é gravado. O tratamento de erro é o de {@see AgentTool}.
 */
abstract class ReadTool extends AgentTool
{
    protected function unexpectedFailure(): string
    {
        return 'Não consegui fazer essa consulta agora. Tente de novo em instantes.';
    }
}
