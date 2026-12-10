<?php

namespace App\Domain\Actions;

use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;

/**
 * Um recebimento a registrar: o devedor pagou `value`, que quita a competência `period`
 * (PROJETO.md, 6.3). É o que a {@see CreateReceipt} grava em `receipts`. O devedor já vem resolvido
 * em ID (o payload da pendência é assim, seção 6.4).
 *
 * Só carrega os dados; quem confere valor e devedor é a Action. A competência é sempre informada:
 * "recebimento sem período → pergunta a competência" (seção 7, regra 4) é do agente, antes daqui.
 */
final readonly class NewReceipt
{
    public ?string $description;

    /**
     * @param  Money  $value  quanto entrou (o recebimento não tem parcelas)
     * @param  Period  $period  competência (mês) que o pagamento quita
     * @param  CarbonImmutable  $dateReceipt  dia em que o dinheiro entrou (se o usuário omitiu, é "hoje, assumido": decisão de quem monta)
     */
    public function __construct(
        public Money $value,
        public Period $period,
        public CarbonImmutable $dateReceipt,
        public int $memberId,
        ?string $description = null,
    ) {
        $text = $description === null ? '' : trim($description);
        $this->description = $text === '' ? null : $text;
    }
}
