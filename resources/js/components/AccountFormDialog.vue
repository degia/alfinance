<script setup lang="ts">
import { computed, ref, shallowRef, useTemplateRef, watch } from 'vue';
import { useForm, useHttp } from '@inertiajs/vue3';
import { Crop, ImageUp, Link2, Trash2 } from '@lucide/vue';
import AccountCard from '@/components/AccountCard.vue';
import CardArtwork from '@/components/CardArtwork.vue';
import CardImageEditor from '@/components/CardImageEditor.vue';
import CollapseTransition from '@/components/CollapseTransition.vue';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import {
    loadBackground,
    prepareLogo,
    UnreadableImageError,
} from '@/lib/card-images';
import type { ImagePlacement, PreparedImage } from '@/lib/card-images';
import {
    cardColors,
    cardDesigns,
    leastUsedDesign,
    resolveCardColor,
    resolveCardDesign,
} from '@/lib/cards';
import { fetchLogo, store, update } from '@/routes/accounts';
import type {
    AccountFormData,
    AccountListItem,
    AccountType,
    CardColor,
    CardDesign,
} from '@/types';

/** Form tambah & ubah akun, dengan pratinjau kartunya. */
const props = defineProps<{
    open: boolean;
    /** Akun yang diubah; null berarti akun baru. */
    account: AccountListItem | null;
    accounts: AccountListItem[];
    holder: string;
}>();

const emit = defineEmits<{ 'update:open': [open: boolean] }>();

const types: { value: AccountType; label: string; icon: string }[] = [
    { value: 'cash', label: 'Kas / Tunai', icon: 'banknote' },
    { value: 'bank', label: 'Rekening Bank', icon: 'landmark' },
    { value: 'ewallet', label: 'E-Wallet', icon: 'smartphone' },
    { value: 'saving', label: 'Tabungan', icon: 'piggy-bank' },
    { value: 'credit_card', label: 'Kartu Kredit', icon: 'credit-card' },
];

const form = useForm<AccountFormData>({
    name: '',
    type: 'cash',
    initial_balance: '0',
    credit_limit: '',
    billing_day: '',
    due_day: '',
    notes: '',
    card_design: 'petal',
    card_color: null,
    logo: null,
    background: null,
    remove_logo: false,
    remove_background: false,
});

const isEditing = computed(() => props.account !== null);
const isCredit = computed(() => form.type === 'credit_card');

/** URL logo & background yang sedang tampil di pratinjau. */
const logo = ref<string | null>(null);
const background = ref<string | null>(null);
/** False saat user kembali ke motif; gambarnya tetap disimpan di form. */
const usesBackground = ref(false);

/**
 * Gambar asli beserta letaknya, supaya bisa diatur ulang tanpa memotong hasil
 * potongan. Gambar yang sudah tersimpan hanya punya versi terpotongnya.
 */
const original = shallowRef<HTMLCanvasElement | null>(null);
const placement = shallowRef<ImagePlacement | null>(null);
/** Gambar yang sedang diatur; null berarti pengaturnya tertutup. */
const arranging = shallowRef<HTMLCanvasElement | null>(null);
const editor = useTemplateRef<InstanceType<typeof CardImageEditor>>('editor');

const logoError = ref<string | null>(null);
const backgroundError = ref<string | null>(null);
const logoInput = useTemplateRef<HTMLInputElement>('logoInput');
const backgroundInput = useTemplateRef<HTMLInputElement>('backgroundInput');

const remote = useHttp<{ url: string }, { image: string }>({ url: '' });

const color = computed(() => resolveCardColor(form.card_color, form.type));

/** Nominal yang belum selesai diketik tidak boleh tampil sebagai NaN. */
const previewBalance = computed(() => {
    const current = Number(props.account?.cached_balance ?? 0);
    const initial = Number(form.initial_balance);
    const previous = Number(props.account?.initial_balance ?? 0);

    return Number.isFinite(initial)
        ? (current + initial - previous).toFixed(2)
        : current.toFixed(2);
});

const preview = computed(() => ({
    id: props.account?.id ?? 0,
    name: form.name.trim() || 'Nama akun',
    type: form.type,
    type_icon: types.find(({ value }) => value === form.type)?.icon ?? '',
    cached_balance: previewBalance.value,
    is_archived: props.account?.is_archived ?? false,
    last_reconciled_at: props.account?.last_reconciled_at ?? null,
    card_design: form.card_design,
    card_color: form.card_color,
    logo_url: logo.value,
    background_url: usesBackground.value ? background.value : null,
}));

watch(
    () => props.open,
    (open) => {
        if (!open) {
            remote.cancel();

            return;
        }

        const account = props.account;

        form.defaults({
            name: account?.name ?? '',
            type: account?.type ?? 'cash',
            initial_balance: account?.initial_balance ?? '0',
            credit_limit: account?.credit_limit ?? '',
            billing_day: account?.billing_day?.toString() ?? '',
            due_day: account?.due_day?.toString() ?? '',
            notes: account?.notes ?? '',
            card_design: account
                ? resolveCardDesign(account.card_design, account.id)
                : leastUsedDesign(props.accounts),
            card_color: account?.card_color ?? null,
            logo: null,
            background: null,
            remove_logo: false,
            remove_background: false,
        });
        form.reset();
        form.clearErrors();
        remote.url = '';
        remote.clearErrors();
        logo.value = account?.logo_url ?? null;
        background.value = account?.background_url ?? null;
        usesBackground.value = background.value !== null;
        original.value = null;
        placement.value = null;
        arranging.value = null;
        logoError.value = null;
        backgroundError.value = null;
    },
);

function chooseDesign(design: CardDesign): void {
    form.card_design = design;
    usesBackground.value = false;
}

function chooseColor(value: CardColor): void {
    // Warna bawaan tipe disimpan kosong supaya ikut berubah bersama tipenya.
    form.card_color = value === resolveCardColor(null, form.type) ? null : value;
}

function takeFile(event: Event): File | null {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;
    // Dikosongkan supaya berkas yang sama bisa dipilih lagi.
    input.value = '';

    return file;
}

function describe(error: unknown): string {
    return error instanceof UnreadableImageError
        ? 'Gambar itu tidak bisa dibuka. Coba PNG, JPG, WebP, SVG, atau ICO.'
        : 'Gambar gagal diproses. Coba gambar lain.';
}

function applyLogo(image: PreparedImage): void {
    form.logo = image.file;
    form.remove_logo = false;
    form.clearErrors('logo');
    logo.value = image.preview;
}

async function uploadLogo(event: Event): Promise<void> {
    const file = takeFile(event);

    if (file === null) {
        return;
    }

    logoError.value = null;
    remote.clearErrors();

    try {
        applyLogo(await prepareLogo(file));
    } catch (error) {
        logoError.value = describe(error);
    }
}

async function importLogo(): Promise<void> {
    if (remote.processing) {
        return;
    }

    logoError.value = null;
    let image: string | null = null;

    try {
        await remote.post(fetchLogo().url, {
            onSuccess: (response) => {
                image = response.image;
            },
        });
    } catch {
        // Galat validasi tidak sampai ke sini; ia tampil di bawah kolomnya.
        if (props.open) {
            logoError.value = 'Logo gagal diambil. Coba lagi sebentar lagi.';
        }

        return;
    }

    if (image === null || !props.open) {
        return;
    }

    try {
        applyLogo(await prepareLogo(image));
        remote.url = '';
    } catch (error) {
        logoError.value = describe(error);
    }
}

function removeLogo(): void {
    form.logo = null;
    form.remove_logo = true;
    logo.value = null;
    logoError.value = null;
}

async function uploadBackground(event: Event): Promise<void> {
    const file = takeFile(event);

    if (file === null) {
        return;
    }

    backgroundError.value = null;

    try {
        arranging.value = await loadBackground(file);
    } catch (error) {
        backgroundError.value = describe(error);
    }
}

async function arrangeBackground(): Promise<void> {
    if (background.value === null) {
        return;
    }

    backgroundError.value = null;

    try {
        original.value ??= await loadBackground(background.value);
        arranging.value = original.value;
    } catch (error) {
        backgroundError.value = describe(error);
    }
}

/** Pakai hasil pengaturan. False kalau gambarnya gagal diproses. */
async function applyArrangement(): Promise<boolean> {
    if (arranging.value === null || editor.value === null) {
        return true;
    }

    try {
        const result = await editor.value.finish();
        original.value = arranging.value;
        placement.value = result.placement;
        form.background = result.image.file;
        form.clearErrors('background');
        background.value = result.image.preview;
        usesBackground.value = true;
        arranging.value = null;

        return true;
    } catch (error) {
        backgroundError.value = describe(error);

        return false;
    }
}

async function submit(): Promise<void> {
    // Gambar yang masih diatur ikut disimpan, bukan diam-diam hilang.
    if (!(await applyArrangement())) {
        return;
    }

    const account = props.account;

    form.transform((data) => ({
        ...data,
        background: usesBackground.value ? data.background : null,
        remove_background: !usesBackground.value,
        // PHP tidak membaca berkas dari permintaan PUT.
        ...(account ? { _method: 'put' } : {}),
    })).post(account ? update(account.id).url : store().url, {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => emit('update:open', false),
    });
}
</script>

<template>
    <Dialog :open="open" @update:open="emit('update:open', $event)">
        <!-- Klik di luar tidak menutup: isian dan gambar bisa hilang tak sengaja. -->
        <DialogContent
            class="flex max-h-[calc(100dvh-2rem)] flex-col gap-0 p-0 sm:max-w-md lg:max-w-4xl"
            @interact-outside.prevent
        >
            <DialogHeader class="p-6 pb-4">
                <DialogTitle>
                    {{ isEditing ? 'Ubah akun' : 'Tambah akun' }}
                </DialogTitle>
                <DialogDescription>
                    Isi data akun, lalu atur tampilan kartunya.
                </DialogDescription>
            </DialogHeader>

            <form
                class="flex min-h-0 flex-1 flex-col"
                @submit.prevent="submit"
            >
                <div
                    class="grid min-h-0 flex-1 content-start gap-x-8 gap-y-6 overflow-y-auto px-6 pt-1 pb-6 lg:grid-cols-[minmax(0,1fr)_340px]"
                >
                    <div class="flex min-w-0 flex-col gap-4">
                        <div class="grid gap-2">
                            <Label for="account-name">Nama akun</Label>
                            <Input
                                id="account-name"
                                v-model="form.name"
                                name="name"
                                required
                                minlength="2"
                                maxlength="60"
                                autocomplete="off"
                                placeholder="Contoh: BCA Tabungan"
                                class="shadow-neu-inset"
                                :aria-invalid="Boolean(form.errors.name)"
                            />
                            <InputError :message="form.errors.name" />
                        </div>

                        <div class="grid gap-2">
                            <Label for="account-type">Tipe akun</Label>
                            <Select v-model="form.type">
                                <SelectTrigger
                                    id="account-type"
                                    class="w-full shadow-neu-inset"
                                    :aria-invalid="Boolean(form.errors.type)"
                                >
                                    <SelectValue placeholder="Pilih tipe" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="option in types"
                                        :key="option.value"
                                        :value="option.value"
                                    >
                                        {{ option.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <InputError :message="form.errors.type" />
                        </div>

                        <div class="grid gap-2">
                            <Label for="account-balance">Saldo awal</Label>
                            <Input
                                id="account-balance"
                                v-model="form.initial_balance"
                                name="initial_balance"
                                type="text"
                                inputmode="decimal"
                                required
                                placeholder="0"
                                class="shadow-neu-inset"
                                :aria-invalid="
                                    Boolean(form.errors.initial_balance)
                                "
                            />
                            <p
                                v-if="isEditing"
                                class="text-xs text-muted-foreground"
                            >
                                Mengubah saldo awal menggeser saldo saat ini
                                sebesar selisihnya. Saldo transaksi tidak
                                ditimpa.
                            </p>
                            <InputError
                                :message="form.errors.initial_balance"
                            />
                        </div>

                        <CollapseTransition>
                            <div v-if="isCredit" class="grid gap-4">
                                <div class="grid gap-2">
                                    <Label for="account-limit">
                                        Limit kredit
                                    </Label>
                                    <Input
                                        id="account-limit"
                                        v-model="form.credit_limit"
                                        name="credit_limit"
                                        type="text"
                                        inputmode="decimal"
                                        required
                                        placeholder="10000000"
                                        class="shadow-neu-inset"
                                        :aria-invalid="
                                            Boolean(form.errors.credit_limit)
                                        "
                                    />
                                    <InputError
                                        :message="form.errors.credit_limit"
                                    />
                                </div>
                                <div class="grid grid-cols-2 items-end gap-4">
                                    <div class="grid gap-2">
                                        <Label for="account-billing-day">
                                            Tanggal cetak tagihan
                                        </Label>
                                        <Input
                                            id="account-billing-day"
                                            v-model="form.billing_day"
                                            name="billing_day"
                                            type="number"
                                            min="1"
                                            max="31"
                                            required
                                            placeholder="5"
                                            class="shadow-neu-inset"
                                            :aria-invalid="
                                                Boolean(form.errors.billing_day)
                                            "
                                        />
                                    </div>
                                    <div class="grid gap-2">
                                        <Label for="account-due-day">
                                            Tanggal jatuh tempo
                                        </Label>
                                        <Input
                                            id="account-due-day"
                                            v-model="form.due_day"
                                            name="due_day"
                                            type="number"
                                            min="1"
                                            max="31"
                                            required
                                            placeholder="25"
                                            class="shadow-neu-inset"
                                            :aria-invalid="
                                                Boolean(form.errors.due_day)
                                            "
                                        />
                                    </div>
                                </div>
                                <InputError
                                    :message="
                                        form.errors.billing_day ??
                                        form.errors.due_day
                                    "
                                />
                            </div>
                        </CollapseTransition>

                        <div class="grid gap-2">
                            <Label for="account-logo-url">
                                Logo (opsional)
                            </Label>
                            <div class="flex gap-2">
                                <Input
                                    id="account-logo-url"
                                    v-model="remote.url"
                                    type="text"
                                    inputmode="url"
                                    maxlength="2000"
                                    autocomplete="off"
                                    placeholder="Contoh: bca.co.id"
                                    aria-describedby="account-logo-help"
                                    class="min-w-0 shadow-neu-inset"
                                    :aria-invalid="Boolean(remote.errors.url)"
                                    @keydown.enter.prevent="importLogo"
                                />
                                <Button
                                    type="button"
                                    variant="secondary"
                                    :disabled="
                                        remote.processing || !remote.url.trim()
                                    "
                                    @click="importLogo"
                                >
                                    <Spinner
                                        v-if="remote.processing"
                                        class="size-4"
                                    />
                                    <Link2 v-else class="size-4" />
                                    Ambil
                                </Button>
                            </div>
                            <p
                                id="account-logo-help"
                                class="text-xs text-muted-foreground"
                            >
                                Tempel URL gambar, atau alamat situs resmi untuk
                                mengambil ikonnya. Bisa juga unggah sendiri.
                            </p>
                            <InputError
                                :message="
                                    remote.errors.url ??
                                    logoError ??
                                    form.errors.logo
                                "
                            />
                            <div class="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    @click="logoInput?.click()"
                                >
                                    <ImageUp class="size-4" />
                                    {{ logo ? 'Ganti logo' : 'Unggah logo' }}
                                </Button>
                                <Button
                                    v-if="logo"
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    @click="removeLogo"
                                >
                                    <Trash2 class="size-4" />
                                    Hapus logo
                                </Button>
                            </div>
                            <input
                                ref="logoInput"
                                type="file"
                                accept="image/*,.ico"
                                class="hidden"
                                aria-label="Berkas logo"
                                @change="uploadLogo"
                            />
                        </div>
                    </div>

                    <div v-if="arranging" class="min-w-0">
                        <CardImageEditor
                            ref="editor"
                            :source="arranging"
                            :placement="
                                arranging === original ? placement : null
                            "
                            :account="preview"
                            :holder="holder"
                            @done="applyArrangement"
                            @cancel="arranging = null"
                        />
                        <InputError
                            class="mt-2"
                            :message="backgroundError ?? undefined"
                        />
                    </div>

                    <div v-else class="flex min-w-0 flex-col gap-4">
                        <div class="mx-auto w-full max-w-[340px]">
                            <AccountCard :account="preview" :holder="holder" />
                        </div>

                        <fieldset class="grid gap-2">
                            <legend class="mb-2 text-sm font-medium">
                                Background kartu
                            </legend>
                            <div class="grid grid-cols-4 gap-2">
                                <label
                                    v-for="option in cardDesigns"
                                    :key="option.value"
                                    class="relative block cursor-pointer"
                                    :title="option.label"
                                >
                                    <input
                                        type="radio"
                                        name="card-design"
                                        class="peer sr-only"
                                        :aria-label="option.label"
                                        :checked="
                                            !usesBackground &&
                                            form.card_design === option.value
                                        "
                                        @change="chooseDesign(option.value)"
                                    />
                                    <CardArtwork
                                        :design="option.value"
                                        :color="color"
                                        class="aspect-[85.6/54] w-full rounded-md ring-offset-2 ring-offset-background peer-checked:ring-2 peer-checked:ring-primary peer-focus-visible:ring-2 peer-focus-visible:ring-ring"
                                    />
                                </label>
                                <label
                                    v-if="background"
                                    class="relative block cursor-pointer"
                                    title="Gambar sendiri"
                                >
                                    <input
                                        type="radio"
                                        name="card-design"
                                        class="peer sr-only"
                                        aria-label="Gambar sendiri"
                                        :checked="usesBackground"
                                        @change="usesBackground = true"
                                    />
                                    <img
                                        :src="background"
                                        alt=""
                                        class="aspect-[85.6/54] w-full rounded-md object-cover ring-offset-2 ring-offset-background peer-checked:ring-2 peer-checked:ring-primary peer-focus-visible:ring-2 peer-focus-visible:ring-ring"
                                    />
                                </label>
                            </div>
                        </fieldset>

                        <div class="flex flex-wrap items-center gap-2">
                            <Button
                                v-if="usesBackground"
                                type="button"
                                variant="secondary"
                                size="sm"
                                @click="arrangeBackground"
                            >
                                <Crop class="size-4" />
                                Atur gambar
                            </Button>
                            <Button
                                type="button"
                                variant="secondary"
                                size="sm"
                                @click="backgroundInput?.click()"
                            >
                                <ImageUp class="size-4" />
                                {{
                                    background
                                        ? 'Ganti gambar'
                                        : 'Unggah gambar sendiri'
                                }}
                            </Button>
                            <input
                                ref="backgroundInput"
                                type="file"
                                accept="image/*"
                                class="hidden"
                                aria-label="Berkas background"
                                @change="uploadBackground"
                            />
                            <InputError
                                :message="
                                    backgroundError ?? form.errors.background
                                "
                            />
                        </div>

                        <fieldset v-if="!usesBackground">
                            <legend class="mb-2 text-sm font-medium">
                                Warna
                            </legend>
                            <div class="flex flex-wrap gap-3">
                                <label
                                    v-for="(finish, value) in cardColors"
                                    :key="value"
                                    class="relative block cursor-pointer"
                                    :title="finish.label"
                                >
                                    <input
                                        type="radio"
                                        name="card-color"
                                        class="peer sr-only"
                                        :aria-label="finish.label"
                                        :checked="color === value"
                                        @change="chooseColor(value)"
                                    />
                                    <span
                                        class="block size-7 rounded-full ring-offset-2 ring-offset-background peer-checked:ring-2 peer-checked:ring-primary peer-focus-visible:ring-2 peer-focus-visible:ring-ring"
                                        :style="{
                                            background: `linear-gradient(135deg, ${finish.discs[0]}, ${finish.metal[0]})`,
                                        }"
                                    />
                                </label>
                            </div>
                        </fieldset>
                    </div>
                </div>

                <DialogFooter class="border-t p-4 px-6">
                    <Button
                        type="button"
                        variant="ghost"
                        @click="emit('update:open', false)"
                    >
                        Batal
                    </Button>
                    <Button
                        type="submit"
                        class="gap-2 sm:w-40"
                        :disabled="form.processing || remote.processing"
                    >
                        <Spinner v-if="form.processing" class="size-4" />
                        {{ isEditing ? 'Simpan' : 'Tambah' }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
