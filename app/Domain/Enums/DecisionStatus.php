<?php

namespace App\Domain\Enums;

use App\Domain\Services\DecisionResult;

/**
 * Como terminou um clique em ✅ ou ❌ ({@see DecisionResult}). Só os dois
 * primeiros mudaram alguma coisa agora; os demais são recusas, e o handler responde ao callback
 * conforme o caso (clique repetido, proposta velha, alguém que não é o autor…).
 */
enum DecisionStatus: string
{
    /** Este clique confirmou e gravou. */
    case Confirmed = 'confirmed';

    /** Este clique cancelou. */
    case Cancelled = 'cancelled';

    /** Este clique tentou gravar e uma regra de domínio recusou: nada foi gravado e a proposta virou `failed`. */
    case Refused = 'refused';

    /** Já estava confirmada, cancelada ou falha (clique duplo, botão antigo). Nada foi feito. */
    case AlreadyHandled = 'already_handled';

    /** O prazo acabou antes do clique. Nada foi feito. */
    case Expired = 'expired';

    /** Quem clicou não é o autor da proposta, ou não é admin. Nada foi feito. */
    case Forbidden = 'forbidden';

    /** Não existe proposta com esse identificador. */
    case NotFound = 'not_found';
}
