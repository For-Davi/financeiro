<?php

namespace App\Domain\Services;

/**
 * Uma entidade que bateu com o nome digitado. É a "linha" que a tool `find_entities` devolve ao
 * modelo (id, nome, score) e que o fluxo de confirmação mostra em botões.
 */
final readonly class NameCandidate
{
    /**
     * @param  int  $score  100 = igual; 90 = mesmas palavras; 70 = começo de palavra; 60 = erro de digitação
     * @param  string|null  $alias  o apelido que casou, quando o casamento veio dele e não do nome
     */
    public function __construct(
        public int $id,
        public string $name,
        public int $score,
        public ?string $alias = null,
        public bool $archived = false,
    ) {}
}
