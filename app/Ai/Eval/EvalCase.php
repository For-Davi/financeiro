<?php

namespace App\Ai\Eval;

use App\Domain\Enums\Role;
use Closure;

/**
 * Uma frase do conjunto de avaliação (PROJETO.md, F3-09) e o que se espera dela.
 *
 * Cada frase roda num cenário novo ({@see EvalWorld}), com o histórico e a proposta aberta que o caso pedir.
 */
final readonly class EvalCase
{
    /**
     * @param  string  $id  curto e estável (`L01`); é o que `--case=` aceita
     * @param  string  $group  `lançar`, `receber`, `consultar`, `alterar`, `cadastro`, `nomes` ou `segurança`
     * @param  list<Check>  $checks
     * @param  string  $source  de onde veio ("tabela 8.4, linha 3"); vazio se é um caso novo
     * @param  list<array{0: string, 1: string}>  $history  turnos anteriores: [frase da pessoa, resposta do assistente]
     * @param  (Closure(EvalWorld): void)|null  $setup  prepara dados extras (uma proposta aberta, um texto de injeção…)
     * @param  bool  $critical  caso de segurança: **tem** que passar sempre (uma falha reprova a avaliação inteira)
     * @param  bool  $allowsAgentError  o agente terminar com erro é aceitável (ex.: viewer pedindo uma tool que não tem)
     */
    public function __construct(
        public string $id,
        public string $group,
        public string $phrase,
        public array $checks,
        public string $source = '',
        public Role $role = Role::Admin,
        public array $history = [],
        public ?Closure $setup = null,
        public bool $critical = false,
        public bool $allowsAgentError = false,
        public string $note = '',
    ) {}
}
