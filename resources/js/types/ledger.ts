/** Devedor, origem ou categoria como as telas de lançamentos e recebimentos os recebem (F6-07). */
export type Lookup = { id: number; name: string; is_archived: boolean };

export type MovementRow = {
    id: number;
    /** "2/5"; `null` nos lançamentos antigos sem parcela. */
    installment: string | null;
    installment_no: number | null;
    /** Quantas parcelas ativas a compra tem (1 quando não há grupo). */
    group_size: number;
    /** Decimal com ponto, como está no banco ("1250.50"). */
    value: string;
    /** Pronto para mostrar ("R$ 1.250,50"). */
    value_label: string;
    /** `AAAA-MM-DD`. */
    date_buy: string | null;
    /** Competência, `AAAA-MM`. */
    period: string;
    member: Lookup | null;
    origin: Lookup | null;
    category: Lookup | null;
    description: string | null;
};

export type ReceiptRow = {
    id: number;
    value: string;
    value_label: string;
    /** `AAAA-MM-DD`. */
    date_receipt: string | null;
    period: string;
    member: Lookup | null;
    description: string | null;
};

/** O que o `paginate()` do Laravel entrega e as telas usam. */
export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

/** Os valores sugeridos num registro novo, no fuso do app. */
export type LedgerDefaults = { date: string; period: string };

/** O que está filtrado agora; sem filtro é `null`. */
export type ReceiptFilters = {
    devedor: number | null;
    de: string | null;
    ate: string | null;
    busca: string | null;
};

export type MovementFilters = ReceiptFilters & {
    origem: number | null;
    categoria: number | null;
};

/** Até onde uma edição ou exclusão chega (o servidor aceita só estes três). */
export type Reach = 'so_esta' | 'daqui' | 'grupo';
