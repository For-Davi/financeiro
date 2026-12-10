<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use Carbon\CarbonImmutable;
use Database\Factories\Concerns\FakesMoney;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Support\Str;

/**
 * Lançamento fictício: por padrão uma compra à vista (`1/1`) com seu próprio `group_id`,
 * paga no mês seguinte ao da compra. Sem `->for(...)`, cria membro, origem e categoria novos.
 *
 * Os estados `installment()` e `installments()` existem só para montar dados de teste; a regra
 * real de parcelas e arredondamento (PROJETO.md, 7.2/7.3) é da action `CreateMovements` (F2-03).
 *
 * @extends Factory<Movement>
 */
class MovementFactory extends Factory
{
    use FakesMoney;

    public function definition(): array
    {
        return [
            'group_id' => (string) Str::uuid(),
            'value' => $this->money(),
            'date_buy' => fake()->dateTimeBetween('-6 months', 'now')->format('Y-m-d'),
            // Segue a data da compra mesmo quando um teste a sobrescreve.
            'period' => fn (array $attributes): string => self::monthAfterPurchase($attributes['date_buy'] ?? null),
            'member_id' => Member::factory(),
            'origin_id' => Origin::factory(),
            'category_id' => Category::factory(),
            'description' => fake()->optional(0.5)->words(3, true),
            'installment' => '1/1',
        ];
    }

    /** Lançamento sem origem (existe no legado; o PDF antigo somava mas não listava). */
    public function withoutOrigin(): static
    {
        return $this->state(['origin_id' => null]);
    }

    public function withoutCategory(): static
    {
        return $this->state(['category_id' => null]);
    }

    /** Apagado (soft delete). */
    public function deleted(): static
    {
        return $this->state(['deleted_at' => now()]);
    }

    /**
     * Uma parcela de um grupo. `$firstPeriod` é o período da parcela 1 (`YYYY-MM`); a parcela
     * `$number` cai `$number - 1` meses depois. Sem `$groupId`, mantém o uuid sorteado.
     */
    public function installment(int $number, int $total, string $firstPeriod, ?string $groupId = null): static
    {
        $attributes = [
            'installment' => "{$number}/{$total}",
            'period' => self::monthsAfter($firstPeriod, $number - 1),
        ];

        if ($groupId !== null) {
            $attributes['group_id'] = $groupId;
        }

        return $this->state($attributes);
    }

    /**
     * Cria `$total` parcelas iguais do mesmo grupo (mesmo valor, mesma data de compra, períodos
     * consecutivos). Defina membro, origem e categoria com `->for(...)`, senão cada parcela cria os seus.
     * Para valores diferentes por parcela (arredondamento) use `installment()` em um laço.
     */
    public function installments(int $total, string $firstPeriod): static
    {
        return $this
            ->count($total)
            ->state([
                'group_id' => (string) Str::uuid(),
                'value' => $this->money(),
                'date_buy' => fake()->dateTimeBetween('-6 months', 'now')->format('Y-m-d'),
            ])
            ->sequence(fn (Sequence $sequence): array => [
                'installment' => ($sequence->index + 1)."/{$total}",
                'period' => self::monthsAfter($firstPeriod, $sequence->index),
            ]);
    }

    private static function monthAfterPurchase(mixed $dateBuy): string
    {
        $date = $dateBuy === null ? CarbonImmutable::now() : CarbonImmutable::parse($dateBuy);

        return $date->addMonthNoOverflow()->format('Y-m');
    }

    private static function monthsAfter(string $period, int $months): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $period)->addMonthsNoOverflow($months)->format('Y-m');
    }
}
