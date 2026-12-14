import { Head } from '@inertiajs/react';
import { dashboard } from '@/routes';

// Provisório: o painel de verdade (filtros, totais e gráficos) é a F6-08.
export default function Dashboard() {
    return (
        <>
            <Head title="Painel" />
            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <h1 className="text-xl font-semibold">Painel</h1>
                <p className="text-sm text-muted-foreground">
                    Em construção. Aqui vão ficar os totais lançado, recebido e
                    saldo, com filtros por competência, devedor, origem e
                    categoria.
                </p>
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Painel',
            href: dashboard(),
        },
    ],
};
