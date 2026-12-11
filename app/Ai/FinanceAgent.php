<?php

namespace App\Ai;

use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Attributes\CacheToolDefinitions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * O agente do Financeiro (PROJETO.md, 4.3 e 8.1): prompt de sistema + (nas próximas tarefas) as tools,
 * sobre o `laravel/ai`. O modelo vem de `config/ai.php` (`FINANCEIRO_AI_MODEL`, Haiku 5.5 por padrão).
 *
 * As instruções chegam prontas de {@see Context\AgentContextBuilder::build()}; o que muda a cada mensagem
 * (data, pendências) **não** está nelas e vai no `prompt()` (ver {@see Context\AgentContext}), para o
 * prefixo cacheado — tools e instruções — continuar igual entre as mensagens.
 *
 * Cache de prompt: os dois atributos abaixo mandam `cache_control` no fim das instruções e na última tool.
 * ⚠️ Os limites daqui (`maxSteps`, `maxTokens`) existem porque o padrão do SDK é 64.000 tokens por resposta.
 */
#[CacheInstructions]
#[CacheToolDefinitions]
final class FinanceAgent implements Agent
{
    use Promptable;

    public function __construct(
        private readonly string $instructions,
    ) {}

    public function instructions(): Stringable|string
    {
        return $this->instructions;
    }

    /** Quantas idas e vindas de tool por mensagem (seção 8.1: cerca de 6). */
    public function maxSteps(): int
    {
        return max(1, (int) config('financeiro.ai.max_steps'));
    }

    /** Teto de tokens de cada resposta do modelo. */
    public function maxTokens(): int
    {
        return max(256, (int) config('financeiro.ai.max_tokens'));
    }
}
