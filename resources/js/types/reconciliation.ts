import type { TransactionType } from './transaction';

export type ReconciliationStatus = 'in_progress' | 'completed';

/**
 * Nominal uang selalu datang dari server sebagai string desimal agar presisi
 * DECIMAL(15,2) tidak hilang saat masuk ke JavaScript.
 */
export type Reconciliation = {
    id: number;
    status: ReconciliationStatus;
    status_label: string;
    is_completed: boolean;
    statement_date: string;
    /** Titik awal yang disepakati: saldo akhir sesi sebelumnya. */
    opening_balance: string;
    /** Saldo akhir menurut bank, diketik user saat memulai sesi. */
    statement_balance: string;
    /** Terisi hanya setelah sesi ditutup; selama berjalan dihitung live. */
    cleared_total: string | null;
    difference: string | null;
    notes: string | null;
    completed_at: string | null;
    account: {
        id: number;
        name: string | null;
        type_icon: string | null;
        type_label: string | null;
    };
    /** Transaksi penyesuaian yang menutup selisih, kalau ada. */
    adjustment: {
        id: number;
        type: TransactionType;
        amount: string;
    } | null;
};

/**
 * Angka ringkasan sesi yang sedang dibuka. Dihitung server dari baris lembar
 * kerja yang sama dengan tabelnya, jadi tidak pernah berbeda dengan apa yang
 * terlihat.
 */
export type ReconciliationSummary = {
    opening_balance: string;
    cleared_total: string;
    /** `opening_balance + cleared_total`. */
    reconciled_balance: string;
    statement_balance: string;
    /** `statement_balance - reconciled_balance`. Nol berarti sudah cocok. */
    difference: string;
    matched_count: number;
    unmatched_count: number;
    is_balanced: boolean;
};

/**
 * Satu baris lembar kerja. `signed_amount` sudah dihitung dari sudut pandang
 * akun yang sedang direkonsiliasi: transfer masuk bertanda positif walaupun
 * tipenya `transfer`.
 */
export type ReconciliationRow = {
    id: number;
    type: TransactionType;
    type_label: string;
    amount: string;
    signed_amount: string;
    note: string | null;
    occurred_at: string;
    is_matched: boolean;
    is_transfer: boolean;
    /** Akun lawan sebuah transfer, dari sisi akun yang direkonsiliasi. */
    counterparty: string | null;
    category: { id: number; name: string; color: string } | null;
    is_adjustment: boolean;
};

/**
 * Status rekonsiliasi sebuah akun di halaman daftar.
 */
export type ReconciliationAccount = {
    id: number;
    name: string;
    type: string;
    type_label: string;
    type_icon: string;
    cached_balance: string;
    last_reconciled_at: string | null;
    /** Id sesi yang masih berjalan, atau null kalau tidak ada. */
    in_progress_id: number | null;
    unreconciled_count: number;
};

export type ReconciliationFormData = {
    account_id: number | '';
    statement_date: string;
    statement_balance: string;
    notes: string;
};
