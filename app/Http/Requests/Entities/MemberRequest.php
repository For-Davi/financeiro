<?php

namespace App\Http\Requests\Entities;

use App\Domain\Actions\EntityNameGuard;
use App\Domain\Actions\NewEntity;

/** Devedor: nome e apelidos, um por linha (apelido nunca tem quebra de linha, então nada se parte ao regravar). */
class MemberRequest extends EntityRequest
{
    public const MAX_ALIASES = 50;

    protected function prepareForValidation(): void
    {
        $aliases = $this->input('aliases');

        if (is_string($aliases)) {
            $lines = array_map(EntityNameGuard::clean(...), preg_split('/\R/u', $aliases) ?: []);

            $this->merge(['aliases' => array_values(array_filter($lines, fn (string $line): bool => $line !== ''))]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            ...$this->nameRules(),
            'aliases' => ['present', 'nullable', 'array', 'max:'.self::MAX_ALIASES],
            'aliases.*' => ['string', 'max:'.EntityNameGuard::MAX_LENGTH],
        ];
    }

    public function toEntity(): NewEntity
    {
        return NewEntity::member($this->validated('name'), array_values($this->validated('aliases') ?? []));
    }
}
