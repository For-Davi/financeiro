<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Rastro imutável de tudo que foi gravado (base do /desfazer). Só tem `created_at`:
 * uma linha de auditoria nunca é editada. O autor é um só: `telegram_user_id` (bot) ou
 * `user_id` (painel, F6-05); o banco recusa linha com os dois ou com nenhum.
 */
class AuditLog extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'telegram_user_id',
        'user_id',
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

    /** Autor, quando a gravação veio do bot. */
    public function telegramUser(): BelongsTo
    {
        return $this->belongsTo(TelegramUser::class, 'telegram_user_id');
    }

    /** Autor, quando a gravação veio do painel. */
    public function panelUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function pendingAction(): BelongsTo
    {
        return $this->belongsTo(PendingAction::class);
    }
}
