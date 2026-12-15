import ChartCard from '@/components/dashboard/chart-card';
import { barPercent } from '@/lib/chart';
import type { ChartGroup } from '@/types/dashboard';

type Props = {
    id: string;
    title: string;
    groups: ChartGroup[];
    /** Duas barras (lançado e recebido) e o saldo de cada linha; sem isso, uma barra só. */
    withReceipts: boolean;
};

/**
 * Barras deitadas, na ordem que o servidor mandou, com o nome e o valor escritos em cada linha: a própria lista serve
 * de tabela.
 */
export default function BarList({ id, title, groups, withReceipts }: Props) {
    // Sem arredondar o topo: aqui não há eixo, a maior barra ocupa a largura toda.
    const top =
        Math.max(
            0,
            ...groups.flatMap((g) => [
                Number(g.launched),
                Number(g.received ?? 0),
            ]),
        ) || 1;

    return (
        <ChartCard id={id} title={title} withReceipts={withReceipts}>
            <ul className="flex max-h-96 flex-col gap-3 overflow-y-auto pr-1">
                {groups.map((group) => (
                    <li
                        key={String(group.key)}
                        className="flex flex-col gap-1 text-sm"
                    >
                        <div className="flex justify-between gap-3">
                            <span className="truncate font-medium">
                                {group.label}
                            </span>
                            {withReceipts && (
                                <span className="whitespace-nowrap">
                                    <span className="text-muted-foreground">
                                        Saldo
                                    </span>{' '}
                                    {group.balance_label}
                                </span>
                            )}
                        </div>
                        <Bar
                            color="bg-serie-lancado"
                            width={barPercent(group.launched, top)}
                            label={group.launched_label}
                        />
                        {withReceipts && (
                            <Bar
                                color="bg-serie-recebido"
                                width={barPercent(group.received, top)}
                                label={group.received_label}
                            />
                        )}
                    </li>
                ))}
            </ul>
        </ChartCard>
    );
}

/** A barra e o valor na ponta. A largura máxima deixa lugar para o número ao lado da barra cheia. */
function Bar({
    color,
    width,
    label,
}: {
    color: string;
    width: number;
    label: string | null;
}) {
    return (
        <div className="flex items-center gap-2">
            <div className="flex-1">
                <div
                    className={`h-2.5 rounded-r ${color}`}
                    style={{ width: `${width}%` }}
                />
            </div>
            <span className="w-32 text-right text-xs whitespace-nowrap tabular-nums">
                {label}
            </span>
        </div>
    );
}
