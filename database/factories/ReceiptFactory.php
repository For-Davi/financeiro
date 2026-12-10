<?php

namespace Database\Factories;

use App\Models\Member;
use App\Models\Receipt;
use Database\Factories\Concerns\FakesMoney;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Receipt> */
class ReceiptFactory extends Factory
{
    use FakesMoney;

    public function definition(): array
    {
        return [
            'value' => $this->money(),
            'period' => fake()->dateTimeBetween('-3 months', '+6 months')->format('Y-m'),
            'date_receipt' => fake()->dateTimeBetween('-3 months', 'now')->format('Y-m-d'),
            'member_id' => Member::factory(),
            'description' => fake()->optional(0.3)->words(2, true),
        ];
    }

    /** Apagado (soft delete). */
    public function deleted(): static
    {
        return $this->state(['deleted_at' => now()]);
    }
}
