import { Link } from '@inertiajs/react';
import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-react';
import type { ReactNode } from 'react';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { dateLabel, lookupLabel, periodLabel } from '@/lib/ledger';
import { cn } from '@/lib/utils';
import type { MovementOrder, MovementRow } from '@/types/ledger';

/** Ordenar pelo título das colunas: a ordem de agora e o endereço da lista em outra ordem (com os mesmos filtros). */
export type MovementSort = {
    current: MovementOrder;
    hrefFor: (order: MovementOrder) => string;
};

/** O título de uma coluna que ordena: 1º clique, mais novo ou maior primeiro; clicando de novo, inverte. */
function SortableHead({
    label,
    column,
    sort,
    className,
}: {
    label: string;
    column: 'period' | 'date_buy' | 'value';
    sort: MovementSort;
    className?: string;
}) {
    const desc: MovementOrder = `${column}_desc`;
    const asc: MovementOrder = `${column}_asc`;
    const direction =
        sort.current === desc ? 'desc' : sort.current === asc ? 'asc' : null;
    const Icon =
        direction === 'desc'
            ? ArrowDown
            : direction === 'asc'
              ? ArrowUp
              : ArrowUpDown;

    return (
        <TableHead
            className={className}
            aria-sort={
                direction === 'desc'
                    ? 'descending'
                    : direction === 'asc'
                      ? 'ascending'
                      : 'none'
            }
        >
            <Link
                href={sort.hrefFor(direction === 'desc' ? asc : desc)}
                preserveScroll
                className={cn(
                    'inline-flex items-center gap-1 hover:text-foreground',
                    className?.includes('text-right') && 'flex-row-reverse',
                    direction === null && 'text-muted-foreground',
                )}
                data-test={`sort-${column}`}
            >
                {label}
                <Icon className="size-3.5" />
            </Link>
        </TableHead>
    );
}

/**
 * A tabela de lançamentos, igual na tela de lançamentos e no painel; `actions` acrescenta a coluna "Ações" e `sort`
 * faz Competência, Compra e Valor ordenarem ao clique.
 */
export default function MovementTable({
    movements,
    actions,
    sort,
}: {
    movements: MovementRow[];
    actions?: (movement: MovementRow) => ReactNode;
    sort?: MovementSort;
}) {
    const columnCount = actions ? 9 : 8;

    return (
        <div className="rounded-md border">
            <Table>
                <TableHeader>
                    <TableRow>
                        {sort ? (
                            <SortableHead
                                label="Competência"
                                column="period"
                                sort={sort}
                            />
                        ) : (
                            <TableHead>Competência</TableHead>
                        )}
                        {sort ? (
                            <SortableHead
                                label="Compra"
                                column="date_buy"
                                sort={sort}
                            />
                        ) : (
                            <TableHead>Compra</TableHead>
                        )}
                        <TableHead>Devedor</TableHead>
                        <TableHead>Origem</TableHead>
                        <TableHead>Categoria</TableHead>
                        <TableHead>Descrição</TableHead>
                        <TableHead>Parcela</TableHead>
                        {sort ? (
                            <SortableHead
                                label="Valor"
                                column="value"
                                sort={sort}
                                className="text-right"
                            />
                        ) : (
                            <TableHead className="text-right">Valor</TableHead>
                        )}
                        {actions && (
                            <TableHead className="text-right">Ações</TableHead>
                        )}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {movements.length === 0 && (
                        <TableRow>
                            <TableCell
                                colSpan={columnCount}
                                className="text-center text-muted-foreground"
                            >
                                Nenhum lançamento encontrado.
                            </TableCell>
                        </TableRow>
                    )}
                    {movements.map((movement) => (
                        <TableRow
                            key={movement.id}
                            data-test={`movement-row-${movement.id}`}
                        >
                            <TableCell className="whitespace-nowrap">
                                {periodLabel(movement.period)}
                            </TableCell>
                            <TableCell className="whitespace-nowrap">
                                {dateLabel(movement.date_buy)}
                            </TableCell>
                            <TableCell className="font-medium">
                                {lookupLabel(movement.member)}
                            </TableCell>
                            <TableCell>
                                {lookupLabel(movement.origin)}
                            </TableCell>
                            <TableCell>
                                {lookupLabel(movement.category)}
                            </TableCell>
                            <TableCell className="max-w-64 truncate">
                                {movement.description ?? '—'}
                            </TableCell>
                            <TableCell className="whitespace-nowrap">
                                {movement.installment ?? '—'}
                            </TableCell>
                            <TableCell className="text-right whitespace-nowrap tabular-nums">
                                {movement.value_label}
                            </TableCell>
                            {actions && (
                                <TableCell>
                                    <div className="flex justify-end gap-2">
                                        {actions(movement)}
                                    </div>
                                </TableCell>
                            )}
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}
