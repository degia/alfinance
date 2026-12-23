<script setup lang="ts" generic="T extends string">
import type { Component } from 'vue';
import { Button } from '@/components/ui/button';

/**
 * Pemilih jenis grafik di pojok kartu. Tombolnya hanya ikon, jadi nama
 * jenisnya selalu ada di `aria-label` dan tooltip bawaan browser.
 */
defineProps<{
    /** Nama grafik untuk pembaca layar, mis. "Arus kas bulanan". */
    label: string;
    options: readonly { value: T; label: string; icon: Component }[];
}>();

const model = defineModel<T>({ required: true });
</script>

<template>
    <div
        role="group"
        :aria-label="`Jenis grafik ${label}`"
        class="neu-inset flex shrink-0 items-center gap-1 rounded-lg p-1"
    >
        <Button
            v-for="option in options"
            :key="option.value"
            type="button"
            size="icon"
            class="size-7"
            :variant="option.value === model ? 'default' : 'ghost'"
            :aria-pressed="option.value === model"
            :aria-label="option.label"
            :title="option.label"
            @click="model = option.value"
        >
            <component :is="option.icon" class="size-4" />
        </Button>
    </div>
</template>
