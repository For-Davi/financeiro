<?php

namespace App\Domain\Legacy;

/** O que o {@see LegacyRegrouper} fez (ou faria, no dry-run). Só contagens e IDs. */
final readonly class LegacyRegroupResult
{
    /**
     * @param  int  $purchases  compras reagrupadas
     * @param  int  $installments  parcelas dentro dessas compras
     * @param  int  $incompletePurchases  compras reagrupadas em que falta alguma das N parcelas
     * @param  list<int>  $aloneIds  parcelas sem nenhuma outra que combine: continuam avulsas
     * @param  list<int>  $ambiguousIds  compras idênticas que não dá para separar: continuam avulsas
     */
    public function __construct(
        public int $purchases,
        public int $installments,
        public int $incompletePurchases,
        public array $aloneIds,
        public array $ambiguousIds,
        public bool $dryRun,
    ) {}

    /** Parcelas `i/N` (N > 1) sem grupo que foram examinadas. */
    public function candidates(): int
    {
        return $this->installments + count($this->aloneIds) + count($this->ambiguousIds);
    }
}
