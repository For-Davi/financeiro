<?php

namespace App\Domain\Services;

use App\Domain\Enums\AuditSubject;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\UndoOperation;
use Illuminate\Database\Eloquent\Model;

/**
 * Uma linha que o `/desfazer` vai reverter. `before`/`after` são o estado que a ação original
 * encontrou e o que ela deixou (como estão no `audit_logs`); `current` é a linha **agora** no banco
 * (`null` se não existe mais, o que já é um conflito).
 */
final readonly class UndoStep
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function __construct(
        public AuditSubject $subject,
        public int $id,
        public UndoOperation $operation,
        public ?array $before,
        public ?array $after,
        public ?Model $current,
    ) {}

    /** O tipo da entidade, quando a linha é um devedor, uma origem ou uma categoria. */
    public function entityKind(): ?EntityKind
    {
        return EntityKind::tryFrom($this->subject->value);
    }
}
