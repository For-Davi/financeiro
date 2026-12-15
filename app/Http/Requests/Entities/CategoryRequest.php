<?php

namespace App\Http\Requests\Entities;

use App\Domain\Actions\NewEntity;

/** Categoria: só o nome. */
class CategoryRequest extends EntityRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return $this->nameRules();
    }

    public function toEntity(): NewEntity
    {
        return NewEntity::category($this->validated('name'));
    }
}
