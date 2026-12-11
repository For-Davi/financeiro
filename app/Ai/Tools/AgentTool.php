<?php

namespace App\Ai\Tools;

use App\Domain\Actions\ActionException;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * O que toda tool do agente tem em comum: devolver um JSON em texto ao modelo e **nunca deixar uma exceção
 * subir**. As de leitura ({@see ReadTool}) e as de proposta ({@see WriteTool}) herdam daqui.
 *
 * ⚠️ Achado da F3-01: uma exceção dentro de uma tool vira, para o modelo, o texto "The tool call failed:
 * <mensagem da exceção>", ou seja, um detalhe interno vazaria. Por isso o `handle()` captura tudo aqui:
 *
 *  - pedido inválido ({@see ToolInputException}, {@see ActionException}, {@see InvalidArgumentException}
 *    — inclui o `ParseException` dos parsers): a mensagem, que já é em português, volta como `{"erro": …}`;
 *  - qualquer outra coisa: é reportada (log) e o modelo só recebe {@see self::unexpectedFailure()}.
 *
 * O texto vindo do banco (nomes, descrições) é **dado, não ordem** (regra 5 do prompt); {@see Support\ToolPresenter}
 * o limpa e o limita antes de sair daqui.
 */
abstract class AgentTool implements Tool
{
    /**
     * O nome que o modelo chama, em snake_case (seção 8.2 e 8.3). O SDK usaria o nome da classe se faltasse, e o
     * prompt de sistema cita estes nomes: por isso toda tool é obrigada a declarar o seu.
     */
    abstract public function name(): string;

    /** @return array<string, mixed> o que o modelo vai ler, como JSON */
    abstract protected function run(Request $request): array;

    /** A frase que o modelo recebe quando algo inesperado quebra (o detalhe vai só para o log). */
    abstract protected function unexpectedFailure(): string;

    public function handle(Request $request): Stringable|string
    {
        try {
            $result = $this->run($request);
        } catch (ToolInputException|ActionException|InvalidArgumentException $e) {
            $result = ['erro' => $e->getMessage()];
        } catch (Throwable $e) {
            report($e);

            $result = ['erro' => $this->unexpectedFailure()];
        }

        return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';
    }
}
