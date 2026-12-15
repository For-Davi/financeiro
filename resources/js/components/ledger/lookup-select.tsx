import InputError from '@/components/input-error';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { lookupLabel } from '@/lib/ledger';
import type { Lookup } from '@/types/ledger';

type Props = {
    id: string;
    name: string;
    label: string;
    options: Lookup[];
    /** O que já está gravado: se estiver arquivado, segue na lista para salvar não o tirar sem querer. */
    current?: Lookup | null;
    /** Texto do item "nenhum" ("Sem origem", "Todos"); sem ele o campo é obrigatório. */
    none?: string;
    /** O valor que o item "nenhum" manda: `none` nos formulários e `all` nos filtros. */
    noneValue?: 'none' | 'all';
    /** Nos filtros, cadastro arquivado também pode ser escolhido (para ver o passado). */
    includeArchived?: boolean;
    /** Id do que vem escolhido; sem ele, vale o `current` ou o item "nenhum". */
    selected?: number | null;
    error?: string;
};

/**
 * Select de devedor, origem ou categoria. Num formulário só se escolhe cadastro ativo (o servidor recusa arquivado);
 * o que já estava gravado continua na lista, marcado.
 */
export default function LookupSelect({
    id,
    name,
    label,
    options,
    current = null,
    none,
    noneValue = 'none',
    includeArchived = false,
    selected,
    error,
}: Props) {
    const shown = options.filter((option) => includeArchived || !option.is_archived);

    if (current && current.is_archived && !shown.some((o) => o.id === current.id)) {
        shown.push(current);
    }

    const chosen = selected ?? current?.id ?? null;
    const defaultValue =
        chosen !== null ? String(chosen) : none ? noneValue : undefined;

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Select name={name} defaultValue={defaultValue}>
                <SelectTrigger id={id} className="w-full">
                    <SelectValue placeholder="Escolha…" />
                </SelectTrigger>
                <SelectContent>
                    {none && <SelectItem value={noneValue}>{none}</SelectItem>}
                    {shown.map((option) => (
                        <SelectItem key={option.id} value={String(option.id)}>
                            {lookupLabel(option)}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <InputError message={error} />
        </div>
    );
}
