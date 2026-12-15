<?php

namespace App\Http\Controllers;

use App\Actions\Ledger\ManageReceipts;
use App\Domain\Support\Money;
use App\Http\Presenters\LedgerLookups;
use App\Http\Requests\Ledger\ReceiptIndexRequest;
use App\Http\Requests\Ledger\ReceiptRequest;
use App\Models\Receipt;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recebimentos no painel (F6-07): lista com filtros para os dois papéis; registrar, editar e apagar (soft delete) só
 * para o administrador. Recebimento não tem parcelas: cada um é independente.
 */
class ReceiptController extends LedgerController
{
    public function __construct(private readonly ManageReceipts $receipts) {}

    public function index(ReceiptIndexRequest $request): Response
    {
        $filter = $request->toFilter();

        // Do mais novo ao mais antigo: competência, depois o dia em que o dinheiro entrou, depois o id.
        $page = $filter->apply(Receipt::query())
            ->with('member:id,name,archived_at')
            ->orderByDesc('period')->orderByDesc('date_receipt')->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $total = Money::of((string) $filter->apply(Receipt::query())->toBase()->selectRaw('COALESCE(SUM(value), 0) as total')->value('total'));

        return Inertia::render('receipts/index', [
            'receipts' => $page->through(fn (Receipt $receipt): array => [
                'id' => $receipt->id,
                'value' => (string) $receipt->value,
                'value_label' => Money::of((string) $receipt->value)->format(),
                'date_receipt' => $receipt->date_receipt?->toDateString(),
                'period' => $receipt->period,
                'member' => LedgerLookups::entity($receipt->member),
                'description' => $receipt->description,
            ]),
            'filters' => $request->filters(),
            'total' => $total->format(),
            'members' => LedgerLookups::members(),
            'defaults' => ['date' => now()->toDateString(), 'period' => now()->format('Y-m')],
        ]);
    }

    public function store(ReceiptRequest $request): RedirectResponse
    {
        $rows = $this->attempt(fn (): int => $this->receipts->create($request->user(), $request->toReceipt(), $request->confirmation()));

        return $this->saved('ledger.receipt.created', $rows);
    }

    public function update(ReceiptRequest $request, Receipt $receipt): RedirectResponse
    {
        $rows = $this->attempt(fn (): int => $this->receipts->update($request->user(), $receipt->id, $request->toReceipt(), $request->confirmation()));

        return $this->saved('ledger.receipt.updated', $rows);
    }

    public function destroy(Request $request, Receipt $receipt): RedirectResponse
    {
        $rows = $this->attempt(fn (): int => $this->receipts->delete($request->user(), $receipt->id));

        return $this->saved('ledger.receipt.deleted', $rows);
    }

    protected function indexRoute(): string
    {
        return 'receipts.index';
    }
}
