export type HistoryChange = {
    field: string;
    from: string | null;
    to: string | null;
};

/** Uma linha do histórico, já em português (`AuditLogPresenter::row`). */
export type HistoryEntry = {
    id: number;
    at: string;
    author: string;
    source: 'panel' | 'telegram';
    action: string;
    subject: string;
    summary: string | null;
    /** Criação: não há "antes" para mostrar. */
    is_new: boolean;
    changes: HistoryChange[];
};

export type HistoryPage = {
    data: HistoryEntry[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};
