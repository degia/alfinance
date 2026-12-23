/** Pesan pertama dari error validasi Inertia, untuk aksi tanpa form. */
export function firstError(errors: Record<string, string>): string {
    return Object.values(errors)[0] ?? 'Permintaan tidak bisa diproses.';
}
