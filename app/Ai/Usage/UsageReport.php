<?php

namespace App\Ai\Usage;

use App\Models\LlmUsage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * Monta o {@see UsageSummary} do `/custo` (PROJETO.md, F4-03) a partir de `llm_usage`: só **lê**, nunca grava, e usa
 * poucas consultas agrupadas (uma por dia, uma por modelo e uma por pessoa), não uma por número mostrado.
 *
 * Os dias contam no fuso do app (o `created_at` é gravado nele; o MySQL não converte nada), a mesma régua do
 * {@see DailyBudget}. O gasto de hoje que decide "falta quanto" vem do próprio `DailyBudget::spent()`, para o `/custo` e a
 * trava do bot nunca discordarem.
 */
final class UsageReport
{
    public function __construct(private readonly DailyBudget $budget) {}

    public function summary(?CarbonImmutable $now = null): UsageSummary
    {
        $now ??= CarbonImmutable::now();

        $today = $now->startOfDay();
        $monthStart = $now->startOfMonth();
        $weekStart = $today->subDays(6);
        $from = $monthStart->lessThan($weekStart) ? $monthStart : $weekStart;
        $to = $today->addDay();

        $perDay = $this->perDay($from, $to);

        $days = [];
        $last7Days = UsageTotals::empty();

        for ($i = 0; $i < 7; $i++) {
            $date = $today->subDays($i);
            $totals = $perDay[$date->format('Y-m-d')] ?? UsageTotals::empty();

            $days[] = new UsageDay($date, $totals);
            $last7Days = $last7Days->plus($totals);
        }

        $month = UsageTotals::empty();
        $priciest = null;

        // `perDay` vem em ordem de data: no empate, vale o dia mais antigo.
        foreach ($perDay as $key => $totals) {
            $date = CarbonImmutable::createFromFormat('Y-m-d', $key, $now->getTimezone())->startOfDay();

            if ($date->lessThan($monthStart)) {
                continue;
            }

            $month = $month->plus($totals);

            if ($priciest === null || bccomp($totals->costUsd, $priciest->totals->costUsd, 6) > 0) {
                $priciest = new UsageDay($date, $totals);
            }
        }

        $model = (string) config('financeiro.ai.model');

        return new UsageSummary(
            now: $now,
            model: $model,
            modelHasRates: UsageCost::hasRatesFor($model),
            rates: UsageCost::ratesFor($model),
            limitUsd: $this->budget->limit(),
            spentTodayUsd: $this->budget->spent(),
            today: $perDay[$today->format('Y-m-d')] ?? UsageTotals::empty(),
            month: $month,
            last7Days: $last7Days,
            days: $days,
            priciestDay: $priciest,
            byModel: $this->byModel($monthStart, $to),
            byUser: $this->byUser($monthStart, $to),
        );
    }

    /**
     * A soma de cada dia que teve chamada, por data (`Y-m-d`), da mais antiga para a mais nova.
     *
     * @return array<string, UsageTotals>
     */
    private function perDay(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->between($from, $to)
            ->selectRaw('DATE(created_at) as day, '.self::SUMS)
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        $days = [];

        foreach ($rows as $row) {
            $days[(string) $row->day] = $this->totals($row);
        }

        return $days;
    }

    /** @return list<UsageGroup> */
    private function byModel(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->between($from, $to)
            ->selectRaw('model as label, '.self::SUMS)
            ->groupBy('model')
            ->orderByDesc('cost')
            ->orderBy('label')
            ->get();

        return $rows->map(fn (object $row): UsageGroup => new UsageGroup((string) $row->label, $this->totals($row), UsageCost::hasRatesFor((string) $row->label)))->all();
    }

    /** @return list<UsageGroup> */
    private function byUser(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->between($from, $to)
            ->leftJoin('telegram_users', 'telegram_users.id', '=', 'llm_usage.telegram_user_id')
            ->selectRaw('llm_usage.telegram_user_id as user_id, MAX(telegram_users.name) as label, '.self::SUMS_QUALIFIED)
            ->groupBy('llm_usage.telegram_user_id')
            ->orderByDesc('cost')
            ->orderBy('user_id')
            ->get();

        return $rows->map(function (object $row): UsageGroup {
            $name = trim((string) $row->label);

            return new UsageGroup($name !== '' ? $name : 'Usuário '.$row->user_id, $this->totals($row));
        })->all();
    }

    private const SUMS = 'COUNT(*) as calls, COALESCE(SUM(cost_usd), 0) as cost, COALESCE(SUM(input_tokens), 0) as input, '
        .'COALESCE(SUM(cache_read_tokens), 0) as cache_read, COALESCE(SUM(cache_write_tokens), 0) as cache_write, '
        .'COALESCE(SUM(output_tokens), 0) as output, MAX(created_at) as last_at';

    private const SUMS_QUALIFIED = 'COUNT(*) as calls, COALESCE(SUM(llm_usage.cost_usd), 0) as cost, COALESCE(SUM(llm_usage.input_tokens), 0) as input, '
        .'COALESCE(SUM(llm_usage.cache_read_tokens), 0) as cache_read, COALESCE(SUM(llm_usage.cache_write_tokens), 0) as cache_write, '
        .'COALESCE(SUM(llm_usage.output_tokens), 0) as output, MAX(llm_usage.created_at) as last_at';

    /** As linhas de `from` (inclusive) até `to` (exclusive), como consulta crua (sem casts do model). */
    private function between(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return LlmUsage::query()
            ->toBase()
            ->where('llm_usage.created_at', '>=', $from)
            ->where('llm_usage.created_at', '<', $to);
    }

    private function totals(object $row): UsageTotals
    {
        return new UsageTotals(
            calls: (int) $row->calls,
            costUsd: bcadd((string) $row->cost, '0', 6),
            inputTokens: (int) $row->input,
            cacheReadTokens: (int) $row->cache_read,
            cacheWriteTokens: (int) $row->cache_write,
            outputTokens: (int) $row->output,
            lastAt: $row->last_at === null ? null : CarbonImmutable::parse((string) $row->last_at),
        );
    }
}
