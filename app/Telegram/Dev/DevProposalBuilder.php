<?php

namespace App\Telegram\Dev;

use App\Domain\Actions\NewMovements;
use App\Domain\Actions\NewReceipt;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\EntityKind;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Support\MoneyParser;
use App\Domain\Support\ParseException;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;

/**
 * Argumentos dos comandos de desenvolvimento → proposta. Faz o papel que, na Fase 3, é do agente de IA
 * (entender o pedido e entregar valores já estruturados), só que com uma sintaxe fixa. A proposta sai
 * igual à que o agente produziria e segue o mesmo caminho: validação, pendência, preview, botões.
 *
 * A data é sempre **hoje** (a data da compra ou do recebimento). Aqui não se cria entidade nem se
 * escolhe categoria: é só o bastante para exercitar o fluxo no Telegram.
 */
final class DevProposalBuilder
{
    public function __construct(private readonly DevEntityResolver $entities) {}

    /**
     * `VALOR DEVEDOR ORIGEM COMPETÊNCIA [Nx] [total]`: valor por parcela, a menos que venha `total`.
     *
     * @param  list<string>  $args
     *
     * @throws DevCommandException
     * @throws ParseException
     */
    public function lancar(array $args): CreateMovementsProposal
    {
        if (count($args) < 4) {
            throw new DevCommandException('Faltam dados: preciso de valor, devedor, origem e competência.');
        }

        [$value, $member, $origin, $period] = $args;
        $quantity = 1;
        $mode = AmountMode::PerInstallment;

        foreach (array_slice($args, 4) as $extra) {
            if (preg_match('/^(\d{1,6})x$/i', $extra, $match) === 1) {
                $quantity = (int) $match[1];
            } elseif (mb_strtolower($extra) === 'total') {
                $mode = AmountMode::Total;
            } else {
                throw new DevCommandException(sprintf(
                    'Não entendi "%s". Depois da competência só valem parcelas (3x) e a palavra total.',
                    ParseException::excerpt($extra),
                ));
            }
        }

        return new CreateMovementsProposal(new NewMovements(
            amount: MoneyParser::parse($value),
            mode: $mode,
            quantity: $quantity,
            firstPeriod: Period::parse($period),
            dateBuy: CarbonImmutable::today(),
            memberId: $this->entities->id(EntityKind::Member, $member),
            originId: $this->entities->id(EntityKind::Origin, $origin),
        ));
    }

    /**
     * `VALOR DEVEDOR COMPETÊNCIA`.
     *
     * @param  list<string>  $args
     *
     * @throws DevCommandException
     * @throws ParseException
     */
    public function receber(array $args): CreateReceiptsProposal
    {
        if (count($args) !== 3) {
            throw new DevCommandException('Preciso de exatamente três dados: valor, devedor e competência.');
        }

        [$value, $member, $period] = $args;

        return new CreateReceiptsProposal(new NewReceipt(
            value: MoneyParser::parse($value),
            period: Period::parse($period),
            dateReceipt: CarbonImmutable::today(),
            memberId: $this->entities->id(EntityKind::Member, $member),
        ));
    }
}
