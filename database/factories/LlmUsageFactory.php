<?php

namespace Database\Factories;

use App\Ai\Usage\UsageCost;
use App\Models\LlmUsage;
use App\Models\TelegramUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Uso fictício do Haiku 5.5, sem cache por padrão (use `withCache()` para o caso com cache). O custo vem de
 * {@see UsageCost}, o mesmo cálculo que grava o uso de verdade (tabela em `config/financeiro.php`).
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
            'cache_read_tokens' => 0,
            'cache_write_tokens' => 0,
            'cost_usd' => fn (array $attributes): string => UsageCost::of(
                (string) $attributes['model'],
                (int) $attributes['input_tokens'],
                (int) $attributes['cache_read_tokens'],
                (int) $attributes['cache_write_tokens'],
                (int) $attributes['output_tokens'],
            ),
        ];
    }

    /** Uma chamada que leu o prefixo do cache (o caso normal do agente, a partir da 2ª mensagem). */
    public function withCache(int $read = 12_000, int $write = 0): static
    {
        return $this->state(['cache_read_tokens' => $read, 'cache_write_tokens' => $write]);
    }
}
