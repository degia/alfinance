import type {
    AccountListItem,
    AccountType,
    CardColor,
    CardDesign,
} from '@/types';

/** Urutannya sama dengan `App\Enums\CardDesign`. */
export const cardDesigns: { value: CardDesign; label: string }[] = [
    { value: 'petal', label: 'Kelopak' },
    { value: 'waves', label: 'Ombak' },
    { value: 'facets', label: 'Kristal' },
    { value: 'rings', label: 'Lingkaran' },
    { value: 'kawung', label: 'Batik kawung' },
    { value: 'carbon', label: 'Karbon' },
    { value: 'aurora', label: 'Aurora' },
    { value: 'stripes', label: 'Garis' },
];

export type CardFinish = {
    label: string;
    /** Gradasi logam: gelap, terang, gelap. */
    metal: [string, string, string];
    /** Dua lingkaran di kanan bawah. */
    discs: [string, string];
};

export const cardColors: Record<CardColor, CardFinish> = {
    graphite: {
        label: 'Grafit',
        metal: ['#2f3133', '#75787a', '#3b3d3f'],
        discs: ['#8d9296', '#d5d9dc'],
    },
    gold: {
        label: 'Emas',
        metal: ['#332c20', '#7d6d4c', '#3e3526'],
        discs: ['#a8803a', '#e8c987'],
    },
    blue: {
        label: 'Biru',
        metal: ['#1b2b40', '#4d6f97', '#22354e'],
        discs: ['#2f6fc4', '#8fc1f5'],
    },
    green: {
        label: 'Hijau',
        metal: ['#1b3329', '#4d7d68', '#223f33'],
        discs: ['#2b8a63', '#93d9b8'],
    },
    purple: {
        label: 'Ungu',
        metal: ['#2f2230', '#6f5470', '#3a2a3b'],
        discs: ['#8b3f86', '#dc9fd4'],
    },
    red: {
        label: 'Merah',
        metal: ['#3a171b', '#94434b', '#481d22'],
        discs: ['#b3303c', '#f09a9f'],
    },
    copper: {
        label: 'Tembaga',
        metal: ['#3a2318', '#98654a', '#492c1f'],
        discs: ['#b8653a', '#f0b896'],
    },
    teal: {
        label: 'Toska',
        metal: ['#12333a', '#3f7f89', '#184049'],
        discs: ['#1f8c9b', '#8fdde6'],
    },
};

const colorByType: Record<AccountType, CardColor> = {
    bank: 'graphite',
    saving: 'gold',
    ewallet: 'blue',
    cash: 'green',
    credit_card: 'purple',
};

/** Warna yang dipakai kartu; tanpa pilihan user, mengikuti tipe akunnya. */
export function resolveCardColor(
    color: CardColor | null,
    type: AccountType,
): CardColor {
    return color ?? colorByType[type];
}

/** Motif yang dipakai kartu; akun tanpa motif tetap berbeda satu sama lain. */
export function resolveCardDesign(
    design: CardDesign | null,
    accountId: number,
): CardDesign {
    return design ?? cardDesigns[accountId % cardDesigns.length].value;
}

/** Motif yang paling jarang dipakai, untuk akun baru. */
export function leastUsedDesign(accounts: AccountListItem[]): CardDesign {
    const used = accounts.map((account) =>
        resolveCardDesign(account.card_design, account.id),
    );
    const count = (design: CardDesign): number =>
        used.filter((value) => value === design).length;

    return cardDesigns
        .map(({ value }) => value)
        .reduce((best, design) => (count(design) < count(best) ? design : best));
}
