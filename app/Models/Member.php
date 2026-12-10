<?php

namespace App\Models;

use App\Models\Concerns\Archivable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Devedor: quem deve dinheiro (glossário: devedor, pessoa, membro).
 */
class Member extends Model
{
    use Archivable;
    use HasFactory;

    protected $fillable = ['name', 'aliases'];

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'archived_at' => 'datetime',
        ];
    }

    /** Cartões/contas de que este membro é titular. */
    public function origins(): HasMany
    {
        return $this->hasMany(Origin::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(Movement::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class);
    }
}
