import type { Lookup } from '@/types/ledger';

/** "1250.50" (banco) → "1250,50" (como se digita no Brasil; o servidor lê dos dois jeitos). */
export function moneyInput(value: string): string {
    return value.replace('.', ',');
}

/** "2027-01" → "01/2027". Texto fora do formato (dado antigo) segue como está. */
export function periodLabel(period: string): string {
    return /^\d{4}-\d{2}$/.test(period)
        ? `${period.slice(5)}/${period.slice(0, 4)}`
        : period;
}

/** "2026-12-14" → "14/12/2026". */
export function dateLabel(iso: string | null): string {
    return iso ? iso.split('-').reverse().join('/') : '—';
}

/** O nome, com "(arquivado)" quando é o caso; `—` quando não há. */
export function lookupLabel(lookup: Lookup | null): string {
    if (!lookup) {
        return '—';
    }

    return lookup.is_archived ? `${lookup.name} (arquivado)` : lookup.name;
}

/** O servidor junta várias mensagens numa só, uma por linha. */
export function lines(text: string | undefined): string[] {
    return text ? text.split('\n').filter((line) => line !== '') : [];
}
