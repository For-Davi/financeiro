import { TriangleAlertIcon } from 'lucide-react';
import AlertError from '@/components/alert-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { lines } from '@/lib/ledger';

/** A recusa do servidor (erro da seção 7.1): bloqueia, e a pessoa corrige o formulário. */
export function FormErrors({ message }: { message?: string }) {
    const messages = lines(message);

    if (messages.length === 0) {
        return null;
    }

    return <AlertError title="Não foi possível gravar" errors={messages} />;
}

/**
 * Os alertas da seção 7.1: não bloqueiam, mas nada foi gravado até a pessoa confirmar. A confirmação leva a
 * `assinatura` dos avisos que ela viu; se um campo mudar e gerar um aviso novo, o servidor mostra tudo de novo.
 */
export function Warnings({
    alertas,
    assinatura,
}: {
    alertas?: string;
    assinatura?: string;
}) {
    const messages = lines(alertas);

    if (messages.length === 0 || !assinatura) {
        return null;
    }

    return (
        <Alert
            className="border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"
            data-test="ledger-warnings"
        >
            <TriangleAlertIcon />
            <AlertTitle>Confira antes de gravar</AlertTitle>
            <AlertDescription className="text-inherit">
                <ul className="list-inside list-disc">
                    {messages.map((message, index) => (
                        <li key={index}>{message}</li>
                    ))}
                </ul>
                <p>
                    Nada foi gravado ainda. Se estiver certo, use "Gravar assim
                    mesmo".
                </p>
            </AlertDescription>
            <input type="hidden" name="confirm" value={assinatura} />
        </Alert>
    );
}
