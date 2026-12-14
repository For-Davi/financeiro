import { Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { index } from '@/routes/history';
import type { HistoryEntry, HistoryPage } from '@/types/history';

type Props = {
    entries: HistoryPage;
};

export default function HistoryIndex({ entries }: Props) {
    return (
        <>
            <Head title="Histórico" />

            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <div>
                    <h1 className="text-xl font-semibold">Histórico</h1>
                    <p className="text-sm text-muted-foreground">
                        O que foi gravado pelo Telegram e pelo painel, do mais
                        novo para o mais antigo. Só para consulta.
                    </p>
                </div>

                {entries.data.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Nada registrado nesta página.
                    </p>
                ) : (
                    <div className="rounded-md border">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Quando</TableHead>
                                    <TableHead>Quem</TableHead>
                                    <TableHead>O que fez</TableHead>
                                    <TableHead>Mudanças</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {entries.data.map((entry) => (
                                    <HistoryRow key={entry.id} entry={entry} />
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-sm text-muted-foreground">
                        Página {entries.current_page} de {entries.last_page} ·{' '}
                        {entries.total} registros
                    </p>
                    <div className="flex gap-2">
                        <PageButton url={entries.prev_page_url}>
                            Mais novos
                        </PageButton>
                        <PageButton url={entries.next_page_url}>
                            Mais antigos
                        </PageButton>
                    </div>
                </div>
            </div>
        </>
    );
}

HistoryIndex.layout = {
    breadcrumbs: [
        {
            title: 'Histórico',
            href: index(),
        },
    ],
};

function HistoryRow({ entry }: { entry: HistoryEntry }) {
    return (
        <TableRow className="align-top" data-test={`history-row-${entry.id}`}>
            <TableCell className="whitespace-nowrap">{entry.at}</TableCell>
            <TableCell>
                <div className="font-medium">{entry.author}</div>
                <Badge variant="outline">
                    {entry.source === 'panel' ? 'Painel' : 'Telegram'}
                </Badge>
            </TableCell>
            <TableCell>
                <div className="font-medium">
                    {entry.action} · {entry.subject}
                </div>
                {entry.summary && (
                    <div className="text-muted-foreground">{entry.summary}</div>
                )}
            </TableCell>
            <TableCell className="whitespace-normal">
                <ul>
                    {entry.changes.map((change) => (
                        <li key={change.field}>
                            <span className="text-muted-foreground">
                                {change.field}:
                            </span>{' '}
                            {entry.is_new
                                ? (change.to ?? '—')
                                : `${change.from ?? '—'} → ${change.to ?? '—'}`}
                        </li>
                    ))}
                </ul>
            </TableCell>
        </TableRow>
    );
}

function PageButton({
    url,
    children,
}: {
    url: string | null;
    children: ReactNode;
}) {
    if (url === null) {
        return (
            <Button variant="outline" size="sm" disabled>
                {children}
            </Button>
        );
    }

    return (
        <Button variant="outline" size="sm" asChild>
            <Link href={url}>{children}</Link>
        </Button>
    );
}
