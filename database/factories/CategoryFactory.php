<?php

namespace Database\Factories;

use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Category> */
class CategoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            // Sem unicidade no banco: repetir o nome é permitido (como no legado).
            'name' => fake()->randomElement([
                'Mercado', 'Saúde', 'Transporte', 'Lazer', 'Educação', 'Casa', 'Vestuário', 'Farmácia',
            ]),
        ];
    }

    public function archived(): static
    {
        return $this->state(['archived_at' => now()]);
    }
}
