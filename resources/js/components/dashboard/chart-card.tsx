import type { ReactNode } from 'react';

/** A moldura de um gráfico: título, legenda (só quando há duas séries) e o conteúdo. */
export default function ChartCard({
    id,
    title,
    withReceipts,
    children,
}: {
    id: string;
    title: string;
    withReceipts: boolean;
    children: ReactNode;
}) {
    return (
        <section
            aria-labelledby={id}
            className="flex min-w-0 flex-col gap-3 rounded-md border p-4"
            data-test={id}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 id={id} className="font-semibold">
                    {title}
                </h2>
                {withReceipts && (
                    <ul className="flex gap-3 text-xs text-muted-foreground">
                        <li className="flex items-center gap-1.5">
                            <span className="size-2.5 rounded-sm bg-serie-lancado" />
                            Lançado
                        </li>
                        <li className="flex items-center gap-1.5">
                            <span className="size-2.5 rounded-sm bg-serie-recebido" />
                            Recebido
                        </li>
                    </ul>
                )}
            </div>
            {children}
        </section>
    );
}
