<?php

namespace App\Ai\Tools\Support;

use App\Ai\Tools\ToolInputException;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\NewMovements;
use App\Domain\Actions\NewReceipt;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RenameEntityProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use Laravel\Ai\Tools\Request;

/**
 * `revise_proposal`: a proposta que espera o clique + **só o que mudou** → a proposta corrigida.
 *
 * Em vez de pedir ao modelo que reescreva a proposta inteira (caro e cheio de chance de erro, principalmente
 * em lote), a proposta atual vira de volta os **mesmos argumentos** da `propose_*` do tipo dela, as mudanças são
 * postas por cima e tudo passa pelo {@see ProposalArguments}: o que se valida ao corrigir é exatamente o que
 * se valida ao propor, e o `PendingActionService::revise` ainda revalida. O **tipo nunca muda** (para isso, o
 * usuário cancela e faz outro pedido).
 *
 * Campo que não existe no tipo da proposta é erro, com a lista dos que existem; "tirar" (origem, categoria,
 * descrição, vencimento, titular) é `clear`. Em propostas de vários itens, `item` escolhe qual (sem ele, a
 * mudança vale para todos).
 */
final class RevisionBuilder
{
    /** Tudo o que `revise_proposal` aceita como mudança (o schema da tool lista estes campos). */
    public const FIELDS = [
        'value', 'value_mode', 'quantity', 'first_period', 'date_buy', 'date_receipt', 'period', 'shift_months',
        'member', 'origin', 'category', 'description', 'name', 'aliases', 'origin_kind', 'payday', 'holder', 'ids',
    ];

    /** Campos que `clear` aceita (a soma do que qualquer tipo deixa tirar). */
    public const CLEARABLE = ['origin', 'category', 'description', 'payday', 'holder'];

    public function __construct(private readonly ProposalArguments $builder) {}

    /** @throws ToolInputException */
    public function rebuild(Proposal $current, Request $edits): BuiltProposal
    {
        [$allowed, $clearable, $itemBased] = $this->spec($current);

        $given = array_filter(
            array_intersect_key($edits->all(), array_flip(self::FIELDS)),
            static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== [],
        );
        $clear = $this->builder->clear($edits, $clearable);
        $item = $edits->filled('item') ? $edits->integer('item') : null;

        foreach (array_keys($given) as $field) {
            if (! in_array($field, $allowed, true)) {
                throw new ToolInputException(sprintf(
                    'O campo %s não se aplica a esta proposta (%s). Os que se aplicam: %s.',
                    $field,
                    $current->type()->label(),
                    implode(', ', $allowed),
                ));
            }
        }

        foreach ($clear as $field) {
            if (array_key_exists($field, $given)) {
                throw new ToolInputException("{$field}: não dá para trocar e tirar ao mesmo tempo.");
            }
        }

        if ($item !== null && ! $itemBased) {
            throw new ToolInputException('item só vale para propostas com vários itens (lançar compras ou registrar recebimentos).');
        }

        if ($given === [] && $clear === []) {
            throw new ToolInputException('Diga o que mudar: pelo menos um campo novo ou clear. Campos desta proposta: '.implode(', ', $allowed).'.');
        }

        if ($current instanceof CreateMovementsProposal) {
            $items = array_map($this->purchaseArguments(...), $current->purchases);

            return $this->builder->createMovements(new Request(['items' => $this->overlayItems($items, $given, $clear, $item)]));
        }

        if ($current instanceof CreateReceiptsProposal) {
            $items = array_map($this->receiptArguments(...), $current->receipts);

            return $this->builder->createReceipts(new Request(['items' => $this->overlayItems($items, $given, $clear, $item)]));
        }

        if ($current instanceof UpdateMovementsProposal) {
            $args = ['ids' => $current->ids] + $this->movementPatchArguments($current->patch);

            return $this->builder->updateMovements(new Request($this->overlayPatch($args, $given, $clear)));
        }

        if ($current instanceof UpdateReceiptsProposal) {
            $args = ['ids' => $current->ids] + $this->receiptPatchArguments($current->patch);

            return $this->builder->updateReceipts(new Request($this->overlayPatch($args, $given, $clear)));
        }

        if ($current instanceof DeleteMovementsProposal) {
            return $this->builder->deleteMovements(new Request(['ids' => $given['ids'] ?? $current->ids]));
        }

        if ($current instanceof DeleteReceiptsProposal) {
            return $this->builder->deleteReceipts(new Request(['ids' => $given['ids'] ?? $current->ids]));
        }

        if ($current instanceof CreateEntityProposal) {
            return $this->builder->entityChange(new Request($this->overlayPatch($this->entityArguments($current), $given, $clear)));
        }

        if ($current instanceof RenameEntityProposal) {
            return $this->builder->entityChange(new Request([
                'kind' => $current->kind->value,
                'operation' => EntityOperation::Rename->value,
                'target' => (string) $current->id,
                'name' => $given['name'] ?? $current->name,
            ]));
        }

        // `spec()` já recusou os tipos sem o que corrigir; só chega aqui um tipo novo que esqueceram de tratar.
        throw new ToolInputException('Esta proposta não tem o que corrigir.');
    }

    /**
     * Os campos, os `clear` e se tem vários itens, por tipo de proposta.
     *
     * @return array{0: list<string>, 1: list<string>, 2: bool}
     *
     * @throws ToolInputException
     */
    private function spec(Proposal $proposal): array
    {
        return match (true) {
            $proposal instanceof CreateMovementsProposal => [['value', 'value_mode', 'quantity', 'first_period', 'date_buy', 'member', 'origin', 'category', 'description'], ['origin', 'category', 'description'], true],
            $proposal instanceof CreateReceiptsProposal => [['value', 'period', 'date_receipt', 'member', 'description'], ['description'], true],
            $proposal instanceof UpdateMovementsProposal => [['ids', 'value', 'date_buy', 'period', 'shift_months', 'member', 'origin', 'category', 'description'], ['origin', 'category', 'description'], false],
            $proposal instanceof UpdateReceiptsProposal => [['ids', 'value', 'date_receipt', 'period', 'member', 'description'], ['description'], false],
            $proposal instanceof DeleteMovementsProposal, $proposal instanceof DeleteReceiptsProposal => [['ids'], [], false],
            $proposal instanceof CreateEntityProposal => [['name', 'aliases', 'origin_kind', 'payday', 'holder'], ['payday', 'holder'], false],
            $proposal instanceof RenameEntityProposal => [['name'], [], false],
            default => throw new ToolInputException(sprintf(
                'Esta proposta (%s) não tem o que corrigir. Se o usuário não quer mais, peça para tocar em ❌ Cancelar; se quer outra coisa, faça um novo pedido depois de cancelar.',
                $proposal->type()->label(),
            )),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $given
     * @param  list<string>  $clear
     * @return list<array<string, mixed>>
     *
     * @throws ToolInputException
     */
    private function overlayItems(array $items, array $given, array $clear, ?int $only): array
    {
        if ($only !== null && ($only < 1 || $only > count($items))) {
            throw new ToolInputException(sprintf('item deve ser um número de 1 a %d (esta proposta tem %d).', count($items), count($items)));
        }

        foreach ($items as $index => $item) {
            if ($only !== null && $only !== $index + 1) {
                continue;
            }

            $items[$index] = array_diff_key($given + $item, array_flip($clear));
        }

        return $items;
    }

    /**
     * A proposta de **um** alvo (alterações e cadastro): o que já valia, o que veio por cima e o que se tira.
     * Trocar a competência (`period`) anula o deslocamento (`shift_months`) e vice-versa: os dois juntos não existem.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $given
     * @param  list<string>  $clear
     * @return array<string, mixed>
     */
    private function overlayPatch(array $current, array $given, array $clear): array
    {
        $merged = $given + $current;

        if (array_key_exists('period', $given)) {
            unset($merged['shift_months']);
        }

        if (array_key_exists('shift_months', $given)) {
            unset($merged['period']);
        }

        $cleared = array_values(array_unique([...array_filter((array) ($current['clear'] ?? []), static fn (string $field): bool => ! array_key_exists($field, $given)), ...$clear]));

        foreach ($clear as $field) {
            unset($merged[$field]);
        }

        unset($merged['clear']);

        return $cleared === [] ? $merged : $merged + ['clear' => $cleared];
    }

    /** @return array<string, mixed> os argumentos de `propose_movements` que dariam esta compra */
    private function purchaseArguments(NewMovements $purchase): array
    {
        return array_filter([
            'value' => $purchase->amount->amount(),
            'value_mode' => $purchase->mode->value,
            'quantity' => $purchase->quantity,
            'first_period' => $purchase->firstPeriod->value(),
            'date_buy' => $purchase->dateBuy->toDateString(),
            'member' => (string) $purchase->memberId,
            'origin' => $purchase->originId === null ? null : (string) $purchase->originId,
            'category' => $purchase->categoryId === null ? null : (string) $purchase->categoryId,
            'description' => $purchase->description,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, mixed> os argumentos de `propose_receipt` que dariam este recebimento */
    private function receiptArguments(NewReceipt $receipt): array
    {
        return array_filter([
            'value' => $receipt->value->amount(),
            'period' => $receipt->period->value(),
            'date_receipt' => $receipt->dateReceipt->toDateString(),
            'member' => (string) $receipt->memberId,
            'description' => $receipt->description,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, mixed> o patch de `propose_update_movements` de volta em argumentos (campo com `null` vira `clear`) */
    private function movementPatchArguments(MovementPatch $patch): array
    {
        $args = [];
        $clear = [];

        if ($patch->has('value')) {
            $args['value'] = $patch->get('value')->amount();
        }

        if ($patch->has('date_buy')) {
            $args['date_buy'] = $patch->get('date_buy')->toDateString();
        }

        if ($patch->has('period')) {
            $args['period'] = $patch->get('period')->value();
        }

        if ($patch->has('shift_months')) {
            $args['shift_months'] = $patch->get('shift_months');
        }

        foreach (['member_id' => 'member', 'origin_id' => 'origin', 'category_id' => 'category'] as $column => $field) {
            if (! $patch->has($column)) {
                continue;
            }

            if ($patch->get($column) === null) {
                $clear[] = $field;
            } else {
                $args[$field] = (string) $patch->get($column);
            }
        }

        if ($patch->has('description')) {
            if ($patch->get('description') === null) {
                $clear[] = 'description';
            } else {
                $args['description'] = $patch->get('description');
            }
        }

        return $clear === [] ? $args : $args + ['clear' => $clear];
    }

    /** @return array<string, mixed> */
    private function receiptPatchArguments(ReceiptPatch $patch): array
    {
        $args = [];
        $clear = [];

        if ($patch->has('value')) {
            $args['value'] = $patch->get('value')->amount();
        }

        if ($patch->has('date_receipt')) {
            $args['date_receipt'] = $patch->get('date_receipt')->toDateString();
        }

        if ($patch->has('period')) {
            $args['period'] = $patch->get('period')->value();
        }

        if ($patch->has('member_id')) {
            $args['member'] = (string) $patch->get('member_id');
        }

        if ($patch->has('description')) {
            if ($patch->get('description') === null) {
                $clear[] = 'description';
            } else {
                $args['description'] = $patch->get('description');
            }
        }

        return $clear === [] ? $args : $args + ['clear' => $clear];
    }

    /** @return array<string, mixed> os argumentos de `propose_entity_change` (create) que dariam este cadastro */
    private function entityArguments(CreateEntityProposal $proposal): array
    {
        $entity = $proposal->entity;

        return array_filter([
            'kind' => $entity->kind->value,
            'operation' => EntityOperation::Create->value,
            'name' => $entity->name,
            'aliases' => $entity->aliases === [] ? null : $entity->aliases,
            'origin_kind' => $entity->kind->value === 'origin' ? $entity->originKind->value : null,
            'payday' => $entity->payday,
            'holder' => $entity->memberId === null ? null : (string) $entity->memberId,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
