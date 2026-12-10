<?php

namespace Database\Factories;

use App\Models\LlmUsage;
use App\Models\TelegramUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Uso fictício do Haiku 5.5. O custo segue a tabela da seção 15 do PROJETO.md
 * (US$ 0,10 por milhão de tokens de entrada e US$ 0,50 por milhão de saída), em bcmath.
 *
 * @extends Factory<LlmUsage>
 */
class LlmUsageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'telegram_user_id' => TelegramUser::factory(),
            'model' => 'claude-haiku-5-5',
            'input_tokens' => fake()->numberBetween(1_000, 6_000),
            'output_tokens' => fake()->numberBetween(100, 600),
            'cost_usd' => fn (array $attributes): string => bcdiv(
                bcadd(
                    bcmul((string) $attributes['input_tokens'], '0.10', 6),
                    bcmul((string) $attributes['output_tokens'], '0.50', 6),
                    6,
                ),
                '1000000',
                6,
            ),
        ];
    }
}
