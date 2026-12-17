import { Form, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import InputError from '@/components/input-error';
import { DateInput, MonthInput } from '@/components/ledger/br-date-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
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

/** Um campo de texto da barra (busca, valor). */
export function FilterInput({
    id,
    name,
    label,
    defaultValue,
    placeholder,
    maxLength,
    pattern,
    inputMode,
    error,
}: {
    id: string;
    name: string;
    label: string;
    defaultValue: string | null;
    placeholder?: string;
    maxLength?: number;
    pattern?: string;
    inputMode?: 'decimal' | 'numeric' | 'text';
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
                inputMode={inputMode}
                autoComplete="off"
            />
            <InputError message={error} />
        </div>
    );
}

type BrFieldProps = {
    id: string;
    name: string;
    label: string;
    /** O que está filtrado, em ISO. */
    defaultValue: string | null;
    error?: string;
};

/** Um campo de competência da barra: digita-se `mm/aaaa`, a URL leva `AAAA-MM`. */
export function FilterMonth({ id, name, label, defaultValue, error }: BrFieldProps) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <MonthInput id={id} name={name} defaultValue={defaultValue} />
            <InputError message={error} />
        </div>
    );
}

/** Um campo de data da barra: digita-se `dd/mm/aaaa` (ou escolhe no calendário), a URL leva `AAAA-MM-DD`. */
export function FilterDate({ id, name, label, defaultValue, error }: BrFieldProps) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <DateInput id={id} name={name} defaultValue={defaultValue} />
            <InputError message={error} />
        </div>
    );
}

/** Uma lista de opções fixas da barra ("Ordenar por", "Tipo de compra"). */
export function FilterChoice({
    id,
    name,
    label,
    options,
    defaultValue,
    error,
}: {
    id: string;
    name: string;
    label: string;
    options: { value: string; label: string }[];
    defaultValue: string;
    error?: string;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Select name={name} defaultValue={defaultValue}>
                <SelectTrigger id={id} className="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {options.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <InputError message={error} />
        </div>
    );
}
