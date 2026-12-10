<?php

namespace Database\Factories;

use App\Domain\Enums\Role;
use App\Models\TelegramUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Perfil fictício. Os IDs ficam entre 1 e 9 bilhões (acima de 32 bits, como os reais, e longe
 * dos IDs pequenos que os testes usam à mão). Nunca copie IDs reais do .env para cá.
 *
 * @extends Factory<TelegramUser>
 */
class TelegramUserFactory extends Factory
{
    public function definition(): array
    {
        return [
            'telegram_id' => fake()->unique()->numberBetween(1_000_000_000, 9_000_000_000),
            'name' => fake()->firstName().' '.fake()->lastName(),
            'username' => fake()->optional(0.7)->userName(),
            'phone' => null,
            'phone_verified_at' => null,
            'role' => Role::Viewer,
            'last_seen_at' => now(),
        ];
    }

    public function admin(): static
    {
        return $this->state(['role' => Role::Admin]);
    }

    public function viewer(): static
    {
        return $this->state(['role' => Role::Viewer]);
    }
}
