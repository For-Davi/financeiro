<?php

namespace App\Domain\Enums;

/**
 * Ciclo de vida de uma proposta (PROJETO.md, seção 4.2). Só `Pending` pode virar outra coisa;
 * os demais são estados finais.
 */
enum PendingStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Failed = 'failed';
}
