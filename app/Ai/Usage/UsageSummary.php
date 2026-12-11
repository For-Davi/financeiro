<?php

namespace App\Ai\Usage;

use Carbon\CarbonImmutable;

/**
 * Tudo o que o bot sabe sobre o gasto com IA num instante (`/custo`, PROJETO.md F4-03), montado pelo {@see UsageReport}
 * a partir de `llm_usage`. É uma **estimativa**: o custo vem da tabela `financeiro.ai.pricing`, não da cobrança da Anthropic.
 *
 * As contas derivadas (quanto falta do teto, a projeção do mês, quantos tokens ainda cabem) ficam aqui, em bcmath, para o
 * texto do Telegram só formatar.
 */
final readonly class UsageSummary
{
    /**
     * @param  string  $limitUsd  o teto de hoje em US$ com 6 casas (`0.000000` = IA desligada de propósito)
     * @param  string  $spentTodayUsd  o gasto de hoje segundo o {@see DailyBudget}, o mesmo número que trava o bot
     * @param  list<UsageDay>  $days  os últimos 7 dias, do mais recente (hoje) ao mais antigo
     * @param  list<UsageGroup>  $byModel  o mês por modelo, do mais caro ao mais barato
     * @param  list<UsageGroup>  $byUser  o mês por pessoa, do mais caro ao mais barato
     * @param  array{input: string, output: string, cache_read: string, cache_write: string}  $rates  tarifas do modelo configurado, US$ por milhão de tokens
     */
    public function __construct(
        public CarbonImmutable $now,
        public string $model,
        public bool $modelHasRates,
        public array $rates,
        public string $limitUsd,
        public string $spentTodayUsd,
        public UsageTotals $today,
        public UsageTotals $month,
        public UsageTotals $last7Days,
        public array $days,
        public ?UsageDay $priciestDay,
        public array $byModel,
        public array $byUser,
    ) {}

    /** O teto é zero: a IA está desligada de propósito. */
    public function isOff(): bool
    {
        return bccomp($this->limitUsd, '0', 6) === 0;
    }

    /** Já gastou o teto de hoje? Mesma regra do {@see DailyBudget::exceeded()}: chegar exatamente nele conta como estourar. */
    public function exceeded(): bool
    {
        return bccomp($this->spentTodayUsd, $this->limitUsd, 6) >= 0;
    }

    /** O que falta do teto de hoje, em US$ com 6 casas (nunca negativo). */
    public function remainingUsd(): string
    {
        $left = bcsub($this->limitUsd, $this->spentTodayUsd, 6);

        return bccomp($left, '0', 6) > 0 ? $left : '0.000000';
    }

    /** Quanto do teto já foi (em %, 1 casa, arredondado meio para cima, pode passar de 100), ou `null` se o teto é zero. */
    public function percentUsed(): ?string
    {
        if ($this->isOff()) {
            return null;
        }

        // O `bcadd` corta nas casas pedidas: somar 0,05 antes de cortar na 1ª casa arredonda para cima.
        return bcadd(bcdiv(bcmul($this->spentTodayUsd, '100', 6), $this->limitUsd, 3), '0.05', 1);
    }

    /** Quantos segundos faltam para a virada do dia (meia-noite no fuso do app). */
    public function secondsToMidnight(): int
    {
        return $this->now->startOfDay()->addDay()->getTimestamp() - $this->now->getTimestamp();
    }

    /** O gasto médio por dia do mês, contando o dia de hoje inteiro (US$, 6 casas). */
    public function averagePerDay(): string
    {
        return bcdiv($this->month->costUsd, (string) $this->now->day, 6);
    }

    /** Se o resto do mês for igual à média até agora: o gasto do mês inteiro (US$, 6 casas). */
    public function projectedMonth(): string
    {
        return bcmul($this->averagePerDay(), (string) $this->now->daysInMonth, 6);
    }

    /**
     * Quantos tokens do **teto de hoje** ainda cabem, em cada faixa **sozinha** (não somam: é quanto caberia se só houvesse
     * aquela faixa). `null` na faixa sem tarifa (zero).
     *
     * @return array{input: ?int, cache_read: ?int, output: ?int}
     */
    public function headroomTokens(): array
    {
        $left = $this->remainingUsd();
        $tokens = fn (string $rate): ?int => bccomp($rate, '0', 9) <= 0 ? null : (int) bcdiv(bcmul($left, '1000000', 6), $rate, 0);

        return [
            'input' => $tokens($this->rates['input']),
            'cache_read' => $tokens($this->rates['cache_read']),
            'output' => $tokens($this->rates['output']),
        ];
    }

    /**
     * Quantas chamadas ainda cabem no teto de hoje **se o custo for o médio por chamada dos últimos 7 dias**, ou `null` sem
     * histórico (nenhuma chamada nos 7 dias) ou com chamada de custo zero.
     */
    public function callsLeftAtRecentPace(): ?int
    {
        $average = $this->last7Days->averageCostPerCall();

        if ($average === null || bccomp($average, '0', 6) <= 0) {
            return null;
        }

        return (int) bcdiv($this->remainingUsd(), $average, 0);
    }

    /** Quantos tokens isso dá, pela média de tokens por chamada dos últimos 7 dias, ou `null` sem a conta acima. */
    public function tokensLeftAtRecentPace(): ?int
    {
        $calls = $this->callsLeftAtRecentPace();
        $perCall = $this->last7Days->averageTokensPerCall();

        return $calls === null || $perCall === null ? null : $calls * $perCall;
    }
}
