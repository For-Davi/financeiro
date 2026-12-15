<?php

namespace App\Http\Controllers;

use App\Actions\Ledger\ManageMovements;
use App\Domain\Actions\MovementSelector;
use App\Domain\Queries\MovementOrder;
use App\Domain\Support\Money;
use App\Http\Presenters\LedgerLookups;
use App\Http\Requests\Ledger\MovementDeleteRequest;
use App\Http\Requests\Ledger\MovementIndexRequest;
use App\Http\Requests\Ledger\MovementStoreRequest;
use App\Http\Requests\Ledger\MovementUpdateRequest;
use App\Models\Movement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lançamentos no painel (F6-07): lista com filtros para os dois papéis; lançar, editar e apagar (soft delete) só para o
 * administrador. As regras e os alertas são os do bot; a gravação é do {@see ManageMovements}.
 */
class MovementController extends LedgerController
{
    public function __construct(private readonly ManageMovements $movements) {}

    public function index(MovementIndexRequest $request): Response
    {
        $filter = $request->toFilter();

        $page = MovementOrder::PeriodDesc->apply($filter->apply(Movement::query()))
            ->with(['member:id,name,archived_at', 'origin:id,name,archived_at', 'category:id,name,archived_at'])
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $sizes = $this->groupSizes($page->getCollection());

        // A soma de tudo o que o filtro pega (não só da página), em DECIMAL no banco: nenhum float no caminho.
        $total = Money::of((string) $filter->apply(Movement::query())->toBase()->selectRaw('COALESCE(SUM(value), 0) as total')->value('total'));

        return Inertia::render('movements/index', [
            'movements' => $page->through(fn (Movement $movement): array => $this->row($movement, $sizes)),
            'filters' => $request->filters(),
            'total' => $total->format(),
            'members' => LedgerLookups::members(),
            'origins' => LedgerLookups::origins(),
            'categories' => LedgerLookups::categories(),
            // Datas e competência sugeridas no fuso do app (o navegador pode estar em outro).
            'defaults' => ['date' => now()->toDateString(), 'period' => now()->addMonthNoOverflow()->format('Y-m')],
        ]);
    }

    public function store(MovementStoreRequest $request): RedirectResponse
    {
        $rows = $this->attempt(fn (): int => $this->movements->create($request->user(), $request->toPurchase(), $request->confirmation()));

        return $this->saved('ledger.movement.created', $rows);
    }

    public function update(MovementUpdateRequest $request, Movement $movement): RedirectResponse
    {
        $rows = $this->attempt(fn (): int => $this->movements->update(
            $request->user(),
            $movement->id,
            $request->reach(),
            $request->toDesired(),
            $request->confirmation(),
        ));

        return $this->saved('ledger.movement.updated', $rows);
    }

    public function destroy(MovementDeleteRequest $request, Movement $movement): RedirectResponse
    {
        $rows = $this->attempt(fn (): int => $this->movements->delete($request->user(), $movement->id, $request->reach()));

        return $this->saved('ledger.movement.deleted', $rows);
    }

    protected function indexRoute(): string
    {
        return 'movements.index';
    }

    /**
     * Quantas parcelas ativas cada compra da página tem (para a tela só oferecer "as seguintes" e "a compra inteira"
     * quando há outras parcelas).
     *
     * @param  Collection<int, Movement>  $rows
     * @return array<string, int>
     */
    private function groupSizes(Collection $rows): array
    {
        $groups = $rows->pluck('group_id')->filter()->unique()->values()->all();

        if ($groups === []) {
            return [];
        }

        return Movement::query()
            ->whereIn('group_id', $groups)
            ->groupBy('group_id')
            ->selectRaw('group_id, COUNT(*) as n')
            ->pluck('n', 'group_id')
            ->map(fn (mixed $n): int => (int) $n)
            ->all();
    }

    /**
     * @param  array<string, int>  $sizes
     * @return array<string, mixed>
     */
    private function row(Movement $movement, array $sizes): array
    {
        return [
            'id' => $movement->id,
            'installment' => $movement->installment,
            'installment_no' => MovementSelector::installmentNumber($movement->installment),
            'group_size' => $movement->group_id === null ? 1 : ($sizes[$movement->group_id] ?? 1),
            'value' => (string) $movement->value,
            'value_label' => Money::of((string) $movement->value)->format(),
            'date_buy' => $movement->date_buy?->toDateString(),
            'period' => $movement->period,
            'member' => LedgerLookups::entity($movement->member),
            'origin' => LedgerLookups::entity($movement->origin),
            'category' => LedgerLookups::entity($movement->category),
            'description' => $movement->description,
        ];
    }
}
