/**
 * Helper motion sisi JavaScript.
 *
 * Durasi dan easing tetap tinggal di `resources/css/app.css` (token
 * `--motion-*` / `--ease-neu-*`); modul ini hanya menyediakan hal-hal yang
 * tidak bisa diungkapkan lewat CSS saja: indeks stagger untuk daftar
 * dinamis, pembacaan token durasi untuk animasi berbasis rAF, dan deteksi
 * `prefers-reduced-motion`.
 */

import type { CSSProperties } from 'vue';

/**
 * Batas default jumlah item yang ikut di-stagger.
 *
 * Tanpa batas, baris ke-80 sebuah tabel baru muncul setelah 3+ detik. Dengan
 * cap, item setelah batas memakai delay yang sama dengan item terakhir
 * sehingga daftar panjang tetap selesai cepat tapi tetap terasa mengalir.
 */
const DEFAULT_STAGGER_CAP = 8;

/**
 * Style inline untuk satu item daftar yang dianimasikan berurutan.
 *
 * Dipakai bersama kelas `.motion-stagger` pada elemen induk:
 *
 * ```vue
 * <tbody class="motion-stagger">
 *   <tr v-for="(row, i) in rows" :style="staggerStyle(i)">
 * </tbody>
 * ```
 */
export function staggerStyle(
    index: number,
    cap: number = DEFAULT_STAGGER_CAP,
): CSSProperties {
    return {
        '--motion-index': Math.min(Math.max(index, 0), cap),
    } as CSSProperties;
}

/**
 * True bila pengguna meminta pengurangan gerakan lewat setelan OS.
 *
 * CSS sudah menangani animasi deklaratif lewat media query di `app.css`;
 * fungsi ini untuk animasi yang digerakkan JavaScript (count-up angka),
 * yang tidak tersentuh media query.
 */
export function prefersReducedMotion(): boolean {
    if (typeof window === 'undefined' || !window.matchMedia) {
        return false;
    }

    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/**
 * Baca token durasi motion (ms) dari CSS, supaya animasi JavaScript memakai
 * skala waktu yang sama dengan animasi CSS.
 */
export function motionDuration(
    token:
        | '--motion-fast'
        | '--motion-base'
        | '--motion-slow'
        | '--motion-slower',
): number {
    const fallbacks: Record<string, number> = {
        '--motion-fast': 150,
        '--motion-base': 200,
        '--motion-slow': 300,
        '--motion-slower': 450,
    };

    const fallback = fallbacks[token] ?? 300;

    if (typeof window === 'undefined') {
        return fallback;
    }

    const parsed = Number.parseFloat(
        window
            .getComputedStyle(document.documentElement)
            .getPropertyValue(token),
    );

    return Number.isFinite(parsed) && parsed > 0 ? parsed : fallback;
}

/**
 * Easing yang dipakai animasi masuk (`--ease-neu-out`) dalam bentuk fungsi,
 * untuk interpolasi manual di `requestAnimationFrame`.
 *
 * Ini pendekatan `cubic-bezier(0.16, 1, 0.3, 1)` — cepat di awal lalu
 * mendarat perlahan. Memakai bentuk polinomial alih-alih solver bezier
 * karena selisihnya tidak terlihat mata pada durasi < 1 detik.
 */
export function easeOut(progress: number): number {
    const clamped = Math.min(Math.max(progress, 0), 1);

    return 1 - Math.pow(1 - clamped, 4);
}
