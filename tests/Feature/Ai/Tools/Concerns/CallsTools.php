<?php

namespace Tests\Feature\Ai\Tools\Concerns;

use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/** Apoio dos testes das tools: chama a tool como o SDK chamaria (`handle(Request)`) e lê o JSON que o modelo leria. */
trait CallsTools
{
    /**
     * @param  class-string<Tool>  $classe
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    protected function chamar(string $classe, array $argumentos = []): array
    {
        $saida = (string) app($classe)->handle(new Request($argumentos));

        $json = json_decode($saida, true);

        $this->assertIsArray($json, "a tool devolveu algo que não é JSON: {$saida}");

        return $json;
    }
}
