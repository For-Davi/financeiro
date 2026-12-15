import type { DashboardTotals } from '@/types/dashboard';

/** Os três números do topo. Com filtro de origem ou categoria, só o lançado faz sentido. */
export default function Totals({ totals }: { totals: DashboardTotals }) {
    const movements =
        totals.movement_count === 1
            ? '1 lançamento'
            : `${totals.movement_count} lançamentos`;
    const receipts =
        totals.receipt_count === 1
            ? '1 recebimento'
            : `${totals.receipt_count} recebimentos`;

    return (
        <div className="grid gap-3 sm:grid-cols-3">
            <Tile
                test="total-launched"
                label="Lançado"
                value={totals.launched_label}
                note={movements}
            />
            {totals.received_label !== null && (
                <Tile
                    test="total-received"
                    label="Recebido"
                    value={totals.received_label}
                    note={receipts}
                />
            )}
            {totals.balance_label !== null && (
                <Tile
                    test="total-balance"
                    label="Saldo"
                    value={totals.balance_label}
                    note={totals.situation ?? ''}
                />
            )}
        </div>
    );
}

function Tile({
    test,
    label,
    value,
    note,
}: {
    test: string;
    label: string;
    value: string;
    note: string;
}) {
    return (
        <div className="rounded-md border p-4" data-test={test}>
            <p className="text-sm text-muted-foreground">{label}</p>
            <p className="text-2xl font-semibold">{value}</p>
            <p className="text-sm text-muted-foreground">{note}</p>
        </div>
    );
}
