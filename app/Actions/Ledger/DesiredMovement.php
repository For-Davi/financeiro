<?php

namespace App\Actions\Ledger;

use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;

/**
 * Como o administrador quer que o lançamento fique depois de editar (o formulário inteiro). O {@see ManageMovements}
 * compara com a parcela que ele abriu e só manda para a ação de domínio o que **mudou**: assim, numa edição de várias
 * parcelas, o valor ou a data que ele não tocou não é espalhado por todas elas.
 */
final readonly class DesiredMovement
{
    public ?string $description;

    public function __construct(
        public Money $value,
        public CarbonImmutable $dateBuy,
        public Period $period,
        public int $memberId,
        public ?int $originId = null,
        public ?int $categoryId = null,
        ?string $description = null,
    ) {
        $text = $description === null ? '' : trim($description);
        $this->description = $text === '' ? null : $text;
    }
}
