<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Recebimento: dinheiro que o devedor pagou. `period` (YYYY-MM) é a competência que
 * o pagamento quita; `date_receipt`, o dia em que o dinheiro entrou.
 */
class Receipt extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = ['value', 'period', 'date_receipt', 'member_id', 'description'];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'date_receipt' => 'date',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
