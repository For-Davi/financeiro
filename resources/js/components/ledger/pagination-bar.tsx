import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import type { Paginated } from '@/types/ledger';

/** "Página 2 de 5 · 230 lançamentos" e os botões de página (o link já leva os filtros). */
export default function PaginationBar<T>({
    page,
    noun,
}: {
    page: Paginated<T>;
    /** "lançamentos", "recebimentos". */
    noun: string;
}) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-3">
            <p className="text-sm text-muted-foreground">
                Página {page.current_page} de {page.last_page} · {page.total}{' '}
                {noun}
            </p>
            <div className="flex gap-2">
                <PageButton url={page.prev_page_url}>Anterior</PageButton>
                <PageButton url={page.next_page_url}>Próxima</PageButton>
            </div>
        </div>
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
            <Link href={url} preserveScroll>
                {children}
            </Link>
        </Button>
    );
}
