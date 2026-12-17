import { Head, Link, usePage } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import FilterBar, {
    FilterChoice,
    FilterDate,
    FilterInput,
    FilterMonth,
} from '@/components/ledger/filter-bar';
import LookupSelect from '@/components/ledger/lookup-select';
import {
    MovementDeleteDialog,
    MovementFormDialog,
} from '@/components/ledger/movement-dialogs';
import MovementTable from '@/components/ledger/movement-table';
import PaginationBar from '@/components/ledger/pagination-bar';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/movements';
import type {
    DateShortcut,
    LedgerDefaults,
    Lookup,
    MovementFilters,
    MovementOrder,
    MovementRow,
    Paginated,
} from '@/types/ledger';

type Props = {
    movements: Paginated<MovementRow>;
    filters: MovementFilters;
    /** A soma de tudo o que o filtro pega (não só desta página), já formatada. */
    total: string;
    /** Quantos lançamentos o filtro pega (não só desta página). */
    count: number;
    /** A média por lançamento do que o filtro pega, já formatada. */
    average: string;
    /** "Este mês", "Mês passado"…: intervalos da data da compra, calculados pelo servidor. */
    shortcuts: DateShortcut[];
    members: Lookup[];
    origins: Lookup[];
    categories: Lookup[];
    defaults: LedgerDefaults;
};

const ORDER_OPTIONS: { value: MovementOrder; label: string }[] = [
    { value: 'period_desc', label: 'Competência: mais nova primeiro' },
    { value: 'period_asc', label: 'Competência: mais antiga primeiro' },
    { value: 'date_buy_desc', label: 'Compra: mais recente primeiro' },
    { value: 'date_buy_asc', label: 'Compra: mais antiga primeiro' },
    { value: 'value_desc', label: 'Valor: maior primeiro' },
    { value: 'value_asc', label: 'Valor: menor primeiro' },
];

const KIND_OPTIONS = [
    { value: 'all', label: 'Todas' },
    { value: 'parceladas', label: 'Parceladas' },
    { value: 'avista', label: 'À vista' },
];

/** O que está filtrado vira a query da URL (com `changes` por cima); o que está vazio, e a ordem padrão, ficam de fora. */
function queryOf(
    filters: MovementFilters,
    changes: Partial<MovementFilters> = {},
): Record<string, string | number> {
    const query: Record<string, string | number> = {};

    for (const [key, value] of Object.entries({ ...filters, ...changes })) {
        if (value !== null && value !== undefined && value !== '') {
            query[key] = value;
        }
    }

    if (query.ordem === 'period_desc') {
        delete query.ordem;
    }

    return query;
}

export default function MovementsIndex({
    movements,
    filters,
    total,
    count,
    average,
    shortcuts,
    members,
    origins,
    categories,
    defaults,
}: Props) {
    const { auth } = usePage().props;
    const canWrite = auth.user.role === 'admin';

    // 'new' = lançar; uma linha = editar; null = nenhum diálogo de formulário aberto.
    const [editing, setEditing] = useState<MovementRow | 'new' | null>(null);
    const [deleting, setDeleting] = useState<MovementRow | null>(null);

    return (
        <>
            <Head title="Lançamentos" />

            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-semibold">Lançamentos</h1>
                        <p className="text-sm text-muted-foreground">
                            As compras dos devedores, uma linha por parcela. A
                            competência é o mês em que a parcela cobra.
                        </p>
                    </div>
                    {canWrite && (
                        <Button
                            onClick={() => setEditing('new')}
                            data-test="new-movement-button"
                        >
                            <Plus />
                            Novo lançamento
                        </Button>
                    )}
                </div>

                <FilterBar
                    form={index.form()}
                    clearHref={index.url()}
                    filters={filters}
                >
                    {(errors) => (
                        <>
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
                            <FilterInput
                                id="filter-search"
                                name="busca"
                                label="Descrição contém"
                                defaultValue={filters.busca}
                                maxLength={100}
                                error={errors.busca}
                            />
                            <FilterMonth
                                id="filter-from"
                                name="de"
                                label="Competência de"
                                defaultValue={filters.de}
                                error={errors.de}
                            />
                            <FilterMonth
                                id="filter-to"
                                name="ate"
                                label="Competência até"
                                defaultValue={filters.ate}
                                error={errors.ate}
                            />
                            <FilterDate
                                id="filter-buy-from"
                                name="compra_de"
                                label="Data da compra de"
                                defaultValue={filters.compra_de}
                                error={errors.compra_de}
                            />
                            <FilterDate
                                id="filter-buy-to"
                                name="compra_ate"
                                label="Data da compra até"
                                defaultValue={filters.compra_ate}
                                error={errors.compra_ate}
                            />
                            <FilterInput
                                id="filter-value-from"
                                name="valor_de"
                                label="Valor de"
                                defaultValue={filters.valor_de}
                                placeholder="0,00"
                                maxLength={40}
                                inputMode="decimal"
                                error={errors.valor_de}
                            />
                            <FilterInput
                                id="filter-value-to"
                                name="valor_ate"
                                label="Valor até"
                                defaultValue={filters.valor_ate}
                                placeholder="0,00"
                                maxLength={40}
                                inputMode="decimal"
                                error={errors.valor_ate}
                            />
                            <FilterChoice
                                id="filter-kind"
                                name="parcelas"
                                label="Tipo de compra"
                                options={KIND_OPTIONS}
                                defaultValue={filters.parcelas ?? 'all'}
                                error={errors.parcelas}
                            />
                            <FilterChoice
                                id="filter-order"
                                name="ordem"
                                label="Ordenar por"
                                options={ORDER_OPTIONS}
                                defaultValue={filters.ordem}
                                error={errors.ordem}
                            />
                        </>
                    )}
                </FilterBar>

                <div
                    className="flex flex-wrap items-center gap-2"
                    data-test="purchase-date-shortcuts"
                >
                    <span className="text-sm text-muted-foreground">
                        Data da compra:
                    </span>
                    {shortcuts.map((shortcut) => {
                        const active =
                            filters.compra_de === shortcut.from &&
                            filters.compra_ate === shortcut.to;

                        return (
                            <Button
                                key={shortcut.label}
                                variant={active ? 'default' : 'outline'}
                                size="sm"
                                asChild
                            >
                                <Link
                                    href={index.url({
                                        query: queryOf(filters, {
                                            compra_de: shortcut.from,
                                            compra_ate: shortcut.to,
                                        }),
                                    })}
                                    preserveScroll
                                >
                                    {shortcut.label}
                                </Link>
                            </Button>
                        );
                    })}
                </div>

                <p
                    className="flex flex-wrap gap-x-6 gap-y-1 text-sm"
                    data-test="movements-total"
                >
                    <span>
                        <span className="text-muted-foreground">
                            Soma do que está filtrado:
                        </span>{' '}
                        <strong>{total}</strong>
                    </span>
                    <span data-test="movements-count">
                        <span className="text-muted-foreground">
                            Lançamentos:
                        </span>{' '}
                        <strong>{count}</strong>
                    </span>
                    <span data-test="movements-average">
                        <span className="text-muted-foreground">Média:</span>{' '}
                        <strong>{average}</strong>
                    </span>
                </p>

                <MovementTable
                    movements={movements.data}
                    sort={{
                        current: filters.ordem,
                        hrefFor: (order) =>
                            index.url({
                                query: queryOf(filters, { ordem: order }),
                            }),
                    }}
                    actions={
                        canWrite
                            ? (movement) => (
                                  <>
                                      <Button
                                          variant="outline"
                                          size="sm"
                                          onClick={() => setEditing(movement)}
                                          data-test={`edit-movement-${movement.id}`}
                                      >
                                          <Pencil />
                                          Editar
                                      </Button>
                                      <Button
                                          variant="outline"
                                          size="sm"
                                          onClick={() => setDeleting(movement)}
                                          data-test={`delete-movement-${movement.id}`}
                                      >
                                          <Trash2 />
                                          Apagar
                                      </Button>
                                  </>
                              )
                            : undefined
                    }
                />

                <PaginationBar page={movements} noun="lançamentos" />
            </div>

            <MovementFormDialog
                target={editing}
                members={members}
                origins={origins}
                categories={categories}
                defaults={defaults}
                onClose={() => setEditing(null)}
            />
            <MovementDeleteDialog
                item={deleting}
                onClose={() => setDeleting(null)}
            />
        </>
    );
}

MovementsIndex.layout = {
    breadcrumbs: [{ title: 'Lançamentos', href: index() }],
};
