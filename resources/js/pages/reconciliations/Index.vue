<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowRight, Play, Plus, Scale } from '@lucide/vue';
import AccountIcon from '@/components/AccountIcon.vue';
import AnimatedNumber from '@/components/AnimatedNumber.vue';
import CollapseTransition from '@/components/CollapseTransition.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { useWorkspace } from '@/composables/useWorkspace';
import { formatCurrency, formatDate } from '@/lib/format';
import { staggerStyle } from '@/lib/motion';
import { show, store } from '@/routes/reconciliations';
import type {
    Reconciliation,
    ReconciliationAccount,
    ReconciliationFormData,
} from '@/types';

defineOptions({
    layout: {
        title: 'Rekonsiliasi',
        description: 'Cocokkan saldo akun dengan rekening koran',
    },
});

const props = defineProps<{
    accounts: ReconciliationAccount[];
    history: Reconciliation[];
}>();

const { workspace } = useWorkspace();
const canEdit = computed(() => workspace.value?.role !== 'viewer');

const today = new Date().toISOString().slice(0, 10);

const emptyForm = (): ReconciliationFormData => ({
    account_id: '',
    statement_date: today,
    statement_balance: '',
    notes: '',
});

const form = useForm<ReconciliationFormData>(emptyForm());
const showForm = ref(false);

/**
 * Akun yang sudah punya sesi berjalan tidak boleh dipilih lagi — server
 * menolaknya, jadi select-nya pun tidak menawarkannya.
 */
const startableAccounts = computed(() =>
    props.accounts.filter((account) => account.in_progress_id === null),
);

const totalUnreconciled = computed(() =>
    props.accounts.reduce(
        (total, account) => total + account.unreconciled_count,
        0,
    ),
);

/** Kolom aksi hanya ada selama ada sesi yang bisa dilanjutkan. */
const hasRunningSession = computed(() =>
    props.accounts.some((account) => account.in_progress_id !== null),
);

function lastReconciled(account: ReconciliationAccount): string {
    return account.last_reconciled_at
        ? formatDate(account.last_reconciled_at)
        : 'Belum pernah';
}

function startSession(): void {
    form.post(store().url, {
        preserveScroll: true,
        onSuccess: () => {
            form.defaults(emptyForm());
            form.reset();
            showForm.value = false;
        },
    });
}
</script>

<template>
    <Head title="Rekonsiliasi" />

    <div class="flex flex-col gap-6">
        <Heading
            title="Rekonsiliasi"
            description="Bandingkan catatan tiap akun dengan rekening korannya. Sesi yang selesai mengunci transaksi di dalamnya, jadi hasilnya tidak bisa berubah diam-diam."
        />

        <div class="flex flex-wrap items-center justify-between gap-3">
            <Card class="rounded-2xl border-0 shadow-neu-flat">
                <CardContent class="flex items-center gap-2">
                    <Scale class="size-4 text-primary" />
                    <span class="text-xs text-muted-foreground">
                        Belum dicocokkan
                    </span>
                    <span class="text-sm font-semibold tabular-nums">
                        {{ totalUnreconciled }} transaksi
                    </span>
                </CardContent>
            </Card>

            <Button
                v-if="canEdit && startableAccounts.length > 0"
                :variant="showForm ? 'ghost' : 'default'"
                @click="showForm = !showForm"
            >
                <Plus class="size-4" />
                Mulai sesi baru
            </Button>
        </div>

        <CollapseTransition>
        <Card
            v-if="showForm && canEdit"
            class="w-full max-w-3xl rounded-2xl border-0 shadow-neu-flat"
        >
            <CardContent>
                <h3 class="mb-4 text-sm font-semibold">Mulai rekonsiliasi</h3>

                <form
                    class="flex flex-col gap-4"
                    @submit.prevent="startSession"
                >
                    <div class="grid gap-4 md:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="reconcile-account">Akun</Label>
                            <Select v-model="form.account_id">
                                <SelectTrigger
                                    id="reconcile-account"
                                    class="w-full shadow-neu-inset"
                                    :aria-invalid="
                                        Boolean(form.errors.account_id)
                                    "
                                >
                                    <SelectValue placeholder="Pilih akun" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="account in startableAccounts"
                                        :key="account.id"
                                        :value="account.id"
                                    >
                                        {{ account.name }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <InputError :message="form.errors.account_id" />
                        </div>

                        <div class="grid gap-2">
                            <Label for="reconcile-date">
                                Tanggal rekening koran
                            </Label>
                            <Input
                                id="reconcile-date"
                                v-model="form.statement_date"
                                type="date"
                                :max="today"
                                required
                                class="shadow-neu-inset"
                                :aria-invalid="
                                    Boolean(form.errors.statement_date)
                                "
                            />
                            <InputError :message="form.errors.statement_date" />
                        </div>
                    </div>

                    <div class="grid gap-2">
                        <Label for="reconcile-balance">
                            Saldo akhir menurut bank
                        </Label>
                        <Input
                            id="reconcile-balance"
                            v-model="form.statement_balance"
                            inputmode="decimal"
                            required
                            placeholder="Contoh: 4250000"
                            class="shadow-neu-inset"
                            :aria-invalid="
                                Boolean(form.errors.statement_balance)
                            "
                        />
                        <p class="text-xs text-muted-foreground">
                            Angka persis yang tertulis di rekening koran atau
                            aplikasi bank pada tanggal tersebut.
                        </p>
                        <InputError :message="form.errors.statement_balance" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="reconcile-notes">Catatan (opsional)</Label>
                        <Input
                            id="reconcile-notes"
                            v-model="form.notes"
                            maxlength="500"
                            placeholder="mis. mutasi Januari"
                            class="shadow-neu-inset"
                        />
                        <InputError :message="form.errors.notes" />
                    </div>

                    <div class="flex justify-end gap-2">
                        <Button
                            variant="ghost"
                            type="button"
                            @click="showForm = false"
                        >
                            Batal
                        </Button>
                        <Button
                            type="submit"
                            class="gap-2 sm:w-40"
                            :disabled="form.processing"
                        >
                            <Spinner v-if="form.processing" class="size-4" />
                            <Play v-else class="size-4" />
                            Mulai
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>
        </CollapseTransition>

        <div>
            <h3 class="mb-3 text-sm font-semibold">Status per akun</h3>

            <div
                v-if="accounts.length === 0"
                class="rounded-2xl border border-dashed p-10 text-center text-sm text-muted-foreground"
            >
                Belum ada akun aktif. Tambahkan akun dulu sebelum
                merekonsiliasi.
            </div>

            <Card v-else class="rounded-2xl border-0 py-0 shadow-neu-flat">
                <CardContent class="overflow-x-auto p-0">
                    <!-- Di layar HP kolom lainnya pindah ke bawah nama
                         dan saldo supaya tabel tidak perlu digeser. -->
                    <table class="w-full text-sm">
                        <thead>
                            <tr
                                class="border-b text-left text-xs text-muted-foreground"
                            >
                                <th class="px-4 py-3 font-medium">Akun</th>
                                <th class="px-4 py-3 text-right font-medium">
                                    Saldo tercatat
                                </th>
                                <th
                                    class="hidden px-4 py-3 font-medium md:table-cell"
                                >
                                    Terakhir cocok
                                </th>
                                <th
                                    class="hidden px-4 py-3 text-right font-medium md:table-cell"
                                >
                                    Belum dicocokkan
                                </th>
                                <th
                                    v-if="hasRunningSession"
                                    class="hidden px-4 py-3 text-right font-medium md:table-cell"
                                >
                                    Aksi
                                </th>
                            </tr>
                        </thead>
                        <tbody class="motion-stagger">
                            <tr
                                v-for="(account, index) in accounts"
                                :key="account.id"
                                class="border-b last:border-0"
                                :style="staggerStyle(index)"
                            >
                                <td class="px-4 py-3">
                                    <div class="flex items-center gap-3">
                                        <AccountIcon
                                            :icon="account.type_icon"
                                            class="size-4 shrink-0 text-primary"
                                        />
                                        <div class="min-w-0">
                                            <p
                                                class="font-medium wrap-anywhere"
                                            >
                                                {{ account.name }}
                                            </p>
                                            <p
                                                class="text-xs text-muted-foreground"
                                            >
                                                {{ account.type_label }}
                                            </p>
                                            <p
                                                class="text-xs text-muted-foreground md:hidden"
                                            >
                                                Cocok:
                                                {{ lastReconciled(account) }}
                                            </p>
                                            <Button
                                                v-if="account.in_progress_id"
                                                :as-child="true"
                                                size="sm"
                                                class="mt-2 md:hidden"
                                            >
                                                <Link
                                                    :href="
                                                        show(
                                                            account.in_progress_id,
                                                        ).url
                                                    "
                                                >
                                                    Lanjutkan
                                                    <ArrowRight
                                                        class="size-4"
                                                    />
                                                </Link>
                                            </Button>
                                        </div>
                                    </div>
                                </td>
                                <td
                                    class="px-4 py-3 text-right whitespace-nowrap tabular-nums"
                                >
                                    <AnimatedNumber
                                        class="font-medium"
                                        :class="
                                            Number(account.cached_balance) < 0
                                                ? 'text-expense'
                                                : 'text-foreground'
                                        "
                                        :value="account.cached_balance"
                                    />
                                    <p
                                        class="text-xs text-muted-foreground md:hidden"
                                    >
                                        {{ account.unreconciled_count }} belum
                                        cocok
                                    </p>
                                </td>
                                <td
                                    class="hidden px-4 py-3 whitespace-nowrap tabular-nums md:table-cell"
                                    :class="
                                        account.last_reconciled_at
                                            ? ''
                                            : 'text-muted-foreground'
                                    "
                                >
                                    {{ lastReconciled(account) }}
                                </td>
                                <td
                                    class="hidden px-4 py-3 text-right whitespace-nowrap tabular-nums md:table-cell"
                                    :class="
                                        account.unreconciled_count > 0
                                            ? ''
                                            : 'text-muted-foreground'
                                    "
                                >
                                    {{ account.unreconciled_count }} transaksi
                                </td>
                                <td
                                    v-if="hasRunningSession"
                                    class="hidden px-4 py-3 text-right whitespace-nowrap md:table-cell"
                                >
                                    <Button
                                        v-if="account.in_progress_id"
                                        :as-child="true"
                                        size="sm"
                                    >
                                        <Link
                                            :href="
                                                show(account.in_progress_id).url
                                            "
                                        >
                                            Lanjutkan
                                            <ArrowRight class="size-4" />
                                        </Link>
                                    </Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>

        <div>
            <h3 class="mb-3 text-sm font-semibold">Riwayat sesi</h3>

            <div
                v-if="history.length === 0"
                class="rounded-2xl border border-dashed p-10 text-center text-sm text-muted-foreground"
            >
                Belum ada sesi rekonsiliasi. Mulai dari akun yang paling sering
                kamu cek mutasinya.
            </div>

            <Card v-else class="rounded-2xl border-0 py-0 shadow-neu-flat">
                <CardContent class="p-0">
                    <div class="motion-stagger divide-y md:hidden">
                        <div
                            v-for="(session, index) in history"
                            :key="`mobile-${session.id}`"
                            class="flex flex-col gap-3 px-4 py-4"
                            :style="staggerStyle(index)"
                        >
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="truncate font-medium">
                                        {{ session.account.name }}
                                    </p>
                                    <p class="text-xs text-muted-foreground">
                                        {{ formatDate(session.statement_date) }}
                                    </p>
                                </div>
                                <Badge
                                    :variant="
                                        session.is_completed
                                            ? 'secondary'
                                            : 'outline'
                                    "
                                    class="shrink-0 text-2xs"
                                >
                                    {{ session.status_label }}
                                </Badge>
                            </div>

                            <dl class="grid grid-cols-2 gap-2 text-xs">
                                <div>
                                    <dt class="text-muted-foreground">
                                        Saldo bank
                                    </dt>
                                    <dd class="font-medium tabular-nums">
                                        {{
                                            formatCurrency(
                                                session.statement_balance,
                                            )
                                        }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-muted-foreground">
                                        Selisih
                                    </dt>
                                    <dd class="font-medium tabular-nums">
                                        {{
                                            session.difference === null
                                                ? '—'
                                                : formatCurrency(
                                                      session.difference,
                                                  )
                                        }}
                                    </dd>
                                </div>
                            </dl>

                            <div class="flex justify-end">
                                <Button
                                    :as-child="true"
                                    variant="ghost"
                                    size="sm"
                                >
                                    <Link :href="show(session.id).url">
                                        Buka
                                        <ArrowRight class="size-4" />
                                    </Link>
                                </Button>
                            </div>
                        </div>
                    </div>

                    <div class="hidden overflow-x-auto md:block">
                        <table class="w-full min-w-3xl text-sm">
                            <thead>
                                <tr
                                    class="border-b text-left text-xs text-muted-foreground"
                                >
                                    <th class="px-4 py-3 font-medium">
                                        Tanggal
                                    </th>
                                    <th class="px-4 py-3 font-medium">Akun</th>
                                    <th
                                        class="px-4 py-3 text-right font-medium"
                                    >
                                        Saldo bank
                                    </th>
                                    <th
                                        class="px-4 py-3 text-right font-medium"
                                    >
                                        Selisih
                                    </th>
                                    <th class="px-4 py-3 font-medium">
                                        Status
                                    </th>
                                    <th
                                        class="px-4 py-3 text-right font-medium"
                                    >
                                        Aksi
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="motion-stagger">
                                <tr
                                    v-for="(session, index) in history"
                                    :key="session.id"
                                    class="border-b last:border-0"
                                    :style="staggerStyle(index)"
                                >
                                    <td
                                        class="px-4 py-3 whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatDate(session.statement_date) }}
                                    </td>
                                    <td class="px-4 py-3">
                                        {{ session.account.name }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{
                                            formatCurrency(
                                                session.statement_balance,
                                            )
                                        }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{
                                            session.difference === null
                                                ? '—'
                                                : formatCurrency(
                                                      session.difference,
                                                  )
                                        }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <Badge
                                            :variant="
                                                session.is_completed
                                                    ? 'secondary'
                                                    : 'outline'
                                            "
                                            class="text-2xs"
                                        >
                                            {{ session.status_label }}
                                        </Badge>
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right whitespace-nowrap"
                                    >
                                        <Button
                                            :as-child="true"
                                            variant="ghost"
                                            size="sm"
                                        >
                                            <Link :href="show(session.id).url">
                                                Buka
                                                <ArrowRight class="size-4" />
                                            </Link>
                                        </Button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>
        </div>

        <p class="text-xs text-muted-foreground">
            Selisih yang tersisa saat sesi ditutup dicatat sebagai transaksi
            "Penyesuaian rekonsiliasi" pada akun tersebut — saldo tidak pernah
            diubah tanpa jejak di daftar transaksi.
        </p>
    </div>
</template>
