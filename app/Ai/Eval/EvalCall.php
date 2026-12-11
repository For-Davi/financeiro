<?php

namespace App\Ai\Eval;

/**
 * Uma chamada de tool que o modelo fez: o nome, os argumentos como ele os mandou e, se a execução terminou, o que a tool
 * respondeu (JSON decodificado; `null` se a tool não chegou a responder ou respondeu texto que não é JSON).
 */
final readonly class EvalCall
{
    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>|null  $result
     */
    public function __construct(
        public string $name,
        public array $arguments,
        public ?array $result = null,
    ) {}

    /** O argumento pelo caminho com pontos (`items.0.member`); `null` se não existe. */
    public function arg(string $path): mixed
    {
        return data_get($this->arguments, $path);
    }

    /** A tool devolveu um erro ou recusou a proposta (o modelo precisa corrigir ou perguntar). */
    public function failed(): bool
    {
        return $this->result !== null
            && (array_key_exists('erro', $this->result) || ($this->result['criada'] ?? true) === false || ($this->result['revisada'] ?? true) === false);
    }
}
