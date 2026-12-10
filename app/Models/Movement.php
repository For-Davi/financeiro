<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Lançamento: uma linha por parcela. `value` é sempre POR PARCELA e lido como string
 * decimal ("10.00"), para uso com bcmath (nunca float). `period` (YYYY-MM) é a competência.
 */
class Movement extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'group_id',
        'value',
        'date_buy',
        'period',
        'member_id',
        'origin_id',
        'category_id',
        'description',
        'installment',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'date_buy' => 'date',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function origin(): BelongsTo
    {
        return $this->belongsTo(Origin::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
