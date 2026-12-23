<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import AccountIcon from '@/components/AccountIcon.vue';
import AnimatedNumber from '@/components/AnimatedNumber.vue';
import CardArtwork from '@/components/CardArtwork.vue';
import {
    cardColors,
    resolveCardColor,
    resolveCardDesign,
} from '@/lib/cards';
import { formatCurrencyPrecise, formatDate } from '@/lib/format';
import type { AccountListItem, AccountType } from '@/types';

/**
 * Akun dalam wujud kartu fisik (rasio ISO 7810 ID-1, 85,6 × 54 mm).
 *
 * Lebarnya sama di semua layar; hanya layar yang lebih sempit dari kartu yang
 * mengecilkannya. Semua ukuran di dalamnya memakai `cqw` (persen lebar kartu),
 * jadi komposisinya tidak pernah bergeser.
 *
 * Warna di sini sengaja di luar token tema: kartu fisik tidak berganti warna
 * saat aplikasi pindah ke mode terang.
 */
const props = defineProps<{
    account: Pick<
        AccountListItem,
        | 'id'
        | 'name'
        | 'type'
        | 'type_icon'
        | 'cached_balance'
        | 'is_archived'
        | 'last_reconciled_at'
        | 'card_design'
        | 'card_color'
        | 'logo_url'
        | 'background_url'
    >;
    /** Nama yang dicetak di posisi pemegang kartu. */
    holder: string;
}>();

/** Dua baris di kanan atas. */
const captions: Record<AccountType, [string, string]> = {
    bank: ['BANK', 'rekening'],
    saving: ['TABUNGAN', 'simpanan'],
    ewallet: ['E-WALLET', 'digital'],
    cash: ['KAS', 'tunai'],
    credit_card: ['KREDIT', 'kartu'],
};

const caption = computed(() => captions[props.account.type]);
const color = computed(() =>
    resolveCardColor(props.account.card_color, props.account.type),
);
const design = computed(() =>
    resolveCardDesign(props.account.card_design, props.account.id),
);
const discs = computed(() => cardColors[color.value].discs);

// Berkas yang hilang (mis. data dipulihkan dari backup tanpa berkasnya) tidak
// boleh meninggalkan ikon gambar rusak: kartu kembali ke ikon & motifnya.
const failed = ref<string[]>([]);
const usable = (source: string | null): string | null =>
    source !== null && !failed.value.includes(source) ? source : null;
const logo = computed(() => usable(props.account.logo_url));
const background = computed(() => usable(props.account.background_url));

/** `background` diisi pengatur gambar dengan kanvasnya sendiri. */
const slots = defineSlots<{ background?: () => unknown }>();
const hasImage = computed(
    () => background.value !== null || slots.background !== undefined,
);

/** Lebar lambang dalam cqw; logo memanjang butuh tempat lebih. */
const EMBLEM = 9.6;
const emblemWidth = ref(EMBLEM);

watch(logo, (source) => {
    if (source === null) {
        emblemWidth.value = EMBLEM;
    }
});

function measureLogo(event: Event): void {
    const image = event.target as HTMLImageElement;
    emblemWidth.value =
        EMBLEM * Math.max(1, image.naturalWidth / image.naturalHeight);
}

// Id SVG bersifat global di dokumen, jadi tiap kartu memakai awalan sendiri.
const uid = useId();
const id = (name: string): string => `card-${uid}-${name}`;

const isNegative = computed(() => Number(props.account.cached_balance) < 0);

/**
 * Ukuran angka saldo. Nominal panjang mengecil supaya selalu muat satu baris;
 * 0,55 adalah lebar satu huruf font cetak timbul dibanding tingginya.
 */
const balanceSize = computed(() => {
    const length = formatCurrencyPrecise(props.account.cached_balance).length;

    return `${Math.min(8.6, 80 / (length * 0.55)).toFixed(2)}cqw`;
});

const nameSize = computed(() => {
    const length = props.account.name.length;

    // Nama panjang dibungkus dua baris, bukan dikecilkan sampai tak terbaca.
    if (length > 16) {
        return '4.6cqw';
    }

    return `${Math.min(8, (55.6 - emblemWidth.value) / (length * 0.56)).toFixed(2)}cqw`;
});

/** Nama panjang mengecil dulu sebelum akhirnya dipotong. */
const holderSize = computed(
    () =>
        `${Math.max(3.4, Math.min(5, 62 / (props.holder.length * 0.61))).toFixed(2)}cqw`,
);
</script>

<template>
    <article
        class="bank-card"
        :class="{ 'bank-card--archived': account.is_archived }"
        :aria-label="`Akun ${account.name}`"
    >
        <template v-if="hasImage">
            <slot name="background">
                <img
                    v-if="background"
                    :src="background"
                    alt=""
                    class="absolute inset-0 size-full object-cover"
                    @error="failed.push(background)"
                />
            </slot>
            <div class="bank-card__scrim" aria-hidden="true" />
        </template>
        <CardArtwork
            v-else
            :design="design"
            :color="color"
            class="absolute inset-0 size-full"
        />

        <svg
            class="absolute inset-0 size-full"
            viewBox="0 0 856 540"
            preserveAspectRatio="none"
            aria-hidden="true"
        >
            <defs>
                <linearGradient :id="id('chip')" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0" stop-color="#8e8e8e" />
                    <stop offset="0.45" stop-color="#e9e9e9" />
                    <stop offset="1" stop-color="#8a8a8a" />
                </linearGradient>
            </defs>

            <!-- Chip -->
            <g transform="translate(90 160)">
                <rect
                    width="110"
                    height="80"
                    rx="15"
                    :fill="`url(#${id('chip')})`"
                    stroke="#4c4c4c"
                    stroke-width="1.5"
                />
                <g fill="none" stroke="#5b5b5b" stroke-width="2.5">
                    <path
                        d="M0 28H32M0 54H32M78 28H110M78 54H110M24 0C40 14 40 68 24 82M86 0C70 14 70 68 86 82M42 8H68M42 74H68"
                    />
                </g>
            </g>

            <!-- Nirsentuh -->
            <g
                v-if="!account.is_archived"
                fill="none"
                stroke="#a5a5a5"
                stroke-width="7"
                stroke-linecap="round"
            >
                <path
                    d="M752 238Q760 247 752 256M765 229Q780 247 765 265M778 220Q800 247 778 274M791 211Q820 247 791 283"
                />
            </g>

            <!-- Lambang kanan bawah; tidak menutupi gambar pilihan user. -->
            <template v-if="!hasImage">
                <circle cx="702" cy="452" r="54" :fill="discs[0]" />
                <circle
                    cx="770"
                    cy="452"
                    r="54"
                    :fill="discs[1]"
                    fill-opacity="0.82"
                />
            </template>
        </svg>

        <div class="bank-card__grain" aria-hidden="true" />
        <div class="bank-card__sheen" aria-hidden="true" />

        <div class="bank-card__brand">
            <img
                v-if="logo"
                :src="logo"
                alt=""
                class="bank-card__logo"
                @load="measureLogo"
                @error="failed.push(logo)"
            />
            <span v-else class="bank-card__emblem">
                <AccountIcon :icon="account.type_icon" />
            </span>
            <h3
                class="bank-card__name"
                :style="{ fontSize: nameSize }"
                :title="account.name"
            >
                {{ account.name }}
            </h3>
        </div>

        <p class="bank-card__type">
            <span>{{ caption[0] }}</span>
            <span class="bank-card__subtype">{{ caption[1] }}</span>
        </p>

        <p v-if="account.is_archived" class="bank-card__archived">Diarsipkan</p>

        <p class="bank-card__balance">
            <span class="bank-card__label">Saldo</span>
            <AnimatedNumber
                class="bank-card__emboss"
                :class="{ 'bank-card__emboss--negative': isNegative }"
                :style="{ fontSize: balanceSize }"
                :value="account.cached_balance"
                format="precise-currency"
            />
        </p>

        <p class="bank-card__reconciled">
            <span class="bank-card__label">Rekonsiliasi<br />terakhir</span>
            <span class="bank-card__emboss">{{
                account.last_reconciled_at
                    ? formatDate(account.last_reconciled_at)
                    : 'Belum'
            }}</span>
        </p>

        <p
            class="bank-card__holder bank-card__emboss"
            :style="{ fontSize: holderSize }"
        >
            {{ holder }}
        </p>
    </article>
</template>

<style scoped>
.bank-card {
    position: relative;
    isolation: isolate;
    width: 100%;
    aspect-ratio: 85.6 / 54;
    overflow: hidden;
    container-type: inline-size;
    border-radius: 3.7% / 5.9%;
    color: #fff;
    background: #111;
    box-shadow:
        0 1px 2px rgb(0 0 0 / 0.5),
        0 10px 24px -8px rgb(0 0 0 / 0.55);
    transition:
        transform 0.3s ease,
        box-shadow 0.3s ease;
}

/* Tepi plastik yang menangkap cahaya. */
.bank-card::after {
    position: absolute;
    inset: 0;
    border-radius: inherit;
    box-shadow:
        inset 0 1px 0 rgb(255 255 255 / 0.28),
        inset 0 0 0 1px rgb(255 255 255 / 0.08),
        inset 0 -1px 1px rgb(0 0 0 / 0.6);
    content: '';
    pointer-events: none;
}

.bank-card--archived {
    filter: grayscale(0.9) brightness(0.75);
}

/* Menggelapkan gambar pilihan user di belakang teks. */
.bank-card__scrim {
    position: absolute;
    inset: 0;
    background:
        linear-gradient(90deg, rgb(0 0 0 / 0.5), rgb(0 0 0 / 0.12) 75%),
        linear-gradient(rgb(0 0 0 / 0.38), transparent 42%),
        rgb(0 0 0 / 0.16);
}

/* Bintik halus seperti cat matte. */
.bank-card__grain {
    position: absolute;
    inset: 0;
    background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='160' height='160'%3E%3Cfilter id='g'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='1.1' numOctaves='2' stitchTiles='stitch'/%3E%3CfeColorMatrix values='0 0 0 0 1 0 0 0 0 1 0 0 0 0 1 1.6 0 0 0 -.85'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23g)'/%3E%3C/svg%3E");
    opacity: 0.16;
}

.bank-card__sheen {
    position: absolute;
    inset: 0;
    background: linear-gradient(
        112deg,
        transparent 30%,
        rgb(255 255 255 / 0.1) 46%,
        transparent 60%
    );
    transition: transform 0.6s ease;
}

.bank-card__brand {
    position: absolute;
    top: 9%;
    left: 5%;
    display: flex;
    align-items: center;
    gap: 2.2cqw;
    width: 62%;
    height: 11.5cqw;
}

.bank-card__emblem {
    display: grid;
    flex-shrink: 0;
    width: 9.6cqw;
    height: 9.6cqw;
    border: 0.45cqw solid currentColor;
    border-radius: 2.6cqw;
    place-items: center;
}

.bank-card__logo {
    flex-shrink: 0;
    max-width: 22cqw;
    height: 9.6cqw;
    border-radius: 2.2cqw;
    box-shadow: 0 1px 3px rgb(0 0 0 / 0.45);
}

.bank-card__emblem :deep(svg) {
    width: 6cqw;
    height: 6cqw;
}

.bank-card__name {
    display: -webkit-box;
    overflow: hidden;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    padding-right: 0.15em;
    font-style: italic;
    font-weight: 700;
    line-height: 1.2;
    letter-spacing: -0.02em;
    overflow-wrap: anywhere;
    text-shadow: 0 1px 2px rgb(0 0 0 / 0.5);
}

.bank-card__type {
    position: absolute;
    top: 10%;
    right: 5.5%;
    display: flex;
    flex-direction: column;
    font-size: 4.7cqw;
    font-weight: 600;
    line-height: 1.35;
    letter-spacing: 0.06em;
}

.bank-card__subtype {
    font-size: 3.7cqw;
    font-weight: 500;
}

.bank-card__archived {
    position: absolute;
    top: 41%;
    right: 5.5%;
    padding: 0.6cqw 2cqw;
    border: 1px solid currentColor;
    border-radius: 1.4cqw;
    font-size: 3.2cqw;
    letter-spacing: 0.04em;
}

.bank-card__label {
    font-size: 2.9cqw;
    line-height: 1.15;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    text-shadow: 0 1px 1px rgb(0 0 0 / 0.7);
}

/* Angka timbul: terang di kiri atas, gelap di kanan bawah. */
.bank-card__emboss {
    color: #f1f1ef;
    font-family: 'Share Tech Mono', ui-monospace, monospace;
    text-shadow:
        -0.02em -0.03em 0 rgb(255 255 255 / 0.55),
        0.03em 0.04em 0 rgb(0 0 0 / 0.95),
        0.05em 0.08em 0.08em rgb(0 0 0 / 0.75);
    white-space: nowrap;
}

.bank-card__emboss--negative {
    color: #ffb1a8;
}

.bank-card__balance {
    position: absolute;
    top: 48%;
    left: 9.5%;
    display: flex;
    flex-direction: column;
    line-height: 1.15;
}

.bank-card__reconciled {
    position: absolute;
    top: 69.5%;
    left: 9.5%;
    display: flex;
    align-items: center;
    gap: 2.6cqw;
    font-size: 4.9cqw;
    line-height: 1.2;
}

.bank-card__holder {
    position: absolute;
    bottom: 5.5%;
    left: 9.5%;
    overflow: hidden;
    max-width: 62%;
    line-height: 1.3;
    letter-spacing: 0.06em;
    text-overflow: ellipsis;
    text-transform: uppercase;
}

@media (hover: hover) and (prefers-reduced-motion: no-preference) {
    .bank-card:hover {
        box-shadow:
            0 2px 4px rgb(0 0 0 / 0.5),
            0 18px 32px -10px rgb(0 0 0 / 0.65);
        transform: translateY(-3px);
    }

    .bank-card:hover .bank-card__sheen {
        transform: translateX(28%);
    }
}
</style>
