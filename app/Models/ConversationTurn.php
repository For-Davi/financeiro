<?php

namespace App\Models;

use App\Ai\Memory\ConversationMemory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um turno da conversa com o agente: o que a pessoa escreveu e o que o bot respondeu (F3-07). Só texto da conversa;
 * nada de resultado de tool nem de bloco de contexto. Quem grava e lê é {@see ConversationMemory}.
 */
class ConversationTurn extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'telegram_user_id',
        'chat_id',
        'user_text',
        'assistant_text',
    ];

    protected function casts(): array
    {
        return [
            'chat_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(TelegramUser::class, 'telegram_user_id');
    }
}
