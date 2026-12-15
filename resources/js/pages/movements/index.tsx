import { Head, usePage } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import FilterBar, { FilterInput } from '@/components/ledger/filter-bar';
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
    LedgerDefaults,
    Lookup,
    MovementFilters,
    MovementRow,
    Paginated,
} from '@/types/ledger';

type Props = {
    movements: Paginated<MovementRow>;
    filters: MovementFilters;
    /** A soma de tudo o que o filtro pega (não só desta página), já formatada. */
    total: string;
    members: Lookup[];
    origins: Lookup[];
    categories: Lookup[];
    defaults: LedgerDefaults;
};

export default function MovementsIndex({
    movements,
    filters,
    total,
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
                            <FilterInput
                                id="filter-from"
                                name="de"
                                label="Competência de"
                                defaultValue={filters.de}
                                placeholder="AAAA-MM"
                                maxLength={7}
                                pattern="\d{4}-(0[1-9]|1[0-2])"
                                error={errors.de}
                            />
                            <FilterInput
                                id="filter-to"
                                name="ate"
                                label="Competência até"
                                defaultValue={filters.ate}
                                placeholder="AAAA-MM"
                                maxLength={7}
                                pattern="\d{4}-(0[1-9]|1[0-2])"
                                error={errors.ate}
                            />
                        </>
                    )}
                </FilterBar>

                <p className="text-sm" data-test="movements-total">
                    <span className="text-muted-foreground">
                        Soma do que está filtrado:
                    </span>{' '}
                    <strong>{total}</strong>
                </p>

                <MovementTable
                    movements={movements.data}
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
