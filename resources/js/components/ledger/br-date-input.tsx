import { CalendarDays } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    dateToIso,
    isoToDate,
    isoToMonth,
    maskDate,
    maskMonth,
    monthToIso,
} from '@/lib/br-date';

type Props = {
    id: string;
    /** O nome do campo que vai no formulário: ele leva o valor em ISO (`AAAA-MM-DD`, `AAAA-MM`), nunca o que está na tela. */
    name: string;
    /** O valor que já existe, em ISO. */
    defaultValue?: string | null;
    /** Para controlar de fora: o texto como se digita (`dd/mm/aaaa`, `mm/aaaa`), com `onValueChange`. */
    value?: string;
    onValueChange?: (text: string) => void;
    required?: boolean;
    autoFocus?: boolean;
    className?: string;
};

type Kind = {
    placeholder: string;
    maxLength: number;
    invalid: string;
    mask: (raw: string) => string;
    toIso: (text: string) => string | null;
    fromIso: (iso: string | null | undefined) => string;
};

const DATE: Kind = {
    placeholder: 'dd/mm/aaaa',
    maxLength: 10,
    invalid: 'Use uma data que exista, no formato dd/mm/aaaa.',
    mask: maskDate,
    toIso: dateToIso,
    fromIso: isoToDate,
};

const MONTH: Kind = {
    placeholder: 'mm/aaaa',
    maxLength: 7,
    invalid: 'Use um mês no formato mm/aaaa, como 01/2027.',
    mask: maskMonth,
    toIso: monthToIso,
    fromIso: isoToMonth,
};

/**
 * Campo de data ou de mês no padrão do Brasil. Mostra `dd/mm/aaaa` (ou `mm/aaaa`) com a barra posta sozinha, e manda ao
 * servidor, num campo escondido, o ISO que ele já entendia. Texto incompleto ou impossível (31/02) trava o envio com
 * uma mensagem, em vez de chegar errado ao servidor.
 */
function BrInput({ kind, ...props }: Props & { kind: Kind; calendar?: boolean }) {
    const {
        id,
        name,
        defaultValue,
        value,
        onValueChange,
        required,
        autoFocus,
        className,
        calendar,
    } = props;

    const [inner, setInner] = useState(() => kind.fromIso(defaultValue));
    const text = value ?? inner;
    const iso = kind.toIso(text);

    const visible = useRef<HTMLInputElement>(null);
    const picker = useRef<HTMLInputElement>(null);

    // O navegador só barra o envio (e mostra a mensagem) por validade do próprio campo.
    useEffect(() => {
        visible.current?.setCustomValidity(text !== '' && iso === null ? kind.invalid : '');
    }, [text, iso, kind.invalid]);

    function change(raw: string) {
        const masked = kind.mask(raw);

        setInner(masked);
        onValueChange?.(masked);
    }

    function openCalendar() {
        try {
            picker.current?.showPicker();
        } catch {
            // Navegador sem calendário nativo: sobra digitar.
        }
    }

    return (
        <div className="relative flex gap-2">
            <Input
                ref={visible}
                id={id}
                value={text}
                onChange={(event) => change(event.target.value)}
                inputMode="numeric"
                placeholder={kind.placeholder}
                maxLength={kind.maxLength}
                required={required}
                autoFocus={autoFocus}
                autoComplete="off"
                className={className}
            />
            <input type="hidden" name={name} value={iso ?? ''} />
            {calendar && (
                <>
                    <Button
                        type="button"
                        variant="outline"
                        size="icon"
                        aria-label="Abrir o calendário"
                        onClick={openCalendar}
                        className="shrink-0"
                    >
                        <CalendarDays />
                    </Button>
                    {/* Só serve para abrir o calendário do navegador; não tem `name`, então não vai no formulário. */}
                    <input
                        ref={picker}
                        type="date"
                        tabIndex={-1}
                        aria-hidden="true"
                        min="1900-01-01"
                        max="2999-12-31"
                        value={iso ?? ''}
                        onChange={(event) => change(isoToDate(event.target.value))}
                        className="pointer-events-none absolute right-0 bottom-0 size-0 opacity-0"
                    />
                </>
            )}
        </div>
    );
}

/** Data completa, `dd/mm/aaaa`, com o botão do calendário. */
export function DateInput(props: Props) {
    return <BrInput kind={DATE} calendar {...props} />;
}

/** Competência, `mm/aaaa`. */
export function MonthInput(props: Props) {
    return <BrInput kind={MONTH} {...props} />;
}
