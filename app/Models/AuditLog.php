<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Rastro imutável de tudo que foi gravado (base do /desfazer). Só tem `created_at`:
 * uma linha de auditoria nunca é editada.
 */
class AuditLog extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'telegram_user_id',
        'pending_action_id',
        'action',
        'subject_type',
        'subject_id',
        'group_id',
        'before',
        'after',
    ];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'before' => 'array',
            'after' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(TelegramUser::class, 'telegram_user_id');
    }

    public function pendingAction(): BelongsTo
    {
        return $this->belongsTo(PendingAction::class);
    }
}
