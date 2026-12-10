<?php

namespace Database\Factories;

use App\Models\AuditLog;
use App\Models\TelegramUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Linha de auditoria fictícia de uma criação de lançamento (`before` nulo, `after` preenchido).
 *
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    public function definition(): array
    {
        return [
            'telegram_user_id' => TelegramUser::factory(),
            'pending_action_id' => null,
            'action' => 'create',
            'subject_type' => 'movement',
            'subject_id' => fake()->numberBetween(1, 100_000),
            'group_id' => null,
            'before' => null,
            'after' => ['value' => '10.00', 'period' => '2027-01'],
        ];
    }
}
