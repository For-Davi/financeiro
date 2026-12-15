<?php

namespace App\Actions\Ledger;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementScope;
use App\Domain\Actions\MovementSelector;
use App\Models\Movement;

/**
 * Até onde uma edição ou exclusão do painel chega (PROJETO.md, seção 7, regra 6): só a parcela escolhida, ela e as
 * seguintes ou a compra inteira. É o que o administrador escolhe na tela; a {@see MovementScope} é o que a ação de domínio
 * entende (o bot também escolhe IDs específicos e intervalos "de N a M"; o painel oferece estes três).
 */
enum Reach: string
{
    case Only = 'so_esta';
    case FromHere = 'daqui';
    case Group = 'grupo';

    /** Mais de uma linha pode ser atingida (o período passa a ser deslocado em meses, não fixado). */
    public function isMany(): bool
    {
        return $this !== self::Only;
    }

    /** @throws ActionException lançamento sem grupo (os antigos do legado) ou sem número de parcela */
    public function scopeFor(Movement $anchor): MovementScope
    {
        if ($this === self::Only) {
            return MovementScope::only((int) $anchor->getKey());
        }

        if ($anchor->group_id === null) {
            throw new ActionException('Esse lançamento não tem as outras parcelas agrupadas; só dá para mexer nele sozinho.');
        }

        if ($this === self::Group) {
            return MovementScope::group($anchor->group_id);
        }

        $number = MovementSelector::installmentNumber($anchor->installment);

        if ($number === null) {
            throw new ActionException('Esse lançamento não tem número de parcela; escolha só ele ou a compra inteira.');
        }

        return MovementScope::installments($anchor->group_id, $number);
    }
}
