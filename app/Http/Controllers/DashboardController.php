<?php

namespace App\Http\Controllers;

use App\Domain\Enums\ReportType;
use App\Domain\Queries\DashboardReader;
use App\Domain\Services\ReportFiles;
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
        $data = $this->dashboard->read($movements, $receipts);

        return Inertia::render('dashboard', [
            'filters' => $request->dashboardFilters(),
            'range_label' => DashboardPresenter::rangeLabel(...$request->range()),
            'years' => $this->dashboard->filterYears([now()->year, $request->year()]),
            ...DashboardPresenter::present(
                $data,
                $receipts !== null,
                $members,
                $origins,
                $categories,
            ),
            'report_types' => array_map(
                static fn (ReportType $type): array => [
                    'value' => $type->value,
                    'label' => $type->title(),
                    'fits_pdf' => ReportFiles::fitsInPdf($type, $data->totals->movementCount, $data->totals->receiptCount),
                ],
                $request->reportTypes(),
            ),
            'pdf_max_rows' => (int) config('financeiro.reports.max_rows'),
            'movements' => MovementRows::page($movements, LedgerController::PER_PAGE),
            'members' => $members,
            'origins' => $origins,
            'categories' => $categories,
        ]);
    }
}
