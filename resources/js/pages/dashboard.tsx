import { Head, Link } from '@inertiajs/react';
import BarList from '@/components/dashboard/bar-list';
import ColumnChart from '@/components/dashboard/column-chart';
import ExportCard from '@/components/dashboard/export-card';
import PeriodFields from '@/components/dashboard/period-fields';
import Totals from '@/components/dashboard/totals';
import FilterBar from '@/components/ledger/filter-bar';
import LookupSelect from '@/components/ledger/lookup-select';
import MovementTable from '@/components/ledger/movement-table';
import PaginationBar from '@/components/ledger/pagination-bar';
import { dashboard } from '@/routes';
import { index as movementsIndex } from '@/routes/movements';
import type {
    ChartGroup,
    DashboardFilters,
    DashboardTotals,
    ReportTypeOption,
} from '@/types/dashboard';
import type { Lookup, MovementRow, Paginated } from '@/types/ledger';

type Props = {
    filters: DashboardFilters;
    /** "01/2026 a 12/2026": o intervalo que vale de fato. */
    range_label: string;
    years: number[];
    /** Falso com filtro de origem ou categoria: recebido e saldo ficam ocultos. */
    with_receipts: boolean;
    totals: DashboardTotals;
    by_month: ChartGroup[];
    by_year: ChartGroup[];
    by_member: ChartGroup[];
    by_origin: ChartGroup[];
    by_category: ChartGroup[];
    report_types: ReportTypeOption[];
    pdf_max_rows: number;
    movements: Paginated<MovementRow>;
    members: Lookup[];
    origins: Lookup[];
    categories: Lookup[];
};

export default function Dashboard({
    filters,
    range_label: rangeLabel,
    years,
    with_receipts: withReceipts,
    totals,
    by_month: byMonth,
    by_year: byYear,
    by_member: byMember,
    by_origin: byOrigin,
    by_category: byCategory,
    report_types: reportTypes,
    pdf_max_rows: pdfMaxRows,
    movements,
    members,
    origins,
    categories,
}: Props) {
    return (
        <>
            <Head title="Painel" />

            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <div>
                    <h1 className="text-xl font-semibold">Painel</h1>
                    <p
                        className="text-sm text-muted-foreground"
                        data-test="range-label"
                    >
                        Competência: {rangeLabel}
                    </p>
                </div>

                <FilterBar
                    form={dashboard.form()}
                    clearHref={dashboard.url()}
                    filters={filters}
                >
                    {(errors) => (
                        <>
                            <PeriodFields
                                filters={filters}
                                years={years}
                                errors={errors}
                            />
                            <LookupSelect
                                id="filter-member"
                                name="devedor"
                                label="Devedor"
                                options={members}
                                none="Todos"
                                noneValue="all"
                                includeArchived
                                selected={filters.devedor}
                                error={errors.devedor}
                            />
                            <LookupSelect
                                id="filter-origin"
                                name="origem"
                                label="Origem"
                                options={origins}
                                none="Todas"
                                noneValue="all"
                                includeArchived
                                selected={filters.origem}
                                error={errors.origem}
                            />
                            <LookupSelect
                                id="filter-category"
                                name="categoria"
                                label="Categoria"
                                options={categories}
                                none="Todas"
                                noneValue="all"
                                includeArchived
                                selected={filters.categoria}
                                error={errors.categoria}
                            />
                        </>
                    )}
                </FilterBar>

                {!withReceipts && (
                    <p
                        className="text-sm text-muted-foreground"
                        data-test="without-receipts"
                    >
                        Com filtro de origem ou categoria só os lançamentos
                        contam: recebimento não tem nenhuma das duas, então
                        recebido e saldo ficam ocultos.
                    </p>
                )}

                <ExportCard
                    filters={filters}
                    types={reportTypes}
                    pdfMaxRows={pdfMaxRows}
                />

                <Totals totals={totals} />

                {byMonth.length > 0 && (
                    <>
                        <ColumnChart
                            id="chart-month"
                            title="Por competência"
                            heading="Competência"
                            groups={byMonth}
                            withReceipts={withReceipts}
                        />

                        {byYear.length > 1 && (
                            <ColumnChart
                                id="chart-year"
                                title="Por ano"
                                heading="Ano"
                                groups={byYear}
                                withReceipts={withReceipts}
                            />
                        )}

                        <div className="grid gap-4 lg:grid-cols-2">
                            <BarList
                                id="chart-member"
                                title="Por devedor"
                                groups={byMember}
                                withReceipts={withReceipts}
                            />
                            {byCategory.length > 0 && (
                                <BarList
                                    id="chart-category"
                                    title="Lançado por categoria"
                                    groups={byCategory}
                                    withReceipts={false}
                                />
                            )}
                            {byOrigin.length > 0 && (
                                <BarList
                                    id="chart-origin"
                                    title="Lançado por origem"
                                    groups={byOrigin}
                                    withReceipts={false}
                                />
                            )}
                        </div>
                    </>
                )}

                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2 className="font-semibold">Lançamentos filtrados</h2>
                    <Link
                        href={movementsIndex()}
                        className="text-sm underline underline-offset-4"
                    >
                        Ir para a tela de lançamentos
                    </Link>
                </div>
                <MovementTable movements={movements.data} />
                <PaginationBar page={movements} noun="lançamentos" />
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Painel',
            href: dashboard(),
        },
    ],
};
