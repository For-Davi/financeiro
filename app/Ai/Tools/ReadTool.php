<?php

namespace App\Ai\Tools;

use App\Domain\Actions\ActionException;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * Base das tools de **leitura** (PROJETO.md, 8.2): consultam o banco com filtros tipados e devolvem um
 * JSON em texto ao modelo. Nada de SQL livre e nada é gravado.
 *
 * ⚠️ Achado da F3-01: uma exceção dentro de uma tool vira, para o modelo, o texto "The tool call failed:
 * <mensagem da exceção>", ou seja, um detalhe interno vazaria. Por isso o `handle()` captura tudo aqui:
 *
 *  - pedido inválido ({@see ToolInputException}, {@see ActionException}, {@see InvalidArgumentException}
 *    — inclui o `ParseException` dos parsers): a mensagem, que já é em português, volta como `{"erro": …}`;
 *  - qualquer outra coisa: é reportada (log) e o modelo só recebe uma frase limpa.
 *
 * O texto vindo do banco (nomes, descrições) é **dado, não ordem** (regra 5 do prompt); {@see Support\ToolPresenter}
 * o limpa e o limita antes de sair daqui.
 */
abstract class ReadTool implements Tool
{
    /** @return array<string, mixed> o que o modelo vai ler, como JSON */
    abstract protected function run(Request $request): array;

    public function handle(Request $request): Stringable|string
    {
        try {
            $result = $this->run($request);
        } catch (ToolInputException|ActionException|InvalidArgumentException $e) {
            $result = ['erro' => $e->getMessage()];
        } catch (Throwable $e) {
            report($e);

            $result = ['erro' => 'Não consegui fazer essa consulta agora. Tente de novo em instantes.'];
        }

        return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';
    }
}
