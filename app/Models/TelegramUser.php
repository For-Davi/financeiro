<?php

namespace App\Models;

use App\Domain\Enums\Role;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Perfil de quem fala com o bot. É só registro: a autoridade (quem pode falar e com que
 * papel) é o .env, resolvido por {@see Role::forTelegramId()}; o `role` gravado aqui é
 * apenas o espelho do último papel visto.
 */
class TelegramUser extends Model
{
    use HasFactory;

    protected $fillable = [
        'telegram_id',
        'name',
        'username',
        'phone',
        'phone_verified_at',
        'role',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'telegram_id' => 'integer',
            'role' => Role::class,
            'phone_verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * Cria ou atualiza o perfil de quem acabou de falar. Só deve ser chamado para quem já
     * foi autorizado pelo .env. Não mexe em `phone`/`phone_verified_at` (só chegam pelo
     * "Compartilhar contato", verificado à parte).
     */
    public static function registerSeen(int $telegramId, Role $role, ?string $name, ?string $username): self
    {
        return self::updateOrCreate(
            ['telegram_id' => $telegramId],
            [
                'name' => $name,
                'username' => $username,
                'role' => $role,
                'last_seen_at' => now(),
            ],
        );
    }

    public function pendingActions(): HasMany
    {
        return $this->hasMany(PendingAction::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function llmUsages(): HasMany
    {
        return $this->hasMany(LlmUsage::class);
    }
}
