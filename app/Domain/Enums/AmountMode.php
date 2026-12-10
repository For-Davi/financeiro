<?php

namespace App\Domain\Enums;

/**
 * O que o valor informado significa numa compra parcelada (PROJETO.md, 7.3). `movements.value` é
 * sempre POR PARCELA, então o modo diz como chegar lá:
 *
 *  - PerInstallment: "3x de 100": cada parcela vale 100.
 *  - Total: "300 em 3x" / "total 300": divide, arredondando para baixo ao centavo; a última
 *    parcela absorve a diferença.
 *
 * Numa compra à vista (1 parcela) os dois modos dão o mesmo resultado. Se a frase do usuário for
 * ambígua, quem pergunta é o agente de IA, antes de chegar aqui.
 */
enum AmountMode: string
{
    case PerInstallment = 'per_installment';
    case Total = 'total';
}
