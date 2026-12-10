<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\MovementScope;
use App\Domain\Actions\UpdateMovements;
use App\Domain\Enums\PendingType;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;

/**
 * Alterar lançamentos já gravados ({@see UpdateMovements}). Na proposta o escopo é sempre uma lista
 * de **IDs** (PROJETO.md, 4.1: o preview mostra exatamente as linhas que serão atingidas, e a
 * gravação revalida que todas ainda existem). Quem propõe resolve "as parcelas 4 a 6" em IDs antes
 * de chegar aqui.
 *
 * O `payload` guarda só os campos que o patch muda (`changes`); um campo com `null` (origem,
 * categoria, descrição) significa "limpar".
 */
final readonly class UpdateMovementsProposal implements Proposal
{
    /** @var list<int> */
    public array $ids;

    /**
     * @param  array<int>  $ids
     *
     * @throws ActionException lista vazia ou identificador inválido
     */
    public function __construct(array $ids, public MovementPatch $patch)
    {
        $this->ids = MovementScope::ids($ids)->ids;
    }

    public function type(): PendingType
    {
        return PendingType::UpdateMovements;
    }

    public function scope(): MovementScope
    {
        return MovementScope::ids($this->ids);
    }

    public function toPayload(): array
    {
        $changes = [];

        if ($this->patch->has('value')) {
            /** @var Money $value */
            $value = $this->patch->get('value');
            $changes['value'] = $value->amount();
        }

        if ($this->patch->has('date_buy')) {
            /** @var CarbonImmutable $date */
            $date = $this->patch->get('date_buy');
            $changes['date_buy'] = $date->toDateString();
        }

        if ($this->patch->has('period')) {
            /** @var Period $period */
            $period = $this->patch->get('period');
            $changes['period'] = $period->value();
        }

        foreach (['shift_months', 'member_id', 'origin_id', 'category_id', 'description'] as $field) {
            if ($this->patch->has($field)) {
                $changes[$field] = $this->patch->get($field);
            }
        }

        return ['ids' => $this->ids, 'changes' => $changes];
    }

    public static function fromPayload(array $data): self
    {
        $reader = new PayloadReader($data);
        $changes = $reader->child('changes');

        try {
            $patch = MovementPatch::none();

            if ($changes->has('value')) {
                $patch = $patch->value($changes->money('value'));
            }

            if ($changes->has('date_buy')) {
                $patch = $patch->dateBuy($changes->date('date_buy'));
            }

            if ($changes->has('period')) {
                $patch = $patch->period($changes->period('period'));
            }

            if ($changes->has('shift_months')) {
                $patch = $patch->shiftPeriod($changes->int('shift_months'));
            }

            if ($changes->has('member_id')) {
                $patch = $patch->member($changes->int('member_id'));
            }

            if ($changes->has('origin_id')) {
                $patch = $patch->origin($changes->intOrNull('origin_id'));
            }

            if ($changes->has('category_id')) {
                $patch = $patch->category($changes->intOrNull('category_id'));
            }

            if ($changes->has('description')) {
                $patch = $patch->description($changes->stringOrNull('description'));
            }

            return new self($reader->ints('ids'), $patch);
        } catch (ActionException $e) {
            throw new InvalidProposalPayload('Payload da proposta inválido: '.$e->getMessage(), previous: $e);
        }
    }
}
