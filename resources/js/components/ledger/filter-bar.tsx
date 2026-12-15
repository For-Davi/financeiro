import { Form, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { RouteFormDefinition } from '@/wayfinder';

type Props = {
    /** `index.form()` da tela: o formulário é um GET e os filtros vão para a URL. */
    form: RouteFormDefinition<'get'>;
    /** A lista sem filtro nenhum. */
    clearHref: string;
    /** O que está filtrado agora: quando muda, os campos voltam a valer o que a URL diz. */
    filters: object;
    /** Os campos de cada tela; recebe os erros do servidor (competência final antes da inicial…). */
    children: (errors: Record<string, string | undefined>) => ReactNode;
};

/** A barra de filtros das listas: os campos de cada tela mais "Filtrar" e "Limpar". */
export default function FilterBar({ form, clearHref, filters, children }: Props) {
    return (
        <Form
            {...form}
            key={JSON.stringify(filters)}
            options={{ preserveScroll: true }}
            className="grid gap-3 rounded-md border p-3 sm:grid-cols-2 lg:grid-cols-4"
            data-test="ledger-filters"
        >
            {({ processing, errors }) => (
                <>
                    {children(errors)}
                    <div className="flex items-end gap-2">
                        <Button
                            type="submit"
                            size="sm"
                            disabled={processing}
                            data-test="apply-filters-button"
                        >
                            Filtrar
                        </Button>
                        <Button type="button" variant="ghost" size="sm" asChild>
                            <Link href={clearHref}>Limpar</Link>
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

/** Um campo de texto da barra (competência, busca). */
export function FilterInput({
    id,
    name,
    label,
    defaultValue,
    placeholder,
    maxLength,
    pattern,
    error,
}: {
    id: string;
    name: string;
    label: string;
    defaultValue: string | null;
    placeholder?: string;
    maxLength?: number;
    pattern?: string;
    error?: string;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                name={name}
                defaultValue={defaultValue ?? ''}
                placeholder={placeholder}
                maxLength={maxLength}
                pattern={pattern}
                autoComplete="off"
            />
            <InputError message={error} />
        </div>
    );
}
