<?php

namespace Database\Factories;

use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Devedor fictício. Nomes vêm do Faker: nunca use dados reais aqui (repositório público).
 *
 * @extends Factory<Member>
 */
class MemberFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->firstName().' '.fake()->lastName(),
            'aliases' => null,
        ];
    }

    public function withAliases(string ...$aliases): static
    {
        return $this->state(['aliases' => $aliases]);
    }

    public function archived(): static
    {
        return $this->state(['archived_at' => now()]);
    }
}
