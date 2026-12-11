<?php

namespace Tests\Feature\Ai\Eval\Concerns;

use Closure;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/**
 * Uma API da Anthropic falsa **com roteiro**: cada chamada do agente recebe o próximo passo, que é um pedido de tool ou um
 * texto final. Os argumentos de uma tool podem ser uma função, resolvida **na hora da chamada** (os ids do cenário só existem
 * dentro da transação do executor).
 */
trait FakesAnthropic
{
    /** Uso padrão de cada chamada: entrada sem cache, cache lido e saída. */
    private const USO = ['input_tokens' => 400, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 15000, 'output_tokens' => 60];

    /**
     * @param  list<array<int, mixed>>  $passos  `['text', 'resposta']` ou `['tool', 'nome', [argumentos]|fn() => [argumentos]]`;
     *                                           o último item (opcional) troca o uso daquela chamada
     */
    private function roteiro(array $passos): void
    {
        $indice = 0;

        // Um `Http::fake` novo **soma** ao anterior e vale o 1º que casar: cada roteiro começa de um cliente HTTP limpo.
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();

        Http::fake(['api.anthropic.com/*' => function (HttpRequest $request) use (&$indice, $passos) {
            $passo = $passos[$indice] ?? throw new \RuntimeException('O roteiro acabou: a IA chamou a API mais vezes do que o esperado ('.($indice + 1).').');
            $indice++;

            return Http::response($this->mensagemFalsa($passo, $indice, (string) ($request->data()['model'] ?? 'claude-haiku-5-5')));
        }]);
    }

    /** A API responde com erro (padrão 529, sobrecarregada) a toda chamada, num cliente HTTP limpo. */
    private function apiComErro(int $status = 529): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();

        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], $status)]);
    }

    /** @param  array<int, mixed>  $passo */
    private function mensagemFalsa(array $passo, int $numero, string $modelo = 'claude-haiku-5-5'): array
    {
        if ($passo[0] === 'text') {
            $uso = $passo[2] ?? self::USO;
            $conteudo = [['type' => 'text', 'text' => $passo[1]]];
            $parada = 'end_turn';
        } else {
            $uso = $passo[3] ?? self::USO;
            $entrada = $passo[2] instanceof Closure ? ($passo[2])() : ($passo[2] ?? []);

            // `[]` viraria lista vazia no JSON; a API manda objeto.
            $conteudo = [['type' => 'tool_use', 'id' => 'toolu_'.$numero, 'name' => $passo[1], 'input' => $entrada === [] ? (object) [] : $entrada]];
            $parada = 'tool_use';
        }

        return [
            'id' => 'msg_'.$numero, 'type' => 'message', 'role' => 'assistant', 'model' => $modelo,
            'content' => $conteudo, 'stop_reason' => $parada, 'stop_sequence' => null, 'usage' => $uso,
        ];
    }

    /** @return array<string, mixed> o corpo da n-ésima requisição que o SDK mandou (0 = primeira) */
    private function corpoDaRequisicao(int $indice): array
    {
        /** @var HttpRequest $requisicao */
        $requisicao = Http::recorded()->values()[$indice][0];

        return json_decode($requisicao->body(), true, flags: JSON_THROW_ON_ERROR);
    }
}
