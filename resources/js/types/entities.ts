export type OriginKind = 'card' | 'bank' | 'batch' | 'other';

/** O que as três telas de cadastro têm em comum (F6-06). */
export type EntityRow = {
    id: number;
    name: string;
    /** Quando foi arquivado (ISO 8601), ou `null` se está ativo. */
    archived_at: string | null;
};

export type MemberRow = EntityRow & { aliases: string[] };

export type Holder = { id: number; name: string; is_archived: boolean };

export type OriginRow = EntityRow & {
    kind: OriginKind;
    /** Dia do mês do vencimento (1–31). */
    payday: number | null;
    holder: Holder | null;
};

export type CategoryRow = EntityRow;
