import { Head, usePage } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import FilterBar, { FilterInput } from '@/components/ledger/filter-bar';
import LookupSelect from '@/components/ledger/lookup-select';
import PaginationBar from '@/components/ledger/pagination-bar';
import {
    ReceiptDeleteDialog,
    ReceiptFormDialog,
} from '@/components/ledger/receipt-dialogs';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { dateLabel, lookupLabel, periodLabel } from '@/lib/ledger';
import { index } from '@/routes/receipts';
import type {
    LedgerDefaults,
    Lookup,
    Paginated,
    ReceiptFilters,
    ReceiptRow,
} from '@/types/ledger';

type Props = {
    receipts: Paginated<ReceiptRow>;
    filters: ReceiptFilters;
    /** A soma de tudo o que o filtro pega (não só desta página), já formatada. */
    total: string;
    members: Lookup[];
    defaults: LedgerDefaults;
};

export default function ReceiptsIndex({
    receipts,
    filters,
    total,
    members,
    defaults,
}: Props) {
    const { auth } = usePage().props;
    const canWrite = auth.user.role === 'admin';

    // 'new' = registrar; uma linha = editar; null = nenhum diálogo de formulário aberto.
    const [editing, setEditing] = useState<ReceiptRow | 'new' | null>(null);
    const [deleting, setDeleting] = useState<ReceiptRow | null>(null);

    const columnCount = canWrite ? 6 : 5;

    return (
        <>
            <Head title="Recebimentos" />

            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-semibold">Recebimentos</h1>
                        <p className="text-sm text-muted-foreground">
                            O que os devedores pagaram. A competência é o mês que
                            o pagamento quita; a data é o dia em que o dinheiro
                            entrou.
                        </p>
                    </div>
                    {canWrite && (
                        <Button
                            onClick={() => setEditing('new')}
                            data-test="new-receipt-button"
                        >
                            <Plus />
                            Novo recebimento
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

                <p className="text-sm" data-test="receipts-total">
                    <span className="text-muted-foreground">
                        Soma do que está filtrado:
                    </span>{' '}
                    <strong>{total}</strong>
                </p>

                <div className="rounded-md border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Competência</TableHead>
                                <TableHead>Recebido em</TableHead>
                                <TableHead>Devedor</TableHead>
                                <TableHead>Descrição</TableHead>
                                <TableHead className="text-right">
                                    Valor
                                </TableHead>
                                {canWrite && (
                                    <TableHead className="text-right">
                                        Ações
                                    </TableHead>
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {receipts.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={columnCount}
                                        className="text-center text-muted-foreground"
                                    >
                                        Nenhum recebimento encontrado.
                                    </TableCell>
                                </TableRow>
                            )}
                            {receipts.data.map((receipt) => (
                                <TableRow
                                    key={receipt.id}
                                    data-test={`receipt-row-${receipt.id}`}
                                >
                                    <TableCell className="whitespace-nowrap">
                                        {periodLabel(receipt.period)}
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">
                                        {dateLabel(receipt.date_receipt)}
                                    </TableCell>
                                    <TableCell className="font-medium">
                                        {lookupLabel(receipt.member)}
                                    </TableCell>
                                    <TableCell className="max-w-64 truncate">
                                        {receipt.description ?? '—'}
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap tabular-nums">
                                        {receipt.value_label}
                                    </TableCell>
                                    {canWrite && (
                                        <TableCell>
                                            <div className="flex justify-end gap-2">
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setEditing(receipt)
                                                    }
                                                    data-test={`edit-receipt-${receipt.id}`}
                                                >
                                                    <Pencil />
                                                    Editar
                                                </Button>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setDeleting(receipt)
                                                    }
                                                    data-test={`delete-receipt-${receipt.id}`}
                                                >
                                                    <Trash2 />
                                                    Apagar
                                                </Button>
                                            </div>
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>

                <PaginationBar page={receipts} noun="recebimentos" />
            </div>

            <ReceiptFormDialog
                target={editing}
                members={members}
                defaults={defaults}
                onClose={() => setEditing(null)}
            />
            <ReceiptDeleteDialog
                item={deleting}
                onClose={() => setDeleting(null)}
            />
        </>
    );
}

ReceiptsIndex.layout = {
    breadcrumbs: [{ title: 'Recebimentos', href: index() }],
};
