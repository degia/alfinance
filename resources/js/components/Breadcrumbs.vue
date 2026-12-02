<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@/components/ui/breadcrumb';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

type Props = {
    breadcrumbs: BreadcrumbItemType[];
};

const props = defineProps<Props>();

/**
 * Header tidak ikut di-mount ulang saat navigasi Inertia, jadi animasi masuk
 * breadcrumb tidak akan terpicu sendiri. Kunci dari isi trail-nya membuat
 * daftar dirender ulang — dan ikut bergeser masuk — setiap kali jalurnya
 * benar-benar berubah.
 */
const trailKey = computed(() =>
    props.breadcrumbs.map((item) => item.title).join('/'),
);
</script>

<template>
    <Breadcrumb>
        <BreadcrumbList :key="trailKey" class="motion-slide">
            <template v-for="(item, index) in breadcrumbs" :key="index">
                <BreadcrumbItem>
                    <template v-if="index === breadcrumbs.length - 1">
                        <BreadcrumbPage>{{ item.title }}</BreadcrumbPage>
                    </template>
                    <template v-else>
                        <BreadcrumbLink as-child>
                            <Link :href="item.href">{{ item.title }}</Link>
                        </BreadcrumbLink>
                    </template>
                </BreadcrumbItem>
                <BreadcrumbSeparator v-if="index !== breadcrumbs.length - 1" />
            </template>
        </BreadcrumbList>
    </Breadcrumb>
</template>
