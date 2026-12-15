/** O que está filtrado agora (F6-08). Com intervalo (`de`/`ate`), `ano` vem como `all` e `mes` como nulo. */
export type DashboardFilters = {
    ano: number | 'all';
    mes: number | null;
    de: string | null;
    ate: string | null;
    devedor: number | null;
    origem: number | null;
    categoria: number | null;
};

/** Um relatório que dá para baixar com o filtro atual (F6-09). */
export type ReportTypeOption = {
    value: string;
    label: string;
    /** Falso quando o recorte passa do limite de linhas do PDF: só o XLSX, que não tem limite. */
    fits_pdf: boolean;
};

/**
 * Uma barra (ou par de barras): competência, ano, devedor, origem ou categoria. Os decimais (`launched`, `received`)
 * servem só para medir a barra; o que se lê é o `*_label`, pronto do servidor. Sem recebimentos no recorte (filtro de
 * origem ou categoria), os campos de recebido e saldo são nulos.
 */
export type ChartGroup = {
    key: string | number | null;
    label: string;
    launched: string;
    launched_label: string;
    received: string | null;
    received_label: string | null;
    balance_label: string | null;
};

export type DashboardTotals = {
    launched_label: string;
    received_label: string | null;
    balance_label: string | null;
    /** "ainda deve", "pagou a mais"… */
    situation: string | null;
    movement_count: number;
    receipt_count: number | null;
};
