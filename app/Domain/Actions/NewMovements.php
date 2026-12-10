<?php

namespace App\Domain\Actions;

use App\Domain\Enums\AmountMode;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;

/**
 * Uma compra a lançar: à vista ou em `quantity` parcelas (PROJETO.md, 7.2 e 7.3). É o que a
 * {@see CreateMovements} grava como uma série de linhas de `movements`, todas com o mesmo
 * `group_id`. Entidades já vêm resolvidas em IDs (o payload da pendência é assim, seção 6.4).
 *
 * Só carrega os dados e calcula valores; quem confere limites e entidades é a Action.
 */
final readonly class NewMovements
{
    public const MIN_QUANTITY = 1;

    /** Acima de {@see self::WARN_QUANTITY} o `ProposalValidator` (F2-04) só alerta; aqui é o teto. */
    public const MAX_QUANTITY = 1000;

    public const WARN_QUANTITY = 60;

    public ?string $description;

    /**
     * @param  Money  $amount  por parcela ou total, conforme `$mode`
     * @param  Period  $firstPeriod  competência da parcela 1; a parcela *i* cai *i − 1* meses depois
     * @param  CarbonImmutable  $dateBuy  data da compra (se o usuário omitiu, é "hoje, assumido": decisão de quem monta)
     */
    public function __construct(
        public Money $amount,
        public AmountMode $mode,
        public int $quantity,
        public Period $firstPeriod,
        public CarbonImmutable $dateBuy,
        public int $memberId,
        public ?int $originId = null,
        public ?int $categoryId = null,
        ?string $description = null,
    ) {
        $text = $description === null ? '' : trim($description);
        $this->description = $text === '' ? null : $text;
    }

    /**
     * O valor de cada parcela, na ordem (`movements.value` é POR PARCELA). Em modo `Total`, divide
     * arredondando para baixo ao centavo e a última parcela absorve a diferença.
     *
     * @return list<Money>
     */
    public function installmentValues(): array
    {
        return match ($this->mode) {
            AmountMode::PerInstallment => array_fill(0, $this->quantity, $this->amount),
            AmountMode::Total => $this->amount->splitEvenly($this->quantity),
        };
    }

    /** A soma das parcelas (o preview mostra "por parcela" e "total"). */
    public function total(): Money
    {
        return array_reduce(
            $this->installmentValues(),
            fn (Money $sum, Money $value): Money => $sum->add($value),
            Money::zero(),
        );
    }
}
