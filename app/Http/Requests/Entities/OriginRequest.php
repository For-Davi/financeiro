<?php

namespace App\Http\Requests\Entities;

use App\Domain\Actions\CreateEntity;
use App\Domain\Actions\NewEntity;
use App\Domain\Enums\OriginKind;
use App\Models\Member;
use Illuminate\Validation\Rule;

/** Origem: nome, tipo e, se houver, dia de vencimento e titular. */
class OriginRequest extends EntityRequest
{
    /** A lista de titulares não aceita item vazio: "sem titular" chega como `none`. */
    public const NO_HOLDER = 'none';

    protected function prepareForValidation(): void
    {
        if ($this->input('member_id') === self::NO_HOLDER) {
            $this->merge(['member_id' => null]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            ...$this->nameRules(),
            'kind' => ['required', Rule::enum(OriginKind::class)],
            'payday' => ['present', 'nullable', 'integer', 'between:'.CreateEntity::MIN_PAYDAY.','.CreateEntity::MAX_PAYDAY],
            'member_id' => ['present', 'nullable', 'integer', Rule::exists(Member::class, 'id')],
        ];
    }

    public function toEntity(): NewEntity
    {
        $payday = $this->validated('payday');
        $holder = $this->validated('member_id');

        return NewEntity::origin(
            $this->validated('name'),
            OriginKind::from($this->validated('kind')),
            $payday === null ? null : (int) $payday,
            $holder === null ? null : (int) $holder,
        );
    }
}
