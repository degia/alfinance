import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, watch } from 'vue';

/** Jeda antar muat ulang selama data masih dihitung ulang di server. */
const INTERVAL_MS = 1500;

/**
 * Batas muat ulang beruntun, supaya halaman tidak terus meminta data kalau
 * antrean di server sedang mati.
 */
const MAX_ATTEMPTS = 20;

/**
 * Muat ulang props halaman di belakang layar selama `isStale()` bernilai true,
 * dan sekali setiap tab kembali dilihat (mis. transaksi dicatat dari HP
 * sementara dashboard terbuka di laptop).
 *
 * `pause()` dipanggil sebelum halaman berpindah periode: tanpa itu, jawaban
 * muat ulang untuk periode lama bisa datang belakangan dan menimpa yang baru.
 */
export function useAutoRefresh(isStale: () => boolean): {
    pause: () => void;
    resume: () => void;
} {
    let timer: ReturnType<typeof setTimeout> | null = null;
    let cancelRequest: (() => void) | null = null;
    let attempts = 0;
    let paused = false;

    function clearTimer(): void {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }

    function reload(): void {
        clearTimer();

        if (paused || cancelRequest !== null) {
            return;
        }

        router.reload({
            showProgress: false,
            onCancelToken: (token) => {
                cancelRequest = token.cancel;
            },
            onFinish: () => {
                cancelRequest = null;
                schedule();
            },
        });
    }

    function schedule(): void {
        clearTimer();

        if (!isStale()) {
            attempts = 0;

            return;
        }

        if (paused || document.hidden || attempts >= MAX_ATTEMPTS) {
            return;
        }

        attempts++;
        timer = setTimeout(reload, INTERVAL_MS);
    }

    function pause(): void {
        paused = true;
        clearTimer();
        cancelRequest?.();
        cancelRequest = null;
    }

    function resume(): void {
        paused = false;
        attempts = 0;
        schedule();
    }

    function onVisibilityChange(): void {
        if (document.hidden) {
            clearTimer();

            return;
        }

        attempts = 0;
        reload();
    }

    onMounted(() => {
        document.addEventListener('visibilitychange', onVisibilityChange);
        schedule();
    });

    onBeforeUnmount(() => {
        document.removeEventListener('visibilitychange', onVisibilityChange);
        pause();
    });

    watch(isStale, schedule);

    return { pause, resume };
}
