<?php

namespace App\Domain\Services;

use App\Domain\Enums\ReportType;
use App\Domain\Reports\DebtReport;
use App\Domain\Reports\MemberStatement;
use App\Domain\Reports\PeriodStatement;
use App\Domain\Reports\ReportFilter;
use App\Domain\Reports\ReportMovement;
use App\Domain\Reports\ReportPdf;
use App\Domain\Reports\ReportReceipt;
use App\Domain\Reports\ReportTooLargeException;
use App\Domain\Reports\ReportXlsx;
use App\Domain\Support\Money;
use App\Domain\Support\NameNormalizer;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Dados dos relatórios (PROJETO.md, F4-01 e F4-02). Só lê; o PDF é desenhado por {@see ReportPdf} e a planilha montada
 * por {@see ReportXlsx}. Os cinco tipos ({@see ReportType}) saem da mesma estrutura.
 *
 * O relatório de dívidas corrige o do legado: lançamento **sem origem** aparece (como "Sem origem", por último) em vez de
 * entrar só na soma; o vencimento (`payday`) ordena como **número** (5 antes de 10); recebimentos e saldo por competência
 * entram. A soma é de dinheiro em bcmath ({@see Money}) e o total de cada nível é a soma das linhas que ele mostra.
 * Linhas apagadas (soft delete) não contam.
 */
final class ReportService
{
    /** O relatório de dívidas (por devedor e competência): atalho para `report(ReportType::Debts, …)`. */
    public function debts(ReportFilter $filter, ?CarbonImmutable $now = null): DebtReport
    {
        return $this->report(ReportType::Debts, $filter, $now);
    }

    /**
     * Os dados de um relatório de qualquer tipo. Todos saem da mesma estrutura (devedor → competência → linhas); o tipo
     * só decide o recorte: os relatórios por origem e por categoria não leem recebimentos (recebimento não tem origem nem
     * categoria) e são os únicos que aceitam o filtro de origem e de categoria.
     *
     * @throws InvalidArgumentException competência inicial depois da final, devedor/origem/categoria que não existem, ou
     *                                  filtro de origem/categoria num tipo que não o aceita
     * @throws ReportTooLargeException se o recorte passa de `financeiro.reports.max_rows` linhas
     */
    public function report(ReportType $type, ReportFilter $filter, ?CarbonImmutable $now = null): DebtReport
    {
        if ($filter->from !== null && $filter->to !== null && $filter->from->isAfter($filter->to)) {
            throw new InvalidArgumentException('A competência inicial vem depois da final.');
        }

        if (! $type->acceptsMovementFilters() && ($filter->originId !== null || $filter->categoryId !== null)) {
            throw new InvalidArgumentException('O filtro de origem e o de categoria só valem nos relatórios por origem e por categoria.');
        }

        $memberName = null;
        $originName = null;
        $categoryName = null;

        if ($filter->memberId !== null) {
            $memberName = (Member::query()->find($filter->memberId) ?? throw new InvalidArgumentException('Devedor não encontrado.'))->name;
        }

        if ($filter->originId !== null) {
            $originName = (Origin::query()->find($filter->originId) ?? throw new InvalidArgumentException('Origem não encontrada.'))->name;
        }

        if ($filter->categoryId !== null) {
            $categoryName = (Category::query()->find($filter->categoryId) ?? throw new InvalidArgumentException('Categoria não encontrada.'))->name;
        }

        $movements = $this->scoped(Movement::query(), $filter)
            ->when($filter->originId !== null, fn (Builder $q) => $q->where('origin_id', $filter->originId))
            ->when($filter->categoryId !== null, fn (Builder $q) => $q->where('category_id', $filter->categoryId));
        $receipts = $type->hasReceipts() ? $this->scoped(Receipt::query(), $filter) : null;

        $rows = $movements->count() + ($receipts?->count() ?? 0);
        $max = (int) config('financeiro.reports.max_rows');

        if ($rows > $max) {
            throw ReportTooLargeException::for($rows, $max);
        }

        $members = $this->members(
            $movements->with(['origin', 'category'])->get(),
            $receipts?->get() ?? collect(),
        );

        $totals = BalanceTotals::empty();

        foreach ($members as $member) {
            $totals = $totals->add($member->totals);
        }

        return new DebtReport(
            generatedAt: $now ?? CarbonImmutable::now(),
            from: $filter->from,
            to: $filter->to,
            memberName: $memberName,
            members: $members,
            totals: $totals,
            type: $type,
            originName: $originName,
            categoryName: $categoryName,
        );
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function scoped(Builder $query, ReportFilter $filter): Builder
    {
        return $query
            ->when($filter->memberId !== null, fn (Builder $q) => $q->where('member_id', $filter->memberId))
            ->when($filter->from !== null, fn (Builder $q) => $q->where('period', '>=', $filter->from?->value()))
            ->when($filter->to !== null, fn (Builder $q) => $q->where('period', '<=', $filter->to?->value()));
    }

    /**
     * @param  Collection<int, Movement>  $movements
     * @param  Collection<int, Receipt>  $receipts
     * @return list<MemberStatement>
     */
    private function members(Collection $movements, Collection $receipts): array
    {
        $byMovement = $movements->groupBy(fn (Movement $m): int => (int) $m->member_id);
        $byReceipt = $receipts->groupBy(fn (Receipt $r): int => (int) $r->member_id);

        $ids = $byMovement->keys()->merge($byReceipt->keys())->unique()->values();
        $members = Member::query()->whereIn('id', $ids->filter()->all())->get()->keyBy('id');

        $statements = [];

        foreach ($ids as $id) {
            /** @var Member|null $member */
            $member = $id === 0 ? null : $members->get($id);
            $periods = $this->periods($byMovement->get($id, collect()), $byReceipt->get($id, collect()));

            $totals = BalanceTotals::empty();

            foreach ($periods as $period) {
                $totals = $totals->add($period->totals);
            }

            $statements[] = new MemberStatement(
                memberId: $member?->id,
                name: $member?->name ?? 'Sem devedor',
                archived: $member?->isArchived() ?? false,
                periods: $periods,
                totals: $totals,
            );
        }

        usort($statements, static fn (MemberStatement $a, MemberStatement $b): int => [
            $a->memberId === null ? 1 : 0,
            NameNormalizer::normalize($a->name),
            $a->memberId ?? 0,
        ] <=> [
            $b->memberId === null ? 1 : 0,
            NameNormalizer::normalize($b->name),
            $b->memberId ?? 0,
        ]);

        return $statements;
    }

    /**
     * @param  Collection<int, Movement>  $movements
     * @param  Collection<int, Receipt>  $receipts
     * @return list<PeriodStatement>
     */
    private function periods(Collection $movements, Collection $receipts): array
    {
        $movementsBy = $movements->groupBy(fn (Movement $m): string => (string) $m->period);
        $receiptsBy = $receipts->groupBy(fn (Receipt $r): string => (string) $r->period);

        $keys = $movementsBy->keys()->merge($receiptsBy->keys())->unique()->sort(SORT_STRING)->values();

        $periods = [];

        foreach ($keys as $key) {
            $lines = $this->movementLines($movementsBy->get($key, collect()));
            $payments = $this->receiptLines($receiptsBy->get($key, collect()));

            $periods[] = new PeriodStatement(
                period: Period::parse((string) $key),
                movements: $lines,
                receipts: $payments,
                totals: new BalanceTotals(
                    $this->sum(array_map(static fn (ReportMovement $l): Money => $l->value, $lines)),
                    $this->sum(array_map(static fn (ReportReceipt $l): Money => $l->value, $payments)),
                    count($lines),
                    count($payments),
                ),
            );
        }

        return $periods;
    }

    /**
     * Vencimento (número, do dia 1 ao 31) → origem sem vencimento → sem origem; depois nome, data da compra e id.
     *
     * @param  Collection<int, Movement>  $movements
     * @return list<ReportMovement>
     */
    private function movementLines(Collection $movements): array
    {
        $sorted = $movements->sortBy(static fn (Movement $m): array => [
            $m->origin === null ? 2 : ($m->origin->payday === null ? 1 : 0),
            $m->origin?->payday ?? 0,
            NameNormalizer::normalize($m->origin?->name ?? ''),
            $m->date_buy?->format('Y-m-d') ?? '9999-12-31',
            $m->id,
        ]);

        return $sorted->map(static fn (Movement $m): ReportMovement => new ReportMovement(
            id: $m->id,
            dateBuy: $m->date_buy,
            description: $m->description,
            installment: $m->installment,
            value: Money::of((string) $m->value),
            originName: $m->origin?->name,
            originPayday: $m->origin?->payday,
            categoryName: $m->category?->name,
            originId: $m->origin?->id,
            categoryId: $m->category?->id,
        ))->values()->all();
    }

    /**
     * @param  Collection<int, Receipt>  $receipts
     * @return list<ReportReceipt>
     */
    private function receiptLines(Collection $receipts): array
    {
        return $receipts
            ->sortBy(static fn (Receipt $r): array => [$r->date_receipt?->format('Y-m-d') ?? '9999-12-31', $r->id])
            ->map(static fn (Receipt $r): ReportReceipt => new ReportReceipt(
                id: $r->id,
                dateReceipt: $r->date_receipt,
                description: $r->description,
                value: Money::of((string) $r->value),
            ))->values()->all();
    }

    /** @param  list<Money>  $values */
    private function sum(array $values): Money
    {
        return array_reduce($values, static fn (Money $carry, Money $value): Money => $carry->add($value), Money::zero());
    }
}
