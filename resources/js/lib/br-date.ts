/**
 * Datas e competências como se escrevem no Brasil: `dd/mm/aaaa` e `mm/aaaa`. Só a tela fala assim: o que vai para o
 * servidor, para a URL e para o banco continua em ISO (`AAAA-MM-DD`, `AAAA-MM`). São funções puras, sem React.
 */

/** Os tamanhos dos grupos de dígitos: dia, mês e ano; ou mês e ano. */
const DATE_GROUPS = [2, 2, 4];
const MONTH_GROUPS = [2, 4];

/** O que se aceita digitar entre os grupos: barra, ponto, hífen ou espaço. */
const SEPARATOR = /[/.\-\s]/;

/** "2026-12-14" (colado, por exemplo) → "14/12/2026". Qualquer outro texto segue como está. */
function fromIsoDate(raw: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(raw.trim());

    return match ? `${match[3]}/${match[2]}/${match[1]}` : raw;
}

/** "2027-01" (colado) → "01/2027". */
function fromIsoMonth(raw: string): string {
    const match = /^(\d{4})-(\d{2})$/.exec(raw.trim());

    return match ? `${match[2]}/${match[1]}` : raw;
}

/**
 * Põe a barra sozinha enquanto se digita. Só entram dígitos; uma barra (ou ponto, hífen, espaço) depois de um dígito só
 * completa o grupo com zero: "1/2/2026" vira "01/02/2026". O que passa do tamanho é descartado.
 */
function mask(raw: string, groups: number[]): string {
    let out = '';
    let group = 0;
    let count = 0;

    for (const char of raw) {
        if (/\d/.test(char)) {
            if (count === groups[group]) {
                group++;

                if (group >= groups.length) {
                    break;
                }

                out += '/';
                count = 0;
            }

            out += char;
            count++;
        } else if (SEPARATOR.test(char) && count > 0 && group < groups.length - 1) {
            if (count === 1) {
                out = `${out.slice(0, -1)}0${out.slice(-1)}`;
            }

            group++;
            out += '/';
            count = 0;
        }
    }

    return out;
}

/** Texto digitado → `dd/mm/aaaa` parcial ou completo. */
export function maskDate(raw: string): string {
    return mask(fromIsoDate(raw), DATE_GROUPS);
}

/** Texto digitado → `mm/aaaa` parcial ou completo. */
export function maskMonth(raw: string): string {
    return mask(fromIsoMonth(raw), MONTH_GROUPS);
}

/** "14/12/2026" → "2026-12-14"; `null` se faltar parte ou o dia não existir (31/02). Aceita de 1900 a 2999, como o servidor. */
export function dateToIso(text: string): string | null {
    const match = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(text);

    if (!match) {
        return null;
    }

    const [day, month, year] = [Number(match[1]), Number(match[2]), Number(match[3])];

    if (year < 1900 || year > 2999) {
        return null;
    }

    const date = new Date(Date.UTC(year, month - 1, day));
    const exists =
        date.getUTCFullYear() === year &&
        date.getUTCMonth() === month - 1 &&
        date.getUTCDate() === day;

    return exists ? `${match[3]}-${match[2]}-${match[1]}` : null;
}

/** "01/2027" → "2027-01"; `null` se faltar parte, o mês não existir ou o ano for 0000. */
export function monthToIso(text: string): string | null {
    const match = /^(0[1-9]|1[0-2])\/(\d{4})$/.exec(text);

    return match && match[2] !== '0000' ? `${match[2]}-${match[1]}` : null;
}

/** "2026-12-14" → "14/12/2026"; vazio quando não há data (para o campo abrir em branco). */
export function isoToDate(iso: string | null | undefined): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso ?? '');

    return match ? `${match[3]}/${match[2]}/${match[1]}` : '';
}

/** "2027-01" → "01/2027"; vazio quando não há. */
export function isoToMonth(iso: string | null | undefined): string {
    const match = /^(\d{4})-(\d{2})$/.exec(iso ?? '');

    return match ? `${match[2]}/${match[1]}` : '';
}
