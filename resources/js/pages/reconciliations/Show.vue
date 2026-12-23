<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowLeftRight,
    Check,
    CircleCheckBig,
    Lock,
    Trash2,
    TrendingDown,
    TrendingUp,
    Undo2,
} from '@lucide/vue';
import AccountIcon from '@/components/AccountIcon.vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useWorkspace } from '@/composables/useWorkspace';
import { formatCurrency, formatDate, formatSignedCurrency } from '@/lib/format';
import {
    complete,
    destroy,
    index,
    mark,
    reopen,
} from '@/routes/reconciliations';
import type {
    Reconciliation,
    ReconciliationRow,
    ReconciliationSummary,
    TransactionCategoryOption,
    TransactionType,
} from '@/types';

defineOptions({
    layout: {
        title: 'Rekonsiliasi',
        description: 'Cocokkan transaksi dengan rekening koran',
    },
});

const props = defineProps<{
    reconciliation: Reconciliation;
    summary: ReconciliationSummary;
    rows: ReconciliationRow[];
    categories: TransactionCategoryOption[];
}>();

const { workspace } = useWorkspace();

const AUTO_CATEGORY = '__auto__';

const adjustmentCategoryId = ref<string>(AUTO_CATEGORY);

/**
 * Sesi yang sudah ditutup hanya bisa dibaca — centangnya terkunci sampai
 * sesinya dibuka kembali, sama seperti aturan di server.
 */
const canEdit = computed(
    () =>
        workspace.value?.role !== 'viewer' &&
        !props.reconciliation.is_completed,
);

const canManage = computed(() => workspace.value?.role !== 'viewer');

const unmatchedIds = computed(() =>
    props.rows.filter((row) => !row.is_matched).map((row) => row.id),
);

const matchedIds = computed(() =>
    props.rows.filter((row) => row.is_matched).map((row) => row.id),
);

const differenceTone = computed(() =>
    props.summary.is_balanced ? 'text-income' : 'text-expense',
);

function setMatched(ids: number[], matched: boolean): void {
    if (ids.length === 0) {
        return;
    }

    router.post(
        mark(props.reconciliation.id).url,
        { transaction_ids: ids, matched },
        { preserveScroll: true },
    );
}

function toggleRow(row: ReconciliationRow): void {
    setMatched([row.id], !row.is_matched);
}

function completeSession(createAdjustment: boolean): void {
    router.post(
        complete(props.reconciliation.id).url,
        {
            create_adjustment: createAdjustment,
            adjustment_category_id:
                adjustmentCategoryId.value === AUTO_CATEGORY
                    ? null
                    : Number(adjustmentCategoryId.value),
        },
        { preserveScroll: true },
    );
}

function reopenSession(): void {
    if (
        window.confirm(
            'Buka kembali sesi ini? Transaksi penyesuaiannya akan dihapus dan saldo akun kembali seperti sebelum sesi ditutup.',
        )
    ) {
        router.post(
            reopen(props.reconciliation.id).url,
            {},
            { preserveScroll: true },
        );
    }
}

function discardSession(): void {
    if (
        window.confirm(
            'Batalkan sesi ini? Centang yang sudah dibuat hilang, tapi tidak ada transaksi maupun saldo yang berubah.',
        )
    ) {
        router.delete(destroy(props.reconciliation.id).url);
    }
}

function typeIcon(type: TransactionType) {
    if (type === 'income') {
        return TrendingUp;
    }

    if (type === 'transfer') {
        return ArrowLeftRight;
    }

    return TrendingDown;
}
</script>

<template>
    <Head title="Rekonsiliasi" />

    <div class="flex flex-col gap-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                :title="`Rekonsiliasi ${reconciliation.account.name ?? ''}`"
                :description="`Rekening koran per ${formatDate(reconciliation.statement_date)}. Centang transaksi yang benar-benar muncul di mutasi bank.`"
            />

            <Button :as-child="true" variant="ghost">
                <Link :href="index().url">
                    <ArrowLeft class="size-4" />
                    Semua sesi
                </Link>
            </Button>
        </div>

        <Card class="rounded-2xl border-0 shadow-neu-flat">
            <CardContent class="flex flex-wrap items-center gap-4">
                <span
                    class="grid size-10 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary"
                >
                    <AccountIcon
                        :icon="reconciliation.account.type_icon ?? 'wallet'"
                    />
                </span>
                <div class="min-w-0 flex-1">
                    <p class="truncate font-medium">
                        {{ reconciliation.account.name }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{ reconciliation.account.type_label }}
                        <template v-if="reconciliation.notes">
                            · {{ reconciliation.notes }}
                        </template>
                    </p>
                </div>

                <Badge
                    :variant="
                        reconciliation.is_completed ? 'secondary' : 'outline'
                    "
                >
                    <Lock v-if="reconciliation.is_completed" class="size-3" />
                    {{ reconciliation.status_label }}
                </Badge>
            </CardContent>
        </Card>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <Card class="rounded-2xl border-0 shadow-neu-flat">
                <CardContent>
                    <p
                        class="text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        Saldo awal sesi
                    </p>
                    <p class="mt-1 text-xl font-semibold tabular-nums">
                        {{ formatCurrency(summary.opening_balance) }}
                    </p>
                </CardContent>
            </Card>

            <Card class="rounded-2xl border-0 shadow-neu-flat">
                <CardContent>
                    <p
                        class="text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        Tercocokkan ({{ summary.matched_count }})
                    </p>
                    <p class="mt-1 text-xl font-semibold tabular-nums">
                        {{ formatSignedCurrency(summary.cleared_total) }}
                    </p>
                </CardContent>
            </Card>

            <Card class="rounded-2xl border-0 shadow-neu-flat">
                <CardContent>
                    <p
                        class="text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        Saldo menurut bank
                    </p>
                    <p class="mt-1 text-xl font-semibold tabular-nums">
                        {{ formatCurrency(summary.statement_balance) }}
                    </p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        Hasil rekonsiliasi
                        {{ formatCurrency(summary.reconciled_balance) }}
                    </p>
                </CardContent>
            </Card>

            <Card class="rounded-2xl border-0 shadow-neu-flat">
                <CardContent>
                    <p
                        class="text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        Selisih
                    </p>
                    <p
                        class="mt-1 text-xl font-semibold tabular-nums"
                        :class="differenceTone"
                    >
                        {{ formatCurrency(summary.difference) }}
                    </p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        {{
                            summary.is_balanced
                                ? 'Sudah cocok'
                                : `${summary.unmatched_count} transaksi belum dicentang`
                        }}
                    </p>
                </CardContent>
            </Card>
        </div>

        <Card v-if="canEdit" class="rounded-2xl border-0 shadow-neu-flat">
            <CardContent class="flex flex-col gap-4">
                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        variant="ghost"
                        size="sm"
                        :disabled="unmatchedIds.length === 0"
                        @click="setMatched(unmatchedIds, true)"
                    >
                        <Check class="size-4" />
                        Centang semua ({{ unmatchedIds.length }})
                    </Button>
                    <Button
                        variant="ghost"
                        size="sm"
                        :disabled="matchedIds.length === 0"
                        @click="setMatched(matchedIds, false)"
                    >
                        <Undo2 class="size-4" />
                        Lepas semua
                    </Button>
                </div>

                <div
                    v-if="summary.is_balanced"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-income/10 p-4"
                >
                    <p class="text-sm">
                        Saldo sudah cocok dengan rekening koran. Menutup sesi
                        akan mengunci
                        {{ summary.matched_count }} transaksi di dalamnya.
                    </p>
                    <Button
                        class="w-full sm:w-auto"
                        @click="completeSession(false)"
                    >
                        <CircleCheckBig class="size-4" />
                        Selesaikan
                    </Button>
                </div>

                <div v-else class="flex flex-col gap-3 rounded-xl bg-muted p-4">
                    <p class="text-sm">
                        Masih ada selisih
                        <span class="font-semibold tabular-nums">
                            {{ formatCurrency(summary.difference) }}
                        </span>
                        . Cocokkan sisa transaksinya, atau tutup selisih ini
                        dengan satu transaksi penyesuaian pada akun
                        {{ reconciliation.account.name }}.
                    </p>

                    <div
                        class="grid gap-3 md:grid-cols-[1fr_auto] md:items-end"
                    >
                        <div class="grid gap-2">
                            <Label for="adjustment-category">
                                Kategori penyesuaian
                            </Label>
                            <Select v-model="adjustmentCategoryId">
                                <SelectTrigger
                                    id="adjustment-category"
                                    class="w-full shadow-neu-inset"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem :value="AUTO_CATEGORY">
                                        Otomatis (Penyesuaian Rekonsiliasi)
                                    </SelectItem>
                                    <SelectItem
                                        v-for="category in categories"
                                        :key="category.id"
                                        :value="String(category.id)"
                                        :class="
                                            category.parent_id === null
                                                ? ''
                                                : 'pl-6'
                                        "
                                    >
                                        {{ category.name }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <Button
                            class="w-full md:w-auto"
                            @click="completeSession(true)"
                        >
                            <CircleCheckBig class="size-4" />
                            Buat penyesuaian & selesaikan
                        </Button>
                    </div>
                </div>
            </CardContent>
        </Card>

        <Card
            v-if="reconciliation.is_completed"
            class="rounded-2xl border-0 shadow-neu-flat"
        >
            <CardContent
                class="flex flex-wrap items-center justify-between gap-3"
            >
                <p class="text-sm text-muted-foreground">
                    Sesi ini ditutup
                    {{ formatDate(reconciliation.completed_at) }}.
                    <template v-if="reconciliation.adjustment">
                        Selisihnya ditutup dengan transaksi penyesuaian
                        {{ formatCurrency(reconciliation.adjustment.amount) }}.
                    </template>
                    Transaksi di dalamnya terkunci sampai sesi dibuka kembali.
                </p>

                <Button v-if="canManage" variant="ghost" @click="reopenSession">
                    <Undo2 class="size-4" />
                    Buka kembali
                </Button>
            </CardContent>
        </Card>

        <div
            v-if="rows.length === 0"
            class="rounded-2xl border border-dashed p-10 text-center text-sm text-muted-foreground"
        >
            Tidak ada transaksi yang bisa dicocokkan sampai tanggal rekening
            koran ini.
        </div>

        <Card v-else class="rounded-2xl border-0 py-0 shadow-neu-flat">
            <CardContent class="p-0">
                <div class="divide-y md:hidden">
                    <div
                        v-for="row in rows"
                        :key="`mobile-${row.id}`"
                        class="flex items-start gap-3 px-4 py-3"
                        :class="row.is_matched ? 'bg-accent/40' : ''"
                    >
                        <Checkbox
                            :model-value="row.is_matched"
                            :disabled="!canEdit"
                            :aria-label="`Tandai transaksi ${row.occurred_at} sebagai cocok`"
                            class="mt-1"
                            @update:model-value="toggleRow(row)"
                        />
                        <div class="min-w-0 flex-1">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="line-clamp-2 text-sm font-medium">
                                        {{ row.note ?? '—' }}
                                    </p>
                                    <p
                                        class="mt-0.5 text-xs text-muted-foreground"
                                    >
                                        {{ formatDate(row.occurred_at) }}
                                        <template v-if="row.category">
                                            · {{ row.category.name }}
                                        </template>
                                    </p>
                                    <p
                                        v-if="row.counterparty"
                                        class="truncate text-xs text-muted-foreground"
                                    >
                                        Transfer · {{ row.counterparty }}
                                    </p>
                                </div>
                                <div class="shrink-0 text-right">
                                    <p
                                        class="text-sm font-medium whitespace-nowrap tabular-nums"
                                        :class="
                                            Number(row.signed_amount) >= 0
                                                ? 'text-income'
                                                : 'text-expense'
                                        "
                                    >
                                        {{
                                            formatSignedCurrency(
                                                row.signed_amount,
                                            )
                                        }}
                                    </p>
                                    <Badge
                                        v-if="row.is_adjustment"
                                        variant="outline"
                                        class="mt-1 text-2xs"
                                    >
                                        Penyesuaian
                                    </Badge>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="hidden overflow-x-auto md:block">
                    <table class="w-full min-w-3xl text-sm">
                        <thead>
                            <tr
                                class="border-b text-left text-xs text-muted-foreground"
                            >
                                <th class="w-12 px-4 py-3 font-medium">
                                    Cocok
                                </th>
                                <th class="px-4 py-3 font-medium">Tanggal</th>
                                <th class="px-4 py-3 font-medium">Catatan</th>
                                <th class="px-4 py-3 font-medium">Kategori</th>
                                <th class="px-4 py-3 text-right font-medium">
                                    Nominal
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="row in rows"
                                :key="row.id"
                                class="border-b last:border-0"
                                :class="row.is_matched ? 'bg-accent/40' : ''"
                            >
                                <td class="px-4 py-3">
                                    <Checkbox
                                        :model-value="row.is_matched"
                                        :disabled="!canEdit"
                                        :aria-label="`Tandai transaksi ${row.occurred_at} sebagai cocok`"
                                        @update:model-value="toggleRow(row)"
                                    />
                                </td>
                                <td
                                    class="px-4 py-3 whitespace-nowrap tabular-nums"
                                >
                                    {{ formatDate(row.occurred_at) }}
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex items-center gap-2">
                                        <component
                                            :is="typeIcon(row.type)"
                                            class="size-4 shrink-0"
                                            :class="
                                                Number(row.signed_amount) >= 0
                                                    ? 'text-income'
                                                    : 'text-expense'
                                            "
                                        />
                                        <div class="min-w-0">
                                            <p class="line-clamp-1">
                                                {{ row.note ?? '—' }}
                                            </p>
                                            <p
                                                v-if="row.counterparty"
                                                class="truncate text-xs text-muted-foreground"
                                            >
                                                Transfer ·
                                                {{ row.counterparty }}
                                            </p>
                                        </div>
                                        <Badge
                                            v-if="row.is_adjustment"
                                            variant="outline"
                                            class="shrink-0 text-2xs"
                                        >
                                            Penyesuaian
                                        </Badge>
                                    </div>
                                </td>
                                <td class="px-4 py-3">
                                    <p v-if="row.category" class="truncate">
                                        {{ row.category.name }}
                                    </p>
                                    <p v-else class="text-muted-foreground">
                                        —
                                    </p>
                                </td>
                                <td
                                    class="px-4 py-3 text-right font-medium whitespace-nowrap tabular-nums"
                                    :class="
                                        Number(row.signed_amount) >= 0
                                            ? 'text-income'
                                            : 'text-expense'
                                    "
                                >
                                    {{
                                        formatSignedCurrency(row.signed_amount)
                                    }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </CardContent>
        </Card>

        <div v-if="canEdit" class="flex justify-end">
            <Button
                variant="ghost"
                size="sm"
                class="text-muted-foreground"
                @click="discardSession"
            >
                <Trash2 class="size-4" />
                Batalkan sesi ini
            </Button>
        </div>
    </div>
</template>
