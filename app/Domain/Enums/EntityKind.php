<?php

namespace App\Domain\Enums;

use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use Illuminate\Database\Eloquent\Model;

/**
 * Os três tipos de entidade que o usuário cita pelo nome (glossário, seção 3): devedor, origem e
 * categoria. Os valores são os do parâmetro `kind` da tool `find_entities` (seção 8.2).
 */
enum EntityKind: string
{
    case Member = 'member';
    case Origin = 'origin';
    case Category = 'category';

    /** @return class-string<Model> */
    public function modelClass(): string
    {
        return match ($this) {
            self::Member => Member::class,
            self::Origin => Origin::class,
            self::Category => Category::class,
        };
    }

    /** Só devedores têm apelidos (`members.aliases`). */
    public function hasAliases(): bool
    {
        return $this === self::Member;
    }
}
