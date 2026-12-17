<?php

namespace App\Http\Controllers;

use App\Actions\Ledger\ManageMovements;
use App\Domain\Support\Money;
use App\Http\Presenters\DateShortcuts;
use App\Http\Presenters\LedgerLookups;
use App\Http\Presenters\MovementRows;
use App\Http\Requests\Ledger\MovementDeleteRequest;
use App\Http\Requests\Ledger\MovementIndexRequest;
use App\Http\Requests\Ledger\MovementStoreRequest;
use App\Http\Requests\Ledger\MovementUpdateRequest;
use App\Models\Movement;
use Illuminate\Http\RedirectResponse;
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

        // Soma, quantidade e média de tudo o que o filtro pega (não só da página), em DECIMAL no banco: nenhum float no caminho.
        $stats = $filter->apply(Movement::query())->toBase()
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(value), 0) as total, COALESCE(ROUND(AVG(value), 2), 0) as average')
            ->first();

        return Inertia::render('movements/index', [
            'movements' => MovementRows::page($filter, self::PER_PAGE, $request->order()),
            'filters' => $request->filters(),
            'total' => Money::of((string) $stats?->total)->format(),
            'count' => (int) $stats?->n,
            'average' => Money::of((string) $stats?->average)->format(),
            'shortcuts' => DateShortcuts::purchase(now()),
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
}
