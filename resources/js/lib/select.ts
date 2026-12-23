/**
 * Nilai item "tanpa pilihan" di select. `SelectItem` menolak string kosong
 * (dipakai untuk mengosongkan pilihan), sehingga item bernilai '' tidak pernah
 * muncul di daftar.
 */
export const NONE = '__none__';

/** Nilai form ('' = tidak dipilih) ke nilai select. */
export function toSelect(value: string): string {
    return value === '' ? NONE : value;
}

/** Kebalikan `toSelect`, supaya server tetap menerima '' seperti biasa. */
export function fromSelect(value: unknown): string {
    return value === NONE ? '' : String(value ?? '');
}
