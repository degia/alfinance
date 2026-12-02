<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import SidebarActiveBar from '@/components/SidebarActiveBar.vue';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import type { NavItem } from '@/types';

defineProps<{
    items: NavItem[];
    label?: string;
}>();

const { isCurrentUrl } = useCurrentUrl();
</script>

<template>
    <SidebarGroup class="px-2 py-0">
        <SidebarGroupLabel v-if="label">{{ label }}</SidebarGroupLabel>
        <SidebarActiveBar>
            <!--
              Menu muncul berurutan dari atas saat sidebar pertama dirender,
              mengikuti arah baca sehingga terbaca sebagai daftar yang
              tersusun, bukan blok yang tiba-tiba ada.
            -->
            <SidebarMenu class="motion-stagger">
                <SidebarMenuItem v-for="item in items" :key="item.title">
                    <SidebarMenuButton
                        as-child
                        :is-active="isCurrentUrl(item.href)"
                        :tooltip="item.title"
                    >
                        <Link :href="item.href" :data-nav-href="item.href">
                            <component :is="item.icon" />
                            <span>{{ item.title }}</span>
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarActiveBar>
    </SidebarGroup>
</template>
