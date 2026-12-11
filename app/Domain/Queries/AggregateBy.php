<?php

namespace App\Domain\Queries;

use App\Domain\Enums\EntityKind;

/**
 * Por que campo agrupar na tool `aggregate` (seção 8.2). Os valores são os do parâmetro `group_by`.
 * `Payday` agrupa pelo **vencimento da origem** (dia do mês): vários cartões que vencem no mesmo dia
 * viram uma linha só.
 */
enum AggregateBy: string
{
    case Member = 'member';
    case Origin = 'origin';
    case Category = 'category';
    case Period = 'period';
    case Payday = 'payday';

    /** A coluna de `movements` pela qual o banco agrupa (o vencimento é resolvido depois, pela origem). */
    public function column(): string
    {
        return match ($this) {
            self::Member => 'member_id',
            self::Origin, self::Payday => 'origin_id',
            self::Category => 'category_id',
            self::Period => 'period',
        };
    }

    /** O cadastro cujo nome rotula cada linha; `null` quando o grupo não é um cadastro. */
    public function entity(): ?EntityKind
    {
        return match ($this) {
            self::Member => EntityKind::Member,
            self::Origin => EntityKind::Origin,
            self::Category => EntityKind::Category,
            self::Period, self::Payday => null,
        };
    }
}
