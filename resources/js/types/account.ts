export type AccountType =
    | 'cash'
    | 'bank'
    | 'ewallet'
    | 'saving'
    | 'credit_card';

/** Sama dengan `App\Enums\CardDesign`. */
export type CardDesign =
    | 'petal'
    | 'waves'
    | 'facets'
    | 'rings'
    | 'kawung'
    | 'carbon'
    | 'aurora'
    | 'stripes';

/** Sama dengan `App\Enums\CardColor`. */
export type CardColor =
    | 'graphite'
    | 'gold'
    | 'blue'
    | 'green'
    | 'purple'
    | 'red'
    | 'copper'
    | 'teal';

export type AccountListItem = {
    id: number;
    name: string;
    type: AccountType;
    type_label: string;
    type_icon: string;
    is_credit: boolean;
    initial_balance: string;
    cached_balance: string;
    credit_limit: string | null;
    available_credit: string | null;
    credit_usage_percent: number | null;
    billing_day: number | null;
    due_day: number | null;
    next_billing_date: string | null;
    next_due_date: string | null;
    notes: string | null;
    card_design: CardDesign | null;
    /** Null berarti mengikuti tipe akun. */
    card_color: CardColor | null;
    logo_url: string | null;
    background_url: string | null;
    archived_at: string | null;
    is_archived: boolean;
    /** Tanggal rekening koran terakhir yang sudah direkonsiliasi. */
    last_reconciled_at: string | null;
    /** Id sesi rekonsiliasi yang masih berjalan untuk akun ini, kalau ada. */
    reconciliation_in_progress_id: number | null;
};

export type AccountFilters = {
    archived: boolean;
};

/**
 * Nominal uang selalu datang dari server sebagai string desimal agar presisi
 * DECIMAL(15,2) tidak hilang saat masuk ke JavaScript (lihat
 * `AccountRequest::accountAttributes`).
 */
export type AccountFormData = {
    name: string;
    type: AccountType;
    initial_balance: string;
    credit_limit: string;
    billing_day: string;
    due_day: string;
    notes: string;
    card_design: CardDesign;
    card_color: CardColor | null;
    logo: File | null;
    background: File | null;
    remove_logo: boolean;
    remove_background: boolean;
};
