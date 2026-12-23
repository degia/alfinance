import type { Ref } from 'vue';
import { ref, watch } from 'vue';

/**
 * Jenis grafik pilihan user untuk satu kartu, diingat di browser ini.
 *
 * Nilai tersimpan yang tidak dikenal (mis. jenis yang sudah dihapus)
 * diabaikan dan kembali ke `fallback`.
 */
export function useChartType<T extends string>(
    chart: string,
    allowed: readonly T[],
    fallback: T,
): Ref<T> {
    const key = `alfinance:chart-type:${chart}`;

    function read(): T {
        try {
            const stored = window.localStorage.getItem(key);

            return allowed.find((type) => type === stored) ?? fallback;
        } catch {
            // localStorage tidak ada (SSR) atau diblokir (mode privat).
            return fallback;
        }
    }

    const type = ref(read()) as Ref<T>;

    watch(type, (value) => {
        try {
            window.localStorage.setItem(key, value);
        } catch {
            // Pilihan tetap berlaku untuk kunjungan ini.
        }
    });

    return type;
}
