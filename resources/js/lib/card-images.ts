/**
 * Menyiapkan logo & background kartu di browser sebelum dikirim.
 *
 * Gambar apa pun yang bisa dibuka browser (termasuk ICO dan SVG) digambar ulang
 * jadi PNG/JPEG kecil: server cukup menerima format raster, dan foto dari ponsel
 * tidak perlu diunggah utuh.
 */
export type PreparedImage = {
    file: File;
    /** Data URL untuk pratinjau. */
    preview: string;
};

/** Ukuran background yang disimpan, dengan rasio kartu. */
export const BACKGROUND = { width: 1070, height: 675 };
export const MAX_ZOOM = 5;
/** Foto diperkecil dulu supaya tetap ringan saat digeser. */
const SOURCE_LIMIT = 2600;
const LOGO_HEIGHT = 192;
const LOGO_MAX_RATIO = 2.2;

export class UnreadableImageError extends Error {}

async function load(source: Blob | string): Promise<HTMLImageElement> {
    const url =
        typeof source === 'string' ? source : URL.createObjectURL(source);
    const image = new Image();

    try {
        image.src = url;
        await image.decode();
    } catch {
        throw new UnreadableImageError();
    } finally {
        if (typeof source !== 'string') {
            URL.revokeObjectURL(url);
        }
    }

    return image;
}

function createCanvas(
    width: number,
    height: number,
): [HTMLCanvasElement, CanvasRenderingContext2D] {
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(width));
    canvas.height = Math.max(1, Math.round(height));
    const context = canvas.getContext('2d');

    if (context === null) {
        throw new UnreadableImageError();
    }

    context.imageSmoothingQuality = 'high';

    return [canvas, context];
}

async function toImage(
    canvas: HTMLCanvasElement,
    name: string,
    type: 'image/png' | 'image/jpeg',
): Promise<PreparedImage> {
    const blob = await new Promise<Blob | null>((resolve) =>
        canvas.toBlob(resolve, type, 0.86),
    );

    if (blob === null) {
        throw new UnreadableImageError();
    }

    return {
        file: new File([blob], name, { type }),
        preview: canvas.toDataURL(type, 0.86),
    };
}

/** Letak gambar di belakang bingkai kartu. */
export type ImagePlacement = {
    /** Titik gambar (piksel) yang berada di tengah kartu. */
    x: number;
    y: number;
    /** 1 berarti ukuran terkecil yang masih menutup seluruh kartu. */
    zoom: number;
    /** Derajat searah jarum jam, setelah pencerminan. */
    angle: number;
    flipX: boolean;
    flipY: boolean;
};

export async function loadBackground(
    source: Blob | string,
): Promise<HTMLCanvasElement> {
    const image = await load(source);
    const width = image.naturalWidth || BACKGROUND.width;
    const height = image.naturalHeight || BACKGROUND.height;
    const scale = Math.min(1, SOURCE_LIMIT / Math.max(width, height));
    const [canvas, context] = createCanvas(width * scale, height * scale);

    // Bagian transparan tidak boleh jadi hitam pekat di JPEG.
    context.fillStyle = '#17181a';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(image, 0, 0, canvas.width, canvas.height);

    return canvas;
}

export function centeredPlacement(source: HTMLCanvasElement): ImagePlacement {
    return {
        x: source.width / 2,
        y: source.height / 2,
        zoom: 1,
        angle: 0,
        flipX: false,
        flipY: false,
    };
}

/** Kotak pembatas kartu dilihat dari sumbu gambar yang diputar. */
function rotatedFrame(angle: number): { width: number; height: number } {
    const radians = (angle * Math.PI) / 180;
    const cos = Math.abs(Math.cos(radians));
    const sin = Math.abs(Math.sin(radians));

    return {
        width: BACKGROUND.width * cos + BACKGROUND.height * sin,
        height: BACKGROUND.width * sin + BACKGROUND.height * cos,
    };
}

export function placementScale(
    source: HTMLCanvasElement,
    { angle, zoom }: ImagePlacement,
): number {
    const frame = rotatedFrame(angle);

    return (
        Math.max(frame.width / source.width, frame.height / source.height) *
        zoom
    );
}

/** Batasi letaknya supaya kartu tidak pernah punya bagian kosong. */
export function clampPlacement(
    source: HTMLCanvasElement,
    placement: ImagePlacement,
): ImagePlacement {
    const next = {
        ...placement,
        zoom: Math.min(MAX_ZOOM, Math.max(1, placement.zoom)),
    };
    const frame = rotatedFrame(next.angle);
    const scale = placementScale(source, next);
    const clamp = (value: number, size: number, visible: number): number => {
        const margin = Math.min(size / 2, visible / scale / 2);

        return Math.min(size - margin, Math.max(margin, value));
    };

    next.x = clamp(next.x, source.width, frame.width);
    next.y = clamp(next.y, source.height, frame.height);

    return next;
}

export function drawBackground(
    canvas: HTMLCanvasElement,
    source: HTMLCanvasElement,
    placement: ImagePlacement,
): void {
    const context = canvas.getContext('2d');

    if (context === null) {
        throw new UnreadableImageError();
    }

    const scale = placementScale(source, placement);

    context.save();
    context.imageSmoothingQuality = 'high';
    context.translate(canvas.width / 2, canvas.height / 2);
    context.rotate((placement.angle * Math.PI) / 180);
    context.scale(
        placement.flipX ? -scale : scale,
        placement.flipY ? -scale : scale,
    );
    context.drawImage(source, -placement.x, -placement.y);
    context.restore();
}

export async function exportBackground(
    source: HTMLCanvasElement,
    placement: ImagePlacement,
): Promise<PreparedImage> {
    const [canvas] = createCanvas(BACKGROUND.width, BACKGROUND.height);
    drawBackground(canvas, source, placement);

    return toImage(canvas, 'background.jpg', 'image/jpeg');
}

/**
 * Logo transparan diberi alas supaya terbaca di kartu warna apa pun: putih,
 * atau gelap kalau logonya sendiri putih.
 */
export async function prepareLogo(
    source: Blob | string,
): Promise<PreparedImage> {
    const image = await load(source);
    // SVG tanpa ukuran melaporkan 0.
    const width = image.naturalWidth || LOGO_HEIGHT;
    const height = image.naturalHeight || LOGO_HEIGHT;
    const [probe, probeContext] = createCanvas(48, 48);
    probeContext.drawImage(image, 0, 0, probe.width, probe.height);
    const { transparent, bright } = inspect(
        probeContext.getImageData(0, 0, probe.width, probe.height).data,
    );

    const ratio = Math.min(LOGO_MAX_RATIO, Math.max(1, width / height));
    const [canvas, context] = createCanvas(LOGO_HEIGHT * ratio, LOGO_HEIGHT);
    const padding = transparent ? LOGO_HEIGHT * 0.1 : 0;
    const scale = Math.min(
        (canvas.width - padding * 2) / width,
        (canvas.height - padding * 2) / height,
    );

    context.fillStyle = transparent && bright ? '#1f2226' : '#ffffff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(
        image,
        (canvas.width - width * scale) / 2,
        (canvas.height - height * scale) / 2,
        width * scale,
        height * scale,
    );

    return toImage(canvas, 'logo.png', 'image/png');
}

function inspect(pixels: Uint8ClampedArray): {
    transparent: boolean;
    bright: boolean;
} {
    let clear = 0;
    let solid = 0;
    let luminance = 0;

    for (let index = 0; index < pixels.length; index += 4) {
        if (pixels[index + 3] < 128) {
            clear += 1;
            continue;
        }

        solid += 1;
        luminance +=
            (pixels[index] * 0.2126 +
                pixels[index + 1] * 0.7152 +
                pixels[index + 2] * 0.0722) /
            255;
    }

    return {
        transparent: clear > (clear + solid) * 0.02,
        bright: solid > 0 && luminance / solid > 0.8,
    };
}
