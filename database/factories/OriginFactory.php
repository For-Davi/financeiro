<?php

namespace Database\Factories;

use App\Domain\Enums\OriginKind;
use App\Models\Origin;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Origem fictícia (padrão: cartão sem titular). Para definir o titular use `->for($member)`.
 *
 * @extends Factory<Origin>
 */
class OriginFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Cartão '.fake()->randomElement(['Azul', 'Verde', 'Roxo', 'Dourado']),
            'kind' => OriginKind::Card,
            'payday' => fake()->numberBetween(1, 31),
            'member_id' => null,
        ];
    }

    public function bank(): static
    {
        return $this->state([
            'name' => 'Banco '.fake()->randomElement(['Alfa', 'Beta', 'Gama']),
            'kind' => OriginKind::Bank,
        ]);
    }

    /** Lote: não tem vencimento. */
    public function batch(): static
    {
        return $this->state([
            'name' => 'Lote '.fake()->numberBetween(1, 99),
            'kind' => OriginKind::Batch,
            'payday' => null,
        ]);
    }

    public function archived(): static
    {
        return $this->state(['archived_at' => now()]);
    }
}
