<?php

namespace App\Models;

use App\Domain\Enums\OriginKind;
use App\Models\Concerns\Archivable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Origem de um lançamento: cartão, banco ou lote.
 * `payday` é o dia do mês (1–31) do vencimento; `member` é o titular.
 */
class Origin extends Model
{
    use Archivable;
    use HasFactory;

    protected $fillable = ['name', 'kind', 'payday', 'member_id'];

    protected function casts(): array
    {
        return [
            'kind' => OriginKind::class,
            'payday' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    /** Titular do cartão/conta. */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(Movement::class);
    }
}
