<?php

namespace App\Ai\Tools\Support;

use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\NewMovements;
use App\Domain\Actions\NewReceipt;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Enums\EntityKind;
use App\Domain\Proposals\ArchiveEntityProposal;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RenameEntityProposal;
use App\Domain\Proposals\UnarchiveEntityProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use App\Domain\Support\Money;
use App\Models\Movement;
use App\Models\Receipt;

/**
 * O que o modelo lê depois de criar uma proposta: um resumo **curto e já calculado**. A tabela que o usuário vê
 * é do PHP (`PreviewFormatter`); isto serve para o modelo dizer uma frase certa ("300 em 3 parcelas de R$ 100,00")
 * sem somar nem dividir de cabeça (regra 4 do prompt). Nomes vêm do banco, limpos e limitados por
 * {@see ToolPresenter}: são dado, não ordem.
 */
final class ProposalSummary
{
    /** Ids listados por proposta; o total de linhas atingidas vem à parte. */
    private const MAX_IDS = 30;

    /** @return array<string, mixed> */
    public function of(Proposal $proposal): array
    {
        return match (true) {
            $proposal instanceof CreateMovementsProposal => ['compras' => array_map($this->purchase(...), $proposal->purchases)],
            $proposal instanceof CreateReceiptsProposal => ['recebimentos' => array_map($this->receipt(...), $proposal->receipts)],
            $proposal instanceof UpdateMovementsProposal => $this->hit($proposal->ids) + ['mudancas' => $this->movementChanges($proposal->patch)],
            $proposal instanceof DeleteMovementsProposal => $this->hit($proposal->ids, $this->movementsSum($proposal->ids)),
            $proposal instanceof UpdateReceiptsProposal => $this->hit($proposal->ids) + ['mudancas' => $this->receiptChanges($proposal->patch)],
            $proposal instanceof DeleteReceiptsProposal => $this->hit($proposal->ids, $this->receiptsSum($proposal->ids)),
            $proposal instanceof CreateEntityProposal => $this->createdEntity($proposal),
            $proposal instanceof RenameEntityProposal => [
                'acao' => 'renomear '.$proposal->kind->label(),
                'de' => $this->name($proposal->kind, $proposal->id),
                'para' => ToolPresenter::text($proposal->name, 60),
            ],
            $proposal instanceof ArchiveEntityProposal => ['acao' => 'arquivar '.$proposal->kind->label(), 'cadastro' => $this->name($proposal->kind, $proposal->id)],
            $proposal instanceof UnarchiveEntityProposal => ['acao' => 'desarquivar '.$proposal->kind->label(), 'cadastro' => $this->name($proposal->kind, $proposal->id)],
            default => ['acao' => $proposal->type()->label()],
        };
    }

    /** @return array<string, mixed> */
    private function purchase(NewMovements $purchase): array
    {
        $values = $purchase->installmentValues();
        $first = $values[0];
        $last = $values[array_key_last($values)];
        $lastPeriod = $purchase->firstPeriod->addMonths($purchase->quantity - 1);

        return ToolPresenter::compact([
            'devedor' => $this->name(EntityKind::Member, $purchase->memberId),
            'origem' => $this->name(EntityKind::Origin, $purchase->originId),
            'categoria' => $this->name(EntityKind::Category, $purchase->categoryId),
            'parcelas' => $purchase->quantity,
            'valor_da_parcela' => $first->format(),
            'valor_da_ultima_parcela' => $first->equals($last) ? null : $last->format(),
            'total' => $purchase->total()->format(),
            'primeira_competencia' => $purchase->firstPeriod->label(),
            'ultima_competencia' => $purchase->quantity > 1 ? $lastPeriod->label() : null,
            'data_da_compra' => ToolPresenter::date($purchase->dateBuy),
            'descricao' => ToolPresenter::text($purchase->description),
        ]);
    }

    /** @return array<string, mixed> */
    private function receipt(NewReceipt $receipt): array
    {
        return ToolPresenter::compact([
            'devedor' => $this->name(EntityKind::Member, $receipt->memberId),
            'valor' => $receipt->value->format(),
            'competencia' => $receipt->period->label(),
            'data_do_recebimento' => ToolPresenter::date($receipt->dateReceipt),
            'descricao' => ToolPresenter::text($receipt->description),
        ]);
    }

    /** @return array<string, mixed> */
    private function movementChanges(MovementPatch $patch): array
    {
        $changes = [];

        foreach ([
            'value' => ['valor_por_parcela', fn (Money $v): string => $v->format()],
            'date_buy' => ['data_da_compra', fn ($d): ?string => ToolPresenter::date($d)],
            'period' => ['competencia', fn ($p): string => $p->label()],
            'shift_months' => ['deslocar_meses', fn (int $m): int => $m],
            'description' => ['descricao', fn (?string $t): string => ToolPresenter::text($t) ?? '(tirar)'],
        ] as $field => [$label, $present]) {
            if ($patch->has($field)) {
                $changes[$label] = $present($patch->get($field));
            }
        }

        foreach (['member_id' => ['devedor', EntityKind::Member], 'origin_id' => ['origem', EntityKind::Origin], 'category_id' => ['categoria', EntityKind::Category]] as $field => [$label, $kind]) {
            if ($patch->has($field)) {
                $changes[$label] = $this->name($kind, $patch->get($field)) ?? '(tirar)';
            }
        }

        return $changes;
    }

    /** @return array<string, mixed> */
    private function receiptChanges(ReceiptPatch $patch): array
    {
        $changes = [];

        if ($patch->has('value')) {
            $changes['valor'] = $patch->get('value')->format();
        }

        if ($patch->has('date_receipt')) {
            $changes['data_do_recebimento'] = ToolPresenter::date($patch->get('date_receipt'));
        }

        if ($patch->has('period')) {
            $changes['competencia'] = $patch->get('period')->label();
        }

        if ($patch->has('member_id')) {
            $changes['devedor'] = $this->name(EntityKind::Member, $patch->get('member_id'));
        }

        if ($patch->has('description')) {
            $changes['descricao'] = ToolPresenter::text($patch->get('description')) ?? '(tirar)';
        }

        return $changes;
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private function hit(array $ids, ?Money $sum = null): array
    {
        return ToolPresenter::compact([
            'linhas_atingidas' => count($ids),
            'soma_das_linhas' => $sum?->format(),
            'ids' => array_slice($ids, 0, self::MAX_IDS),
        ]);
    }

    /** @param  list<int>  $ids */
    private function movementsSum(array $ids): Money
    {
        return Money::of((string) (Movement::query()->whereKey($ids)->sum('value') ?: '0'));
    }

    /** @param  list<int>  $ids */
    private function receiptsSum(array $ids): Money
    {
        return Money::of((string) (Receipt::query()->whereKey($ids)->sum('value') ?: '0'));
    }

    /** @return array<string, mixed> */
    private function createdEntity(CreateEntityProposal $proposal): array
    {
        $entity = $proposal->entity;

        return ToolPresenter::compact([
            'acao' => 'criar '.$entity->kind->label(),
            'nome' => ToolPresenter::text($entity->name, 60),
            'apelidos' => $entity->aliases === [] ? null : array_map(fn (string $alias): ?string => ToolPresenter::text($alias, 60), $entity->aliases),
            'tipo_da_origem' => $entity->kind === EntityKind::Origin ? $entity->originKind->label() : null,
            'vencimento_dia' => $entity->payday,
            'titular' => $this->name(EntityKind::Member, $entity->memberId),
        ]);
    }

    private function name(EntityKind $kind, mixed $id): ?string
    {
        if (! is_int($id)) {
            return null;
        }

        $name = $kind->modelClass()::query()->whereKey($id)->value('name');

        return ToolPresenter::text(is_string($name) ? $name : null, 60) ?? '#'.$id;
    }
}
