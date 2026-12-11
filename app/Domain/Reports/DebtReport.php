<?php

namespace App\Domain\Reports;

use App\Domain\Services\BalanceTotals;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;

/**
 * O "Relatório de Dívidas": por devedor e, dentro dele, por competência, com lançamentos, recebimentos e saldo.
 * Só dados (dinheiro em `Money`, bcmath): quem desenha é a view do PDF; o CSV da F4-02 lê daqui também.
 */
final readonly class DebtReport
{
    public const TITLE = 'Relatório de Dívidas';

    /** @param  list<MemberStatement>  $members  pelo nome (sem acento e caixa), "sem devedor" por último */
    public function __construct(
        public CarbonImmutable $generatedAt,
        public ?Period $from,
        public ?Period $to,
        public ?string $memberName,
        public array $members,
        public BalanceTotals $totals,
    ) {}

    /** As competências do recorte em português: "01/2027 a 12/2027", "a partir de 01/2027", "até 12/2027" ou "todas". */
    public function periodLabel(): string
    {
        return match (true) {
            $this->from !== null && $this->to !== null => $this->from->equals($this->to) ? $this->from->label() : $this->from->label().' a '.$this->to->label(),
            $this->from !== null => 'a partir de '.$this->from->label(),
            $this->to !== null => 'até '.$this->to->label(),
            default => 'todas',
        };
    }

    /** Nenhum lançamento nem recebimento no recorte. */
    public function isEmpty(): bool
    {
        return $this->totals->isEmpty();
    }
}
