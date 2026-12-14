<?php

namespace App\Domain\Enums;

use App\Domain\Actions\EntityChange;
use App\Domain\Actions\MovementChange;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Actions\UserChange;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * O que uma linha de `audit_logs` registra (coluna `subject_type`; o ID vai em `subject_id`).
 * `member`, `origin` e `category` são os valores de {@see EntityKind}. O `/desfazer` (F2-09) usa
 * {@see self::modelClass()} para achar a linha a reverter. `user` são as contas do painel (F6-05), que o bot nunca
 * reverte e que só o administrador vê no histórico.
 */
enum AuditSubject: string
{
    case Movement = 'movement';
    case Receipt = 'receipt';
    case Member = 'member';
    case Origin = 'origin';
    case Category = 'category';
    case User = 'user';

    public static function forChange(MovementChange|ReceiptChange|EntityChange|UserChange $change): self
    {
        return match (true) {
            $change instanceof MovementChange => self::Movement,
            $change instanceof ReceiptChange => self::Receipt,
            $change instanceof UserChange => self::User,
            default => self::from($change->kind->value),
        };
    }

    /** Lançamentos e recebimentos são apagados por `deleted_at`; entidades nunca são excluídas. */
    public function usesSoftDeletes(): bool
    {
        return $this === self::Movement || $this === self::Receipt;
    }

    /** O estado de domínio da linha, no mesmo formato que as Actions gravam no `before`/`after`. */
    public function snapshot(Model $model): array
    {
        return match ($this) {
            self::Movement => MovementChange::snapshot($model),
            self::Receipt => ReceiptChange::snapshot($model),
            self::User => UserChange::snapshot($model),
            default => EntityChange::snapshot($model),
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
            self::User => User::class,
        };
    }
}
