<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import {
    formatCurrency,
    formatCurrencyPrecise,
    formatSignedCurrency,
    toNumber,
} from '@/lib/format';
import { easeOut, motionDuration, prefersReducedMotion } from '@/lib/motion';

/**
 * Angka yang menghitung naik saat pertama tampil dan saat nilainya berubah.
 *
 * Dipakai untuk nominal ringkasan (KPI dashboard, saldo akun, total
 * rekonsiliasi). Nilai akhir selalu diformat lewat helper di
 * `resources/js/lib/format.ts`, jadi tidak ada format angka yang menyimpang:
 * yang dianimasikan hanya angka mentahnya, bukan string-nya.
 *
 * Angka hasil animasi ditandai `aria-hidden` dan nilai final diumumkan
 * sekali lewat elemen `sr-only`, supaya pembaca layar tidak membacakan
 * puluhan nilai antara.
 */

type NumberFormat = 'currency' | 'signed-currency' | 'precise-currency' | 'plain';

const props = withDefaults(
    defineProps<{
        value: number | string | null | undefined;
        format?: NumberFormat;
        /** Angka di belakang koma untuk format `plain`. */
        fractionDigits?: number;
        /** Teks yang ditempel setelah angka, mis. `%` atau ` transaksi`. */
        suffix?: string;
    }>(),
    {
        format: 'currency',
        fractionDigits: 0,
        suffix: '',
    },
);

const target = () => toNumber(props.value) ?? 0;

const displayed = ref(target());
let frame: number | null = null;

function render(amount: number): string {
    switch (props.format) {
        case 'signed-currency':
            return formatSignedCurrency(amount);
        case 'precise-currency':
            return formatCurrencyPrecise(amount);
        case 'plain':
            return new Intl.NumberFormat('id-ID', {
                minimumFractionDigits: props.fractionDigits,
                maximumFractionDigits: props.fractionDigits,
            }).format(amount);
        default:
            return formatCurrency(amount);
    }
}

function stop(): void {
    if (frame !== null) {
        cancelAnimationFrame(frame);
        frame = null;
    }
}

function animateTo(next: number): void {
    stop();

    const from = displayed.value;

    if (prefersReducedMotion() || from === next) {
        displayed.value = next;

        return;
    }

    const duration = motionDuration('--motion-slower');
    const startedAt = performance.now();

    const step = (now: number) => {
        const progress = Math.min((now - startedAt) / duration, 1);

        displayed.value = from + (next - from) * easeOut(progress);

        if (progress < 1) {
            frame = requestAnimationFrame(step);

            return;
        }

        // Dikunci ke nilai persis supaya pembulatan rAF tidak menyisakan
        // selisih satu rupiah di angka akhir.
        displayed.value = next;
        frame = null;
    };

    frame = requestAnimationFrame(step);
}

// Mulai dari nol agar kemunculan pertama ikut terhitung naik.
displayed.value = 0;
animateTo(target());

watch(() => props.value, () => animateTo(target()));

onBeforeUnmount(stop);
</script>

<template>
    <span class="tabular-nums">
        <span aria-hidden="true">{{ render(displayed) }}{{ suffix }}</span>
        <span class="sr-only">{{ render(target()) }}{{ suffix }}</span>
    </span>
</template>
