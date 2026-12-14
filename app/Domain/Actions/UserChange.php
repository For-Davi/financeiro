<?php

namespace App\Domain\Actions;

use App\Models\User;

/**
 * O que o administrador fez numa conta do painel (F6-05): o estado antes e depois, para o `audit_logs`. Mesmo papel
 * da {@see MovementChange}, mas não passa pelo `/desfazer`: conta não se desfaz pelo bot.
 *
 * 🔒 O estado tem só nome, e-mail, papel e desativação. **Nunca** a senha, o hash dela nem o `remember_token`: de uma
 * troca de senha fica apenas a marca `password_changed`.
 */
final readonly class UserChange
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function __construct(
        public int $id,
        public ?array $before,
        public ?array $after,
    ) {}

    public static function created(User $user): self
    {
        return new self((int) $user->getKey(), null, self::snapshot($user));
    }

    /** @param  array<string, mixed>  $before  {@see self::snapshot()} tirado antes da mudança */
    public static function between(array $before, User $after, bool $passwordChanged = false): self
    {
        $state = self::snapshot($after);

        if ($passwordChanged) {
            $state['password_changed'] = true;
        }

        return new self((int) $after->getKey(), $before, $state);
    }

    /** @return array<string, mixed> */
    public static function snapshot(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            'disabled_at' => $user->disabled_at?->format('Y-m-d H:i:s'),
        ];
    }
}
