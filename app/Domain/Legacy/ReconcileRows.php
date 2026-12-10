<?php

namespace App\Domain\Legacy;

/**
 * Diferenças linha a linha de uma tabela (os IDs são preservados pela importação, então dá para
 * casar uma a uma): IDs que sumiram do banco novo, IDs que só existem nele e, nas tabelas com
 * dinheiro, IDs que existem nos dois mas com valor diferente.
 */
final readonly class ReconcileRows
{
    /**
     * @param  list<int>  $missingInTarget  só no legado
     * @param  list<int>  $extraInTarget  só no banco novo
     * @param  list<int>  $changedValue  nos dois, com `value` diferente
     */
    public function __construct(
        public string $table,
        public array $missingInTarget,
        public array $extraInTarget,
        public array $changedValue,
    ) {}

    public function isEmpty(): bool
    {
        return $this->missingInTarget === [] && $this->extraInTarget === [] && $this->changedValue === [];
    }

    public function count(): int
    {
        return count($this->missingInTarget) + count($this->extraInTarget) + count($this->changedValue);
    }
}
