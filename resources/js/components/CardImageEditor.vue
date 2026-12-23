<script setup lang="ts">
import { computed, onMounted, reactive, useTemplateRef, watch } from 'vue';
import {
    FlipHorizontal2,
    FlipVertical2,
    RotateCcw,
    RotateCw,
    Undo2,
    ZoomIn,
    ZoomOut,
} from '@lucide/vue';
import AccountCard from '@/components/AccountCard.vue';
import { Button } from '@/components/ui/button';
import {
    BACKGROUND,
    centeredPlacement,
    clampPlacement,
    drawBackground,
    exportBackground,
    MAX_ZOOM,
    placementScale,
} from '@/lib/card-images';
import type { ImagePlacement, PreparedImage } from '@/lib/card-images';

/**
 * Mengatur letak gambar di dalam bingkai kartu.
 *
 * Bingkainya tetap dan gambarnya yang digeser, diputar, atau diperbesar di
 * belakangnya; gambar selalu menutup seluruh kartu.
 */
const props = defineProps<{
    source: HTMLCanvasElement;
    placement: ImagePlacement | null;
    account: InstanceType<typeof AccountCard>['$props']['account'];
    holder: string;
}>();

const emit = defineEmits<{ done: []; cancel: [] }>();

const canvas = useTemplateRef<HTMLCanvasElement>('canvas');
const frame = useTemplateRef<HTMLDivElement>('frame');

const place = reactive<ImagePlacement>({
    ...(props.placement ?? centeredPlacement(props.source)),
});

/** Kemiringan di luar putaran 90°, −45 sampai 45. */
const quarter = computed(() => Math.round(place.angle / 90) * 90);
const tilt = computed({
    get: () => place.angle - quarter.value,
    set: (value: number) => {
        // Sedikit di bawah 45 supaya tidak meloncat ke putaran berikutnya.
        change({
            angle: quarter.value + Math.max(-44, Math.min(44, Number(value))),
        });
    },
});
const zoom = computed({
    get: () => place.zoom,
    set: (value: number) => change({ zoom: Number(value) }),
});

function draw(): void {
    if (canvas.value !== null) {
        drawBackground(canvas.value, props.source, place);
    }
}

onMounted(draw);
watch(place, draw);

function change(values: Partial<ImagePlacement>): void {
    Object.assign(
        place,
        clampPlacement(props.source, { ...place, ...values }),
    );
}

/** Geser gambar sejauh piksel kanvas, mengikuti arah di layar. */
function pan(x: number, y: number): void {
    const radians = (-place.angle * Math.PI) / 180;
    const scale = placementScale(props.source, place);

    change({
        x:
            place.x -
            ((x * Math.cos(radians) - y * Math.sin(radians)) / scale) *
                (place.flipX ? -1 : 1),
        y:
            place.y -
            ((x * Math.sin(radians) + y * Math.cos(radians)) / scale) *
                (place.flipY ? -1 : 1),
    });
}

/** Cermin menurut layar, jadi arah putarannya ikut terbalik. */
function flip(axis: 'flipX' | 'flipY'): void {
    change({ angle: -place.angle, [axis]: !place[axis] });
}

const pointers = new Map<number, { x: number; y: number }>();

function spread(): number {
    const [first, second] = [...pointers.values()];

    return Math.hypot(first.x - second.x, first.y - second.y);
}

function onPointerDown(event: PointerEvent): void {
    frame.value?.setPointerCapture(event.pointerId);
    pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
}

function onPointerMove(event: PointerEvent): void {
    const previous = pointers.get(event.pointerId);

    if (previous === undefined || frame.value === null) {
        return;
    }

    const before = pointers.size === 2 ? spread() : 0;
    pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

    if (pointers.size === 2 && before > 0) {
        change({ zoom: (place.zoom * spread()) / before });
    }

    // Saat dua jari, tiap jari menyumbang separuh gerakannya.
    const ratio =
        BACKGROUND.width / frame.value.clientWidth / pointers.size;
    pan(
        (event.clientX - previous.x) * ratio,
        (event.clientY - previous.y) * ratio,
    );
}

function onPointerEnd(event: PointerEvent): void {
    pointers.delete(event.pointerId);
}

function onWheel(event: WheelEvent): void {
    change({ zoom: place.zoom * Math.exp(-event.deltaY * 0.0015) });
}

const keys: Record<string, () => void> = {
    ArrowLeft: () => pan(-20, 0),
    ArrowRight: () => pan(20, 0),
    ArrowUp: () => pan(0, -20),
    ArrowDown: () => pan(0, 20),
    '+': () => change({ zoom: place.zoom + 0.1 }),
    '=': () => change({ zoom: place.zoom + 0.1 }),
    '-': () => change({ zoom: place.zoom - 0.1 }),
};

function onKeydown(event: KeyboardEvent): void {
    const action = keys[event.key];

    if (action !== undefined) {
        event.preventDefault();
        action();
    }
}

async function finish(): Promise<{
    image: PreparedImage;
    placement: ImagePlacement;
}> {
    return {
        image: await exportBackground(props.source, place),
        placement: { ...place },
    };
}

defineExpose({ finish });
</script>

<template>
    <div class="flex flex-col gap-4">
        <div
            ref="frame"
            role="group"
            tabindex="0"
            aria-label="Letak gambar. Geser dengan tombol panah, perbesar dengan + dan -."
            class="mx-auto w-full max-w-[340px] cursor-grab touch-none rounded-xl outline-none select-none focus-visible:ring-2 focus-visible:ring-ring active:cursor-grabbing"
            @pointerdown="onPointerDown"
            @pointermove="onPointerMove"
            @pointerup="onPointerEnd"
            @pointercancel="onPointerEnd"
            @wheel.prevent="onWheel"
            @keydown="onKeydown"
        >
            <AccountCard :account="account" :holder="holder">
                <template #background>
                    <canvas
                        ref="canvas"
                        :width="BACKGROUND.width"
                        :height="BACKGROUND.height"
                        class="absolute inset-0 size-full"
                    />
                </template>
            </AccountCard>
        </div>

        <p class="text-xs text-muted-foreground">
            Geser gambar di kartu untuk memilih bagian yang tampil.
        </p>

        <div class="flex flex-wrap gap-2">
            <Button
                type="button"
                variant="secondary"
                size="icon"
                aria-label="Putar ke kiri"
                title="Putar ke kiri"
                @click="change({ angle: place.angle - 90 })"
            >
                <RotateCcw class="size-4" />
            </Button>
            <Button
                type="button"
                variant="secondary"
                size="icon"
                aria-label="Putar ke kanan"
                title="Putar ke kanan"
                @click="change({ angle: place.angle + 90 })"
            >
                <RotateCw class="size-4" />
            </Button>
            <Button
                type="button"
                variant="secondary"
                size="icon"
                aria-label="Balik mendatar"
                title="Balik mendatar"
                @click="flip('flipX')"
            >
                <FlipVertical2 class="size-4" />
            </Button>
            <Button
                type="button"
                variant="secondary"
                size="icon"
                aria-label="Balik tegak"
                title="Balik tegak"
                @click="flip('flipY')"
            >
                <FlipHorizontal2 class="size-4" />
            </Button>
            <Button
                type="button"
                variant="ghost"
                @click="change(centeredPlacement(source))"
            >
                <Undo2 class="size-4" />
                Atur ulang
            </Button>
        </div>

        <div class="flex items-center gap-2">
            <Button
                type="button"
                variant="ghost"
                size="icon"
                aria-label="Perkecil"
                title="Perkecil"
                :disabled="place.zoom <= 1"
                @click="change({ zoom: place.zoom - 0.2 })"
            >
                <ZoomOut class="size-4" />
            </Button>
            <input
                v-model="zoom"
                type="range"
                min="1"
                :max="MAX_ZOOM"
                step="0.01"
                aria-label="Zoom"
                class="min-w-0 flex-1 accent-primary"
            />
            <Button
                type="button"
                variant="ghost"
                size="icon"
                aria-label="Perbesar"
                title="Perbesar"
                :disabled="place.zoom >= MAX_ZOOM"
                @click="change({ zoom: place.zoom + 0.2 })"
            >
                <ZoomIn class="size-4" />
            </Button>
        </div>

        <label class="flex items-center gap-3 text-sm">
            Kemiringan
            <input
                v-model="tilt"
                type="range"
                min="-44"
                max="44"
                step="1"
                class="min-w-0 flex-1 accent-primary"
            />
            <span class="w-10 text-right tabular-nums"
                >{{ Math.round(tilt) }}°</span
            >
        </label>

        <div class="flex justify-end gap-2">
            <Button type="button" variant="ghost" @click="emit('cancel')">
                Batalkan
            </Button>
            <Button type="button" variant="secondary" @click="emit('done')">
                Pakai gambar
            </Button>
        </div>
    </div>
</template>
