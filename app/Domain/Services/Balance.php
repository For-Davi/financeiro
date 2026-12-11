<?php

namespace App\Domain\Services;

use App\Domain\Support\Period;

/**
 * Resultado do {@see BalanceService}: o recorte pedido, os totais e as quebras.
 *
 *  - `byPeriod`: mês a mês (do mais antigo ao mais novo); um mês só com recebimento também aparece.
 *  - `byOrigin`: só lançamentos, pelo vencimento da origem (1–31), "sem vencimento" e "sem origem" no fim.
 *  - `byMember`: só quando o saldo é de **todos** os devedores (`memberId` nulo); com um devedor fica vazio.
 */
final readonly class Balance
{
    /**
     * @param  list<BalanceGroup>  $byPeriod
     * @param  list<OriginBalance>  $byOrigin
     * @param  list<BalanceGroup>  $byMember
     */
    public function __construct(
        public ?int $memberId,
        public ?Period $from,
        public ?Period $to,
        public BalanceTotals $totals,
        public array $byPeriod,
        public array $byOrigin,
        public array $byMember,
    ) {}
}
