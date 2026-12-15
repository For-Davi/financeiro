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
import type { MovementRow } from '@/types/ledger';

/** A tabela de lançamentos, igual na tela de lançamentos e no painel; `actions` acrescenta a coluna "Ações". */
export default function MovementTable({
    movements,
    actions,
}: {
    movements: MovementRow[];
    actions?: (movement: MovementRow) => ReactNode;
}) {
    const columnCount = actions ? 9 : 8;

    return (
        <div className="rounded-md border">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>Competência</TableHead>
                        <TableHead>Compra</TableHead>
                        <TableHead>Devedor</TableHead>
                        <TableHead>Origem</TableHead>
                        <TableHead>Categoria</TableHead>
                        <TableHead>Descrição</TableHead>
                        <TableHead>Parcela</TableHead>
                        <TableHead className="text-right">Valor</TableHead>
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
