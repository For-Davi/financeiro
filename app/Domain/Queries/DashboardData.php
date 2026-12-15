<?php

namespace App\Domain\Queries;

use App\Domain\Services\BalanceGroup;
use App\Domain\Services\BalanceTotals;
use App\Domain\Support\Money;

/**
 * O que o dashboard mostra de um recorte (F6-08), ainda em {@see Money}: os totais e as cinco
 * quebras. Quando o recorte tem origem ou categoria, os recebimentos vêm zerados (recebimento não tem nenhuma das duas)
 * e quem exibe é que esconde recebido e saldo.
 */
final readonly class DashboardData
{
    /**
     * @param  list<BalanceGroup>  $byPeriod  `key` = competência `AAAA-MM`, da mais antiga à mais nova
     * @param  list<BalanceGroup>  $byYear  `key` = ano, do mais antigo ao mais novo
     * @param  list<BalanceGroup>  $byMember  `key` = id (nulo = sem devedor, por último), do maior saldo ao menor
     * @param  list<AggregateRow>  $byOrigin  da maior soma à menor, "sem origem" por último
     * @param  list<AggregateRow>  $byCategory  da maior soma à menor, "sem categoria" por último
     */
    public function __construct(
        public BalanceTotals $totals,
        public array $byPeriod,
        public array $byYear,
        public array $byMember,
        public array $byOrigin,
        public array $byCategory,
    ) {}
}
