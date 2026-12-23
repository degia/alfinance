<script setup lang="ts">
import { ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    Archive,
    ArchiveRestore,
    Pencil,
    Plus,
    Scale,
    Wallet,
} from '@lucide/vue';
import AccountCard from '@/components/AccountCard.vue';
import AccountFormDialog from '@/components/AccountFormDialog.vue';
import AnimatedNumber from '@/components/AnimatedNumber.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { formatCurrency, formatDate } from '@/lib/format';
import { archive, index, restore } from '@/routes/accounts';
import {
    index as reconciliationsIndex,
    show as reconciliationShow,
} from '@/routes/reconciliations';
import type { AccountFilters, AccountListItem } from '@/types';

defineOptions({
    layout: {
        title: 'Akun',
        description: 'Kelola kas, rekening, e-wallet, dan kartu kredit',
    },
});

const props = defineProps<{
    accounts: AccountListItem[];
    filters: AccountFilters;
    totalBalance: string;
}>();

const page = usePage();

const dialogOpen = ref(false);
/** Akun yang sedang diubah; null berarti menambah akun baru. */
const editing = ref<AccountListItem | null>(null);

function openForm(account: AccountListItem | null): void {
    editing.value = account;
    dialogOpen.value = true;
}

function archiveAccount(account: AccountListItem): void {
    router.post(archive(account.id).url, {}, { preserveScroll: true });
}

function restoreAccount(account: AccountListItem): void {
    router.post(restore(account.id).url, {}, { preserveScroll: true });
}

function setFilter(archived: boolean): void {
    router.get(
        index.url({ query: { archived: archived ? '1' : undefined } }),
        {},
        { preserveScroll: true, replace: true },
    );
}

function creditTone(percent: number): string {
    if (percent >= 80) {
        return 'bg-destructive';
    }

    if (percent >= 50) {
        return 'bg-warning';
    }

    return 'bg-primary';
}
</script>

<template>
    <Head title="Akun" />

    <div class="flex flex-col gap-6">
        <Heading
            title="Akun"
            description="Setiap akun punya saldo sendiri. Kartu kredit dicatat sebagai liabilitas."
        />

        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <Button
                    :variant="filters.archived ? 'ghost' : 'secondary'"
                    :class="filters.archived ? 'shadow-neu-pressed-sm' : ''"
                    @click="setFilter(false)"
                >
                    Aktif
                </Button>
                <Button
                    :variant="filters.archived ? 'secondary' : 'ghost'"
                    :class="filters.archived ? 'shadow-neu-pressed-sm' : ''"
                    @click="setFilter(true)"
                >
                    Diarsipkan
                </Button>
            </div>

            <div class="flex items-center gap-3">
                <Button
                    size="icon"
                    aria-label="Tambah akun"
                    title="Tambah akun"
                    @click="openForm(null)"
                >
                    <Plus class="size-5" />
                </Button>
                <Card class="rounded-2xl border-0 shadow-neu-flat">
                    <CardContent class="flex items-center gap-2">
                        <Wallet class="size-4 text-primary" />
                        <span class="text-xs text-muted-foreground"
                            >Total saldo</span
                        >
                        <span class="text-sm font-semibold">
                            <AnimatedNumber :value="totalBalance" />
                        </span>
                    </CardContent>
                </Card>
            </div>
        </div>

        <AccountFormDialog
            v-model:open="dialogOpen"
            :account="editing"
            :accounts="accounts"
            :holder="page.props.auth.user?.name ?? ''"
        />

        <div
            v-if="accounts.length === 0"
            class="rounded-2xl border border-dashed p-10 text-center text-sm text-muted-foreground"
        >
            {{
                filters.archived
                    ? 'Belum ada akun yang diarsipkan.'
                    : 'Belum ada akun. Tekan tombol + untuk menambahkan kas atau rekening pertamamu.'
            }}
        </div>

        <!--
            Lebar kartu tetap 340px di semua perangkat; hanya layar yang lebih
            sempit dari itu yang mengecilkannya.
        -->
        <ul
            class="motion-stagger grid grid-cols-[repeat(auto-fill,minmax(min(100%,340px),340px))] justify-center gap-x-6 gap-y-8 sm:justify-start"
        >
            <li
                v-for="account in accounts"
                :key="account.id"
                class="flex min-w-0 flex-col gap-3"
            >
                <AccountCard
                    :account="account"
                    :holder="page.props.auth.user?.name ?? ''"
                />

                    <div
                        v-if="account.is_credit && account.credit_limit"
                        class="grid gap-2"
                    >
                        <div class="flex items-center justify-between text-xs">
                            <span class="text-muted-foreground">
                                Limit terpakai
                            </span>
                            <span class="tabular-nums">
                                {{ account.credit_usage_percent ?? 0 }}%
                            </span>
                        </div>
                        <div class="neu-inset h-2 rounded-full">
                            <div
                                class="neu-progress h-2 rounded-full"
                                :class="
                                    creditTone(
                                        account.credit_usage_percent ?? 0,
                                    )
                                "
                                :style="{
                                    width: `${Math.min(account.credit_usage_percent ?? 0, 100)}%`,
                                }"
                            />
                        </div>
                        <p class="text-xs text-muted-foreground">
                            Tersisa
                            {{
                                formatCurrency(account.available_credit ?? '0')
                            }}
                            dari
                            {{ formatCurrency(account.credit_limit) }}
                        </p>
                    </div>

                    <dl
                        v-if="account.is_credit"
                        class="grid grid-cols-2 gap-2 text-xs"
                    >
                        <div>
                            <dt class="text-muted-foreground">
                                Tagihan berikutnya
                            </dt>
                            <dd>
                                {{ formatDate(account.next_billing_date) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Jatuh tempo</dt>
                            <dd>{{ formatDate(account.next_due_date) }}</dd>
                        </div>
                    </dl>

                    <div class="flex items-center justify-end gap-1">
                        <Button
                            v-if="!account.is_archived"
                            :as-child="true"
                            variant="ghost"
                            size="sm"
                            :aria-label="
                                account.reconciliation_in_progress_id
                                    ? 'Lanjutkan rekonsiliasi'
                                    : 'Rekonsiliasi akun'
                            "
                        >
                            <Link
                                :href="
                                    account.reconciliation_in_progress_id
                                        ? reconciliationShow(
                                              account.reconciliation_in_progress_id,
                                          ).url
                                        : reconciliationsIndex().url
                                "
                            >
                                <Scale class="size-4" />
                                {{
                                    account.reconciliation_in_progress_id
                                        ? 'Lanjutkan'
                                        : 'Rekonsiliasi'
                                }}
                            </Link>
                        </Button>

                        <Button
                            variant="ghost"
                            size="sm"
                            aria-label="Ubah akun"
                            @click="openForm(account)"
                        >
                            <Pencil class="size-4" />
                        </Button>

                        <Button
                            v-if="account.is_archived"
                            variant="ghost"
                            size="sm"
                            aria-label="Pulihkan akun"
                            @click="restoreAccount(account)"
                        >
                            <ArchiveRestore class="size-4" />
                        </Button>
                        <Button
                            v-else
                            variant="ghost"
                            size="sm"
                            class="text-muted-foreground"
                            aria-label="Arsipkan akun"
                            @click="archiveAccount(account)"
                        >
                            <Archive class="size-4" />
                        </Button>
                    </div>
            </li>
        </ul>

        <p class="text-xs text-muted-foreground">
            Akun yang diarsipkan tidak bisa dipilih saat mencatat transaksi,
            tetapi seluruh riwayatnya tetap tersimpan dan bisa dipulihkan kapan
            saja lewat tab Diarsipkan.
        </p>
    </div>
</template>
