<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uso da IA por chamada (base do /custo e do teto diário). `cost_usd` é lido como string
 * decimal ("0.001234"), para somar com bcmath e nunca com float.
 */
class LlmUsage extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    // Tabela no singular (convenção do Laravel seria "llm_usages").
    protected $table = 'llm_usage';

    protected $fillable = [
        'telegram_user_id',
        'model',
        'input_tokens',
        'output_tokens',
        'cost_usd',
    ];

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cost_usd' => 'decimal:6',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(TelegramUser::class, 'telegram_user_id');
    }
}
