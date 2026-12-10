<?php

namespace App\Domain\Services;

use App\Domain\Enums\IssueCode;

/**
 * A resposta do {@see ProposalValidator}: os problemas encontrados, separados em **erros** (a
 * proposta não pode seguir) e **alertas** (segue, e o preview os mostra para o usuário decidir).
 * Sem nenhum erro, {@see self::isValid()} é `true`, mesmo com alertas.
 */
final readonly class ValidationResult
{
    /** @param  list<ProposalIssue>  $issues erros e alertas, na ordem em que foram encontrados */
    private function __construct(public array $issues) {}

    /** @param  list<ProposalIssue>  $issues */
    public static function of(array $issues): self
    {
        return new self($issues);
    }

    /** @return list<ProposalIssue> */
    public function errors(): array
    {
        return array_values(array_filter($this->issues, fn (ProposalIssue $i): bool => $i->isError()));
    }

    /** @return list<ProposalIssue> */
    public function warnings(): array
    {
        return array_values(array_filter($this->issues, fn (ProposalIssue $i): bool => ! $i->isError()));
    }

    /** Pode virar pendência: não há nenhum erro (alertas não contam). */
    public function isValid(): bool
    {
        return $this->errors() === [];
    }

    public function hasWarnings(): bool
    {
        return $this->warnings() !== [];
    }

    /** Há algum problema (erro ou alerta) com esse código? */
    public function has(IssueCode $code): bool
    {
        foreach ($this->issues as $issue) {
            if ($issue->code === $code) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> os textos dos erros, prontos para mostrar */
    public function errorMessages(): array
    {
        return array_map(fn (ProposalIssue $i): string => $i->text(), $this->errors());
    }

    /** @return list<string> os textos dos alertas, prontos para mostrar */
    public function warningMessages(): array
    {
        return array_map(fn (ProposalIssue $i): string => $i->text(), $this->warnings());
    }
}
