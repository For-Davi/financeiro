<?php

namespace App\Models;

use App\Ai\Usage\RecordLlmUsage;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uso da IA, **uma linha por chamada à API** (base do /custo e do teto diário; gravada pelo
 * {@see RecordLlmUsage}). `cost_usd` é lido como string decimal ("0.001234"), para somar com
 * bcmath e nunca com float.
 *
 * As quatro colunas de tokens **não se sobrepõem** (cada uma tem a sua tarifa): `input_tokens` é só a entrada sem
 * cache, `cache_read_tokens` o que veio do cache, `cache_write_tokens` o que foi gravado nele e `output_tokens` a
 * saída (com o pensamento). A entrada total é `inputTokensTotal()`.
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
        'cache_read_tokens',
        'cache_write_tokens',
        'cost_usd',
    ];

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
            'cost_usd' => 'decimal:6',
        ];
    }

    /** Toda a entrada da chamada: a sem cache, a lida do cache e a gravada nele. */
    public function inputTokensTotal(): int
    {
        return $this->input_tokens + $this->cache_read_tokens + $this->cache_write_tokens;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(TelegramUser::class, 'telegram_user_id');
    }
}
