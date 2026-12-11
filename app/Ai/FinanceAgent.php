<?php

namespace App\Ai;

use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Attributes\CacheToolDefinitions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * O agente do Financeiro (PROJETO.md, 4.3 e 8.1): prompt de sistema + as tools do papel de quem escreveu,
 * sobre o `laravel/ai`. O modelo vem de `config/ai.php` (`FINANCEIRO_AI_MODEL`, Haiku 5.5 por padrão).
 *
 * As instruções chegam prontas de {@see Context\AgentContextBuilder::build()}; o que muda a cada mensagem
 * (data, pendências) **não** está nelas e vai no `prompt()` (ver {@see Context\AgentContext}), para o
 * prefixo cacheado — tools e instruções — continuar igual entre as mensagens. As tools vêm de
 * {@see ToolRegistry::forMessage()}, que decide **por papel** quais o agente recebe (viewer não recebe as de escrita).
 *
 * Memória: o histórico recente da pessoa neste chat ({@see Memory\ConversationMemory::window()}) entra como `messages()`,
 * **depois** do prefixo cacheado e antes do prompt atual. É só a frase da pessoa e a resposta que ela recebeu: sem o bloco
 * automático e sem resultado de tool. O agente **não** usa o armazenamento do SDK (`RemembersConversations`), que guardaria
 * o prompt inteiro a cada turno.
 *
 * Cache de prompt: os dois atributos abaixo mandam `cache_control` no fim das instruções e na última tool.
 * ⚠️ Os limites daqui (`maxSteps`, `maxTokens`) existem porque o padrão do SDK é 64.000 tokens por resposta.
 */
#[CacheInstructions]
#[CacheToolDefinitions]
final class FinanceAgent implements Agent, Conversational, HasTools
{
    use Promptable;

    /**
     * @param  list<Tool>  $tools  as do papel da mensagem ({@see MessageTools::$tools}); sem elas o agente só conversa
     * @param  list<Message>  $history  os turnos recentes da conversa, do mais antigo ao mais novo; vazio = conversa nova
     * @param  int|null  $billedTo  `telegram_users.id` de quem pediu: é a quem o uso da API é atribuído em `llm_usage`
     *                              ({@see Usage\RecordLlmUsage}); sem ele, o uso não é gravado
     */
    public function __construct(
        private readonly string $instructions,
        private readonly array $tools = [],
        private readonly array $history = [],
        private readonly ?int $billedTo = null,
    ) {}

    /** A quem o gasto deste agente é atribuído (F3-08). */
    public function billedTo(): ?int
    {
        return $this->billedTo;
    }

    public function instructions(): Stringable|string
    {
        return $this->instructions;
    }

    /** @return list<Tool> */
    public function tools(): iterable
    {
        return $this->tools;
    }

    /** @return list<Message> */
    public function messages(): iterable
    {
        return $this->history;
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
