<?php

namespace App\Domain\Services;

use App\Domain\Enums\NameResolutionStatus;

/**
 * Resposta do {@see NameResolver}: `exact` (1 candidato), `candidates` (1 ou mais, do mais ao menos
 * parecido) ou `none` (nenhum). Ver {@see NameResolutionStatus} para o que cada um pede do fluxo.
 */
final readonly class NameResolution
{
    /** @param  list<NameCandidate>  $candidates */
    private function __construct(
        public NameResolutionStatus $status,
        public array $candidates,
    ) {}

    public static function ofExact(NameCandidate $candidate): self
    {
        return new self(NameResolutionStatus::Exact, [$candidate]);
    }

    /** @param  list<NameCandidate>  $candidates */
    public static function ofCandidates(array $candidates): self
    {
        return new self(NameResolutionStatus::Candidates, $candidates);
    }

    public static function ofNone(): self
    {
        return new self(NameResolutionStatus::None, []);
    }

    public function isExact(): bool
    {
        return $this->status === NameResolutionStatus::Exact;
    }

    public function isNone(): bool
    {
        return $this->status === NameResolutionStatus::None;
    }

    /** A entidade resolvida, só quando o resultado é `exact`. */
    public function entity(): ?NameCandidate
    {
        return $this->isExact() ? $this->candidates[0] : null;
    }
}
