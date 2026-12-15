import ChartCard from '@/components/dashboard/chart-card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { axisLabel, barPercent, niceMax } from '@/lib/chart';
import type { ChartGroup } from '@/types/dashboard';

type Props = {
    id: string;
    title: string;
    /** "Competência" ou "Ano": o cabeçalho da primeira coluna da tabela. */
    heading: string;
    groups: ChartGroup[];
    withReceipts: boolean;
};

/**
 * Colunas no tempo: lançado e, quando há, recebido, num eixo só. Os valores exatos aparecem ao passar o mouse (ou ao
 * focar com o teclado) e na tabela, então nenhuma leitura depende da cor. Muitos meses rolam para o lado.
 */
export default function ColumnChart({
    id,
    title,
    heading,
    groups,
    withReceipts,
}: Props) {
    const max = niceMax(
        groups.flatMap((g) => [Number(g.launched), Number(g.received ?? 0)]),
    );

    return (
        <ChartCard id={id} title={title} withReceipts={withReceipts}>
            <div className="flex gap-2">
                <div
                    aria-hidden
                    className="flex h-48 flex-col items-end justify-between text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                >
                    <span className="-translate-y-1/2">{axisLabel(max)}</span>
                    <span>{axisLabel(max / 2)}</span>
                    <span className="translate-y-1/2">{axisLabel(0)}</span>
                </div>

                <div className="min-w-0 flex-1 overflow-x-auto">
                    <div className="relative flex min-w-max gap-2">
                        <div
                            aria-hidden
                            className="pointer-events-none absolute inset-x-0 top-0 h-48 border-y"
                        >
                            <div className="h-1/2 border-b" />
                        </div>

                        {groups.map((group) => (
                            <Tooltip key={String(group.key)}>
                                <TooltipTrigger asChild>
                                    <div
                                        tabIndex={0}
                                        aria-label={describe(group)}
                                        className="relative flex w-14 shrink-0 flex-col items-center gap-1 rounded-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        <div className="flex h-48 w-full items-end justify-center gap-0.5">
                                            <div
                                                className="w-5 rounded-t bg-serie-lancado"
                                                style={{
                                                    height: `${barPercent(group.launched, max)}%`,
                                                }}
                                            />
                                            {withReceipts && (
                                                <div
                                                    className="w-5 rounded-t bg-serie-recebido"
                                                    style={{
                                                        height: `${barPercent(group.received, max)}%`,
                                                    }}
                                                />
                                            )}
                                        </div>
                                        <span className="text-xs whitespace-nowrap text-muted-foreground">
                                            {group.label}
                                        </span>
                                    </div>
                                </TooltipTrigger>
                                <TooltipContent>
                                    <p className="font-semibold">
                                        {group.label}
                                    </p>
                                    <p>Lançado: {group.launched_label}</p>
                                    {withReceipts && (
                                        <>
                                            <p>
                                                Recebido: {group.received_label}
                                            </p>
                                            <p>Saldo: {group.balance_label}</p>
                                        </>
                                    )}
                                </TooltipContent>
                            </Tooltip>
                        ))}
                    </div>
                </div>
            </div>

            <details className="text-sm">
                <summary className="cursor-pointer text-muted-foreground">
                    Ver em tabela
                </summary>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{heading}</TableHead>
                            <TableHead className="text-right">
                                Lançado
                            </TableHead>
                            {withReceipts && (
                                <>
                                    <TableHead className="text-right">
                                        Recebido
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Saldo
                                    </TableHead>
                                </>
                            )}
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {groups.map((group) => (
                            <TableRow key={String(group.key)}>
                                <TableCell>{group.label}</TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {group.launched_label}
                                </TableCell>
                                {withReceipts && (
                                    <>
                                        <TableCell className="text-right tabular-nums">
                                            {group.received_label}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {group.balance_label}
                                        </TableCell>
                                    </>
                                )}
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </details>
        </ChartCard>
    );
}

function describe(group: ChartGroup): string {
    const launched = `${group.label}: lançado ${group.launched_label}`;

    return group.received_label === null
        ? launched
        : `${launched}, recebido ${group.received_label}, saldo ${group.balance_label}`;
}
