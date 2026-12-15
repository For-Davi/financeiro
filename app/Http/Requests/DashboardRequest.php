<?php

namespace App\Http\Requests;

use App\Domain\Enums\ReportType;
use App\Domain\Queries\MovementFilter;
use App\Domain\Queries\ReceiptFilter;
use App\Domain\Support\Period;
use App\Http\Requests\Ledger\LedgerFilterRequest;

/**
 * Os filtros do dashboard (F6-08), na própria URL: ano e mês **ou** intervalo de competências (`de`/`ate`), devedor,
 * origem e categoria.
 *
 *  - com `de` ou `ate` vale o intervalo, e ano e mês são ignorados;
 *  - sem intervalo vale o ano; **sem ano na URL é o ano corrente** (seção 7, regra 1) e `ano=all` são todos;
 *  - o mês só vale junto de um ano.
 */
class DashboardRequest extends LedgerFilterRequest
{
    protected const SELECTS = ['devedor', 'origem', 'categoria'];

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        if (in_array($this->input('mes'), ['all', ''], true)) {
            $this->merge(['mes' => null]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'ano' => ['nullable', 'regex:/^(all|[1-9]\d{3})$/'],
            'mes' => ['nullable', 'integer', 'between:1,12'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [...parent::attributes(), 'ano' => 'ano', 'mes' => 'mês'];
    }

    /** O ano que vale; nulo = todos os anos, ou há um intervalo. */
    public function year(): ?int
    {
        if ($this->hasRange()) {
            return null;
        }

        $year = $this->validated('ano');

        return match ($year) {
            null => now()->year,
            'all' => null,
            default => (int) $year,
        };
    }

    public function month(): ?int
    {
        $month = $this->validated('mes');

        return $this->year() === null || $month === null ? null : (int) $month;
    }

    /** @return array{0: ?Period, 1: ?Period} competência inicial e final, inclusive; nulo = sem limite daquele lado */
    public function range(): array
    {
        if ($this->hasRange()) {
            return [$this->periodOf('de'), $this->periodOf('ate')];
        }

        $year = $this->year();

        if ($year === null) {
            return [null, null];
        }

        $month = $this->month();

        return [Period::of($year, $month ?? 1), Period::of($year, $month ?? 12)];
    }

    public function movementFilter(): MovementFilter
    {
        [$from, $to] = $this->range();

        return new MovementFilter(
            memberId: $this->selected('devedor'),
            originId: $this->selected('origem'),
            categoryId: $this->selected('categoria'),
            periodFrom: $from,
            periodTo: $to,
        );
    }

    /** Nulo com filtro de origem ou categoria: recebimento não tem nenhuma das duas, então recebido e saldo somem. */
    public function receiptFilter(): ?ReceiptFilter
    {
        if ($this->selected('origem') !== null || $this->selected('categoria') !== null) {
            return null;
        }

        [$from, $to] = $this->range();

        return new ReceiptFilter(memberId: $this->selected('devedor'), periodFrom: $from, periodTo: $to);
    }

    /**
     * Os relatórios que dá para baixar com o filtro atual (F6-09); o primeiro é o sugerido. Com origem ou categoria só
     * os que não têm recebimento, pelo mesmo motivo de {@see self::receiptFilter()}.
     *
     * @return list<ReportType>
     */
    public function reportTypes(): array
    {
        return match (true) {
            $this->selected('origem') !== null => [ReportType::Origin, ReportType::Category],
            $this->selected('categoria') !== null => [ReportType::Category, ReportType::Origin],
            default => ReportType::cases(),
        };
    }

    /**
     * O que está filtrado agora, para a tela devolver aos campos.
     *
     * @return array{ano: int|string, mes: int|null, de: string|null, ate: string|null, devedor: int|null, origem: int|null, categoria: int|null}
     */
    public function dashboardFilters(): array
    {
        $filters = $this->filters();

        return [
            'ano' => $this->year() ?? 'all',
            'mes' => $this->month(),
            'de' => $filters['de'],
            'ate' => $filters['ate'],
            'devedor' => $filters['devedor'],
            'origem' => $filters['origem'],
            'categoria' => $filters['categoria'],
        ];
    }

    private function hasRange(): bool
    {
        return $this->filters()['de'] !== null || $this->filters()['ate'] !== null;
    }
}
