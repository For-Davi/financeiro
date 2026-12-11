<?php

namespace App\Ai\Context;

/**
 * O que o agente recebe a cada mensagem, em duas partes de propósito (PROJETO.md, 8.1 e cache de prompt):
 *
 *  - `system`: o prompt de sistema (regras, glossário, catálogo). **Só muda quando um cadastro muda**,
 *    então a Anthropic o reaproveita do cache entre uma mensagem e outra.
 *  - `volatile`: o que muda a cada mensagem (data e hora, papel, propostas pendentes). Vai na mensagem do
 *    usuário, depois do trecho cacheado, e por isso não custa o cache.
 *
 * Os rótulos abaixo são os mesmos que `prompts/system.md` cita; um teste confere que continuam iguais.
 */
final readonly class AgentContext
{
    /** Título do bloco automático (regra 6 do prompt de sistema). */
    public const AUTOMATIC_HEADER = 'CONTEXTO AUTOMÁTICO';

    /** Marca onde começa o texto que a pessoa escreveu. */
    public const USER_MARK = 'MENSAGEM DO USUÁRIO';

    public function __construct(
        public string $system,
        public string $volatile,
    ) {}

    /** O texto que vai em `$agente->prompt(...)`: contexto automático e, depois, a mensagem da pessoa. */
    public function prompt(string $userText): string
    {
        return sprintf("%s\n\n[%s]\n%s", $this->volatile, self::USER_MARK, $userText);
    }
}
