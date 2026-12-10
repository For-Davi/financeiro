<?php

namespace Database\Factories;

use App\Domain\Enums\PendingStatus;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Proposta fictícia, pendente e válida por 30 minutos. O `payload` fica vazio de propósito:
 * o formato de cada tipo de proposta só é definido na F2-05. Quem precisar de um payload
 * específico passa `->state(['payload' => [...]])`.
 *
 * @extends Factory<PendingAction>
 */
class PendingActionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'telegram_user_id' => TelegramUser::factory(),
            // Em chat privado, o chat_id é o próprio ID de quem fala.
            'chat_id' => fn (array $attributes): int => (int) TelegramUser::query()
                ->whereKey($attributes['telegram_user_id'])
                ->value('telegram_id'),
            'message_id' => null,
            'type' => 'create_movements',
            'payload' => [],
            'status' => PendingStatus::Pending,
            'expires_at' => now()->addMinutes(30),
            'executed_at' => null,
            'result' => null,
        ];
    }

    public function confirmed(): static
    {
        return $this->state([
            'status' => PendingStatus::Confirmed,
            'executed_at' => now(),
            'result' => [],
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(['status' => PendingStatus::Cancelled]);
    }

    public function expired(): static
    {
        return $this->state([
            'status' => PendingStatus::Expired,
            'expires_at' => now()->subMinute(),
        ]);
    }

    public function failed(): static
    {
        return $this->state([
            'status' => PendingStatus::Failed,
            'executed_at' => now(),
            'result' => ['error' => 'falha fictícia de teste'],
        ]);
    }
}
