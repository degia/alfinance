<script lang="ts">
/** Bidang segitiga motif Kristal; dihitung sekali untuk semua kartu. */
const facets = (() => {
    const columns = 7;
    const rows = 5;
    // Pergeseran semu-acak yang selalu sama, supaya motifnya tidak berubah.
    const noise = (seed: number): number => {
        const value = Math.sin(seed * 127.1) * 43758.5453;

        return value - Math.floor(value);
    };
    const point = (column: number, row: number): [number, number] => {
        const seed = row * 31 + column + 1;
        const inner = (index: number, last: number): boolean =>
            index > 0 && index < last;

        return [
            (column / columns) * 856 +
                (inner(column, columns) ? (noise(seed) - 0.5) * 90 : 0),
            (row / rows) * 540 +
                (inner(row, rows) ? (noise(seed + 500) - 0.5) * 80 : 0),
        ];
    };
    const shapes: { points: string; light: number }[] = [];

    for (let row = 0; row < rows; row += 1) {
        for (let column = 0; column < columns; column += 1) {
            const corners = [
                point(column, row),
                point(column + 1, row),
                point(column + 1, row + 1),
                point(column, row + 1),
            ];

            for (const triangle of [
                [0, 1, 2],
                [0, 2, 3],
            ]) {
                shapes.push({
                    points: triangle.map((i) => corners[i].join(' ')).join(' '),
                    light: 0.12 + noise(shapes.length + 900) * 0.75,
                });
            }
        }
    }

    return shapes;
})();

const waves = [
    'M0 190C160 90 330 120 480 210S760 300 856 180V540H0Z',
    'M0 280C170 190 320 230 470 300S740 380 856 280V540H0Z',
    'M0 370C150 300 330 320 480 385S750 450 856 370V540H0Z',
    'M0 455C170 400 330 410 490 460S760 510 856 455V540H0Z',
];

/** Jarak dari kiri dan lebar tiap garis miring. */
const stripes = [
    [40, 130],
    [215, 26],
    [285, 210],
    [540, 14],
    [590, 70],
    [710, 190],
    [945, 40],
];

const petals = [
    'M0 0H275C326 24 350 66 350 112C350 176 314 218 270 262C222 312 205 384 205 540H0Z',
    'M220 540C212 430 226 350 276 284C312 236 352 208 402 208C472 208 520 262 520 326C520 386 482 420 426 435C350 454 300 478 258 540Z',
    'M272 540C312 484 372 464 442 449C478 441 502 426 514 409C534 452 522 502 488 540Z',
];

/**
 * Guratan logam vertikal. Berupa gambar, bukan filter langsung, supaya browser
 * merasternya sekali lalu memakainya bersama di semua kartu.
 */
const brushedMetal =
    "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='428' height='540'%3E%3Cfilter id='b' x='0' y='0' width='100%25' height='100%25'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.85 .0025' numOctaves='3' seed='4' stitchTiles='stitch'/%3E%3CfeColorMatrix values='0 0 0 0 1 0 0 0 0 1 0 0 0 0 1 1.9 0 0 0 -.72'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23b)'/%3E%3C/svg%3E";
</script>

<script setup lang="ts">
import { computed, useId } from 'vue';
import { cardColors } from '@/lib/cards';
import type { CardColor, CardDesign } from '@/types';

/** Motif kartu akun, tanpa chip maupun teks. */
const props = defineProps<{
    design: CardDesign;
    color: CardColor;
}>();

const metal = computed(() => cardColors[props.color].metal);
const accent = computed(() => cardColors[props.color].discs);

// Id SVG bersifat global di dokumen, jadi tiap gambar memakai awalan sendiri.
const uid = useId();
const id = (name: string): string => `art-${uid}-${name}`;
const url = (name: string): string => `url(#${id(name)})`;
</script>

<template>
    <svg viewBox="0 0 856 540" preserveAspectRatio="none" aria-hidden="true">
        <defs>
            <linearGradient :id="id('base')" x1="0" y1="0" x2="1" y2="1">
                <stop offset="0" stop-color="#2b2c2e" />
                <stop offset="0.45" stop-color="#131314" />
                <stop offset="1" stop-color="#050505" />
            </linearGradient>
            <linearGradient :id="id('metal')" x1="0" y1="0" x2="1" y2="0.5">
                <stop offset="0" :stop-color="metal[0]" />
                <stop offset="0.6" :stop-color="metal[1]" />
                <stop offset="1" :stop-color="metal[2]" />
            </linearGradient>
            <linearGradient :id="id('shade')" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stop-color="#000" stop-opacity="0.05" />
                <stop offset="1" stop-color="#000" stop-opacity="0.5" />
            </linearGradient>
            <linearGradient :id="id('edge')" x1="0" y1="0" x2="1" y2="1">
                <stop offset="0" stop-color="#fff" stop-opacity="0.15" />
                <stop offset="0.5" stop-color="#fff" stop-opacity="0.75" />
                <stop offset="1" stop-color="#fff" stop-opacity="0.2" />
            </linearGradient>
        </defs>

        <rect width="856" height="540" :fill="url('base')" />
        <rect
            v-if="design !== 'petal'"
            width="856"
            height="540"
            :fill="metal[0]"
            opacity="0.6"
        />

        <template v-if="design === 'petal'">
            <clipPath :id="id('panels')">
                <path v-for="path in petals" :key="path" :d="path" />
            </clipPath>
            <!-- Garis tepi yang digeser sedikit: celah gelapnya memberi kesan
                 lempeng logam yang ditumpuk. -->
            <g fill="none" stroke-width="2.5" :stroke="url('edge')">
                <path :d="petals[0]" transform="translate(9 0)" />
                <path :d="petals[1]" transform="translate(9 -3)" />
                <path :d="petals[2]" transform="translate(11 5)" />
            </g>
            <g :fill="url('metal')">
                <path :d="petals[0]" />
                <path
                    v-for="path in petals.slice(1)"
                    :key="path"
                    :d="path"
                    stroke="#060606"
                    stroke-width="7"
                    paint-order="stroke"
                />
            </g>
            <g :clip-path="url('panels')">
                <image
                    :href="brushedMetal"
                    width="856"
                    height="540"
                    preserveAspectRatio="none"
                    opacity="0.3"
                />
                <rect width="856" height="540" :fill="url('shade')" />
            </g>
        </template>

        <g v-else-if="design === 'waves'">
            <path
                v-for="(path, layer) in waves"
                :key="path"
                :d="path"
                :fill="url('metal')"
                :fill-opacity="0.4 + layer * 0.12"
                stroke="#fff"
                stroke-opacity="0.32"
                stroke-width="2"
            />
            <rect width="856" height="540" :fill="url('shade')" />
        </g>

        <g v-else-if="design === 'facets'">
            <polygon
                v-for="facet in facets"
                :key="facet.points"
                :points="facet.points"
                :fill="metal[1]"
                :fill-opacity="facet.light"
                stroke="#fff"
                stroke-opacity="0.1"
                stroke-width="1.5"
            />
            <rect width="856" height="540" :fill="url('shade')" />
        </g>

        <g v-else-if="design === 'rings'">
            <circle
                v-for="ring in 9"
                :key="ring"
                cx="640"
                cy="150"
                :r="760 - ring * 78"
                :fill="metal[1]"
                fill-opacity="0.11"
                stroke="#fff"
                stroke-opacity="0.26"
                stroke-width="2"
            />
            <rect width="856" height="540" :fill="url('shade')" />
        </g>

        <g v-else-if="design === 'kawung'">
            <pattern
                :id="id('kawung')"
                width="108"
                height="108"
                patternUnits="userSpaceOnUse"
            >
                <g :fill="metal[1]" stroke="#fff" stroke-opacity="0.35">
                    <ellipse
                        v-for="angle in [45, 135, 225, 315]"
                        :key="angle"
                        cx="54"
                        cy="17"
                        rx="19"
                        ry="33"
                        stroke-width="1.5"
                        :transform="`rotate(${angle} 54 54)`"
                    />
                </g>
                <g :fill="accent[1]" fill-opacity="0.75">
                    <circle
                        v-for="angle in [45, 135, 225, 315]"
                        :key="angle"
                        cx="54"
                        cy="20"
                        r="3.5"
                        :transform="`rotate(${angle} 54 54)`"
                    />
                    <circle cx="54" cy="54" r="4" />
                </g>
            </pattern>
            <linearGradient :id="id('fade')" x1="0" y1="0" x2="1" y2="0.4">
                <stop offset="0.1" stop-color="#fff" stop-opacity="0.22" />
                <stop offset="0.9" stop-color="#fff" stop-opacity="0.7" />
            </linearGradient>
            <mask :id="id('mask')">
                <rect width="856" height="540" :fill="url('fade')" />
            </mask>
            <rect
                width="856"
                height="540"
                :fill="url('kawung')"
                :mask="url('mask')"
            />
            <rect width="856" height="540" :fill="url('shade')" />
        </g>

        <g v-else-if="design === 'carbon'">
            <pattern
                :id="id('carbon')"
                width="28"
                height="28"
                patternUnits="userSpaceOnUse"
            >
                <rect width="28" height="28" fill="#0d0e0f" />
                <rect width="14" height="14" fill="#34373a" />
                <rect x="14" y="14" width="14" height="14" fill="#34373a" />
                <path
                    d="M0 3H14M0 7H14M0 11H14M14 17H28M14 21H28M14 25H28"
                    stroke="#000"
                    stroke-opacity="0.5"
                    stroke-width="1.5"
                />
            </pattern>
            <rect width="856" height="540" :fill="url('carbon')" />
            <path d="M560 0H856V190L470 540H200Z" :fill="url('metal')" />
            <path
                d="M530 0L170 540M880 178L486 540"
                fill="none"
                :stroke="accent[1]"
                stroke-width="5"
            />
            <rect width="856" height="540" :fill="url('shade')" />
        </g>

        <g v-else-if="design === 'aurora'">
            <radialGradient :id="id('glow-a')">
                <stop offset="0" :stop-color="accent[0]" stop-opacity="0.85" />
                <stop offset="1" :stop-color="accent[0]" stop-opacity="0" />
            </radialGradient>
            <radialGradient :id="id('glow-b')">
                <stop offset="0" :stop-color="accent[1]" stop-opacity="0.5" />
                <stop offset="1" :stop-color="accent[1]" stop-opacity="0" />
            </radialGradient>
            <ellipse cx="700" cy="60" rx="520" ry="330" :fill="url('glow-a')" />
            <ellipse cx="160" cy="520" rx="480" ry="280" :fill="url('glow-a')" />
            <ellipse
                cx="520"
                cy="330"
                rx="430"
                ry="150"
                :fill="url('glow-b')"
                transform="rotate(-24 520 330)"
            />
            <rect width="856" height="540" :fill="url('shade')" />
        </g>

        <g v-else>
            <path
                v-for="[start, width] in stripes"
                :key="start"
                :d="`M${start} 0h${width}l-230 540h-${width}Z`"
                :fill="url('metal')"
                stroke="#fff"
                stroke-opacity="0.28"
                stroke-width="1.5"
            />
            <rect width="856" height="540" :fill="url('shade')" />
        </g>
    </svg>
</template>
