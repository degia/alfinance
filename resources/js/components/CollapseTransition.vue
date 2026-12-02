<script setup lang="ts">
import { motionDuration } from '@/lib/motion';

/**
 * Transisi buka/tutup untuk panel yang tingginya tidak diketahui (form
 * inline, filter lanjutan, detail baris).
 *
 * Tinggi `auto` tidak bisa dianimasikan lewat CSS murni, jadi hook di sini
 * mengukur `scrollHeight` sesaat lalu melepasnya kembali ke `auto` setelah
 * animasi selesai — dengan begitu isi panel tetap bisa tumbuh (mis. muncul
 * pesan error) tanpa terpotong.
 *
 * Durasi dibaca dari token `--motion-base`, bukan ditulis literal, supaya
 * seragam dengan transisi lain.
 */

function beforeEnter(element: Element): void {
    const el = element as HTMLElement;

    el.style.height = '0';
    el.style.opacity = '0';
    el.style.overflow = 'hidden';
}

function enter(element: Element): void {
    const el = element as HTMLElement;
    const duration = motionDuration('--motion-base');

    el.style.transition = `height ${duration}ms var(--ease-neu-out), opacity ${duration}ms var(--ease-neu-out)`;

    // Paksa reflow supaya tinggi 0 di atas benar-benar ter-render lebih dulu.
    void el.offsetHeight;

    el.style.height = `${el.scrollHeight}px`;
    el.style.opacity = '1';
}

function afterEnter(element: Element): void {
    const el = element as HTMLElement;

    el.style.height = '';
    el.style.opacity = '';
    el.style.overflow = '';
    el.style.transition = '';
}

function beforeLeave(element: Element): void {
    const el = element as HTMLElement;

    el.style.height = `${el.scrollHeight}px`;
    el.style.opacity = '1';
    el.style.overflow = 'hidden';
}

function leave(element: Element): void {
    const el = element as HTMLElement;
    const duration = motionDuration('--motion-fast');

    el.style.transition = `height ${duration}ms var(--ease-neu), opacity ${duration}ms var(--ease-neu)`;

    void el.offsetHeight;

    el.style.height = '0';
    el.style.opacity = '0';
}

function afterLeave(element: Element): void {
    afterEnter(element);
}
</script>

<template>
    <Transition
        @before-enter="beforeEnter"
        @enter="enter"
        @after-enter="afterEnter"
        @enter-cancelled="afterEnter"
        @before-leave="beforeLeave"
        @leave="leave"
        @after-leave="afterLeave"
        @leave-cancelled="afterLeave"
    >
        <slot />
    </Transition>
</template>
