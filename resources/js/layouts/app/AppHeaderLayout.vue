<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppContent from '@/components/AppContent.vue';
import AppHeader from '@/components/AppHeader.vue';
import AppShell from '@/components/AppShell.vue';
import { Toaster } from '@/components/ui/sonner';
import type { BreadcrumbItem } from '@/types';

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});

// Lihat catatan di `AppSidebarLayout.vue`: kunci per komponen, bukan URL.
const pageKey = computed(() => usePage().component);
</script>

<template>
    <AppShell variant="header">
        <AppHeader :breadcrumbs="breadcrumbs" />
        <AppContent variant="header">
            <div
                :key="pageKey"
                class="motion-page flex w-full flex-1 flex-col gap-4"
            >
                <slot />
            </div>
        </AppContent>
        <Toaster />
    </AppShell>
</template>
