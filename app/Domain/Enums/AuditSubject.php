<?php

namespace App\Domain\Enums;

use App\Domain\Actions\EntityChange;
use App\Domain\Actions\MovementChange;
use App\Domain\Actions\ReceiptChange;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Illuminate\Database\Eloquent\Model;

/**
 * O que uma linha de `audit_logs` registra (coluna `subject_type`; o ID vai em `subject_id`).
 * Os três últimos valores são os de {@see EntityKind}. O `/desfazer` (F2-09) usa
 * {@see self::modelClass()} para achar a linha a reverter.
 */
enum AuditSubject: string
{
    case Movement = 'movement';
    case Receipt = 'receipt';
    case Member = 'member';
    case Origin = 'origin';
    case Category = 'category';

    public static function forChange(MovementChange|ReceiptChange|EntityChange $change): self
    {
        return match (true) {
            $change instanceof MovementChange => self::Movement,
            $change instanceof ReceiptChange => self::Receipt,
            default => self::from($change->kind->value),
        };
    }

    /** @return class-string<Model> */
    public function modelClass(): string
    {
        return match ($this) {
            self::Movement => Movement::class,
            self::Receipt => Receipt::class,
            self::Member => Member::class,
            self::Origin => Origin::class,
            self::Category => Category::class,
        };
    }
}
