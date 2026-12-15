<?php

namespace App\Http\Controllers;

use App\Domain\Queries\DashboardReader;
use App\Http\Presenters\DashboardPresenter;
use App\Http\Presenters\LedgerLookups;
use App\Http\Presenters\MovementRows;
use App\Http\Requests\DashboardRequest;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O dashboard do painel (F6-08): filtros, totais, gráficos e a lista dos lançamentos filtrados. Só leitura, para os dois
 * papéis; as contas são do {@see DashboardReader}.
 */
class DashboardController extends Controller
{
    public function __construct(private readonly DashboardReader $dashboard) {}

    public function index(DashboardRequest $request): Response
    {
        $movements = $request->movementFilter();
        $receipts = $request->receiptFilter();

        $members = LedgerLookups::members();
        $origins = LedgerLookups::origins();
        $categories = LedgerLookups::categories();

        return Inertia::render('dashboard', [
            'filters' => $request->dashboardFilters(),
            'range_label' => DashboardPresenter::rangeLabel(...$request->range()),
            'years' => $this->dashboard->filterYears([now()->year, $request->year()]),
            ...DashboardPresenter::present(
                $this->dashboard->read($movements, $receipts),
                $receipts !== null,
                $members,
                $origins,
                $categories,
            ),
            'movements' => MovementRows::page($movements, LedgerController::PER_PAGE),
            'members' => $members,
            'origins' => $origins,
            'categories' => $categories,
        ]);
    }
}
