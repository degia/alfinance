<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useHttp } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { toast } from 'vue-sonner';
import CategoryIcon from '@/components/CategoryIcon.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { categoryPalette } from '@/lib/categories';
import { store } from '@/routes/categories';
import type {
    CategoryFormData,
    CategoryIconOption,
    TransactionCategoryOption,
} from '@/types';

/**
 * Membuat kategori tanpa meninggalkan form yang sedang diisi.
 *
 * Dikirim lewat `useHttp`, bukan kunjungan Inertia, supaya halaman tidak
 * dimuat ulang dan isian form (termasuk berkas lampiran) tetap utuh.
 */
const props = defineProps<{
    open: boolean;
    /** Kategori utama untuk sub-kategori baru; null berarti kategori utama. */
    parent: TransactionCategoryOption | null;
    icons: CategoryIconOption[];
}>();

const emit = defineEmits<{
    'update:open': [open: boolean];
    created: [category: TransactionCategoryOption];
}>();

const form = useHttp<CategoryFormData, { category: TransactionCategoryOption }>(
    { name: '', parent_id: '', icon: 'shapes', color: categoryPalette[0] },
);

const failure = ref<string | null>(null);

const title = computed(() =>
    props.parent === null ? 'Kategori baru' : 'Sub kategori baru',
);

/** Warna induk ikut ditawarkan walau tidak ada di palet bawaan. */
const colors = computed(() =>
    props.parent === null || categoryPalette.includes(props.parent.color)
        ? categoryPalette
        : [props.parent.color, ...categoryPalette],
);

watch(
    () => props.open,
    (open) => {
        if (!open) {
            return;
        }

        form.name = '';
        form.parent_id = props.parent?.id.toString() ?? '';
        form.icon = 'shapes';
        form.color = props.parent?.color ?? categoryPalette[0];
        form.clearErrors();
        failure.value = null;
    },
);

async function submit(): Promise<void> {
    if (form.processing) {
        return;
    }

    failure.value = null;

    try {
        await form.post(store().url, {
            onSuccess: ({ category }) => {
                emit('created', category);
                emit('update:open', false);
                toast.success(`${category.name} berhasil ditambahkan.`);
            },
        });
    } catch {
        // Galat validasi tidak sampai ke sini; ia tampil di field masing-masing.
        failure.value =
            'Kategori gagal disimpan. Periksa koneksi lalu coba lagi.';
    }
}
</script>

<template>
    <Dialog :open="open" @update:open="emit('update:open', $event)">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription>
                    <template v-if="parent">
                        Masuk ke kategori utama {{ parent.name }}.
                    </template>
                    <template v-else>
                        Langsung terpilih di transaksi yang sedang diisi.
                    </template>
                </DialogDescription>
            </DialogHeader>

            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="quick-category-name">Nama</Label>
                    <Input
                        id="quick-category-name"
                        v-model="form.name"
                        required
                        minlength="2"
                        maxlength="60"
                        autocomplete="off"
                        :placeholder="
                            parent ? 'Contoh: Kopi' : 'Contoh: Kesehatan'
                        "
                        class="shadow-neu-inset"
                        :aria-invalid="Boolean(form.errors.name)"
                    />
                    <InputError :message="form.errors.name" />
                    <InputError :message="form.errors.parent_id" />
                </div>

                <div class="grid gap-2">
                    <span id="quick-category-icon" class="text-sm font-medium">
                        Ikon
                    </span>
                    <div
                        role="group"
                        aria-labelledby="quick-category-icon"
                        class="flex flex-wrap gap-2"
                    >
                        <button
                            v-for="icon in icons"
                            :key="icon.value"
                            type="button"
                            class="grid size-9 place-items-center rounded-lg border"
                            :class="
                                form.icon === icon.value
                                    ? 'border-primary bg-primary/10 text-primary'
                                    : 'border-border text-muted-foreground'
                            "
                            :aria-label="icon.label"
                            :title="icon.label"
                            :aria-pressed="form.icon === icon.value"
                            @click="form.icon = icon.value"
                        >
                            <CategoryIcon :icon="icon.value" class="size-4" />
                        </button>
                    </div>
                    <InputError :message="form.errors.icon" />
                </div>

                <div class="grid gap-2">
                    <span id="quick-category-color" class="text-sm font-medium">
                        Warna
                    </span>
                    <div
                        role="group"
                        aria-labelledby="quick-category-color"
                        class="flex flex-wrap gap-2"
                    >
                        <button
                            v-for="color in colors"
                            :key="color"
                            type="button"
                            class="size-8 rounded-full border-2"
                            :class="
                                form.color === color
                                    ? 'border-foreground'
                                    : 'border-transparent'
                            "
                            :style="{ backgroundColor: color }"
                            :aria-label="`Warna ${color}`"
                            :aria-pressed="form.color === color"
                            @click="form.color = color"
                        />
                    </div>
                    <InputError :message="form.errors.color" />
                </div>

                <InputError :message="failure ?? undefined" />

                <DialogFooter>
                    <Button
                        type="button"
                        variant="ghost"
                        @click="emit('update:open', false)"
                    >
                        Batal
                    </Button>
                    <Button
                        type="submit"
                        class="gap-2"
                        :disabled="form.processing"
                    >
                        <Spinner v-if="form.processing" class="size-4" />
                        <Plus v-else class="size-4" />
                        Tambah
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
