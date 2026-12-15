import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes';

const MESSAGES: Record<number, { title: string; description: string }> = {
    403: {
        title: 'Acesso negado',
        description:
            'Sua conta não tem permissão para isso. Se precisar, fale com o administrador.',
    },
    404: {
        title: 'Página não encontrada',
        description: 'O endereço não existe ou o registro foi removido.',
    },
    500: {
        title: 'Erro no servidor',
        description: 'Algo deu errado do nosso lado. Tente de novo em instantes.',
    },
    503: {
        title: 'Em manutenção',
        description: 'O painel volta em instantes.',
    },
};

export default function ErrorPage({ status }: { status: number }) {
    const { title, description } = MESSAGES[status] ?? MESSAGES[500];

    return (
        <>
            <Head title={title} />

            <main className="flex min-h-svh flex-col items-center justify-center gap-4 bg-background p-6 text-center">
                <p className="text-sm font-medium text-muted-foreground">
                    Erro {status}
                </p>
                <h1 className="text-2xl font-medium">{title}</h1>
                <p className="max-w-sm text-sm text-muted-foreground">
                    {description}
                </p>
                <Button asChild>
                    <Link href={dashboard()}>Voltar ao painel</Link>
                </Button>
            </main>
        </>
    );
}
