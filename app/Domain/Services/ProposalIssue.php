<?php

namespace App\Domain\Services;

use App\Domain\Enums\IssueCode;

/**
 * Um erro ou alerta do {@see ProposalValidator}. `message` está em português e pode ser mostrado
 * como está; `item` (1, 2, …) diz a qual item de uma proposta com vários itens ele se refere, e é
 * `null` quando a proposta tem um item só ou o problema é da proposta inteira.
 */
final readonly class ProposalIssue
{
    public function __construct(
        public IssueCode $code,
        public string $message,
        public ?int $item = null,
    ) {}

    public function isError(): bool
    {
        return $this->code->isError();
    }

    /** A mensagem para mostrar: com o prefixo "Item 2: " quando há mais de um item. */
    public function text(): string
    {
        return $this->item === null ? $this->message : "Item {$this->item}: {$this->message}";
    }
}
