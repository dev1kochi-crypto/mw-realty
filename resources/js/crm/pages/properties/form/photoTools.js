/**
 * Browser-side photo helpers for the property gallery: render a rotated/cropped/resized JPEG and
 * shrink photos that are above the server's 4096 KB upload limit.
 */
export const MAX_BYTES = 4096 * 1024;

export function formatSize(bytes) {
    if (!bytes) return '—';
    return bytes >= 1024 * 1024 ? (bytes / 1024 / 1024).toFixed(1) + ' MB' : Math.round(bytes / 1024) + ' KB';
}

export function loadImage(file) {
    return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.onload = () => { URL.revokeObjectURL(url); resolve(img); };
        img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('unreadable image')); };
        img.src = url;
    });
}

/**
 * @param {HTMLImageElement} image
 * @param {{rotation?: number, crop?: {x,y,w,h}, maxWidth?: number, quality?: number}} opts
 *        crop is in the rotated image's pixels; maxWidth 0 keeps the size.
 */
export function renderJpeg(image, { rotation = 0, crop = null, maxWidth = 0, quality = 0.82 } = {}) {
    const nw = image.naturalWidth;
    const nh = image.naturalHeight;
    const quarter = rotation % 180 !== 0;
    const rw = quarter ? nh : nw;
    const rh = quarter ? nw : nh;

    // 1. Rotate the full image.
    const rotated = document.createElement('canvas');
    rotated.width = rw;
    rotated.height = rh;
    const rctx = rotated.getContext('2d');
    rctx.translate(rw / 2, rh / 2);
    rctx.rotate((rotation * Math.PI) / 180);
    rctx.drawImage(image, -nw / 2, -nh / 2);

    // 2. Crop + resize onto a white background (JPEG has no transparency).
    const c = crop ?? { x: 0, y: 0, w: rw, h: rh };
    const ratio = maxWidth && c.w > maxWidth ? maxWidth / c.w : 1;
    const out = document.createElement('canvas');
    out.width = Math.max(1, Math.round(c.w * ratio));
    out.height = Math.max(1, Math.round(c.h * ratio));
    const ctx = out.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, out.width, out.height);
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(rotated, c.x, c.y, c.w, c.h, 0, 0, out.width, out.height);

    return new Promise((resolve) => out.toBlob((blob) => resolve(blob), 'image/jpeg', quality));
}

/** Shrinks a photo until it fits under MAX_BYTES (smaller width, then lower quality). Returns a File. */
export async function compressImage(file, target = MAX_BYTES) {
    const image = await loadImage(file);
    const name = file.name.replace(/\.[^.]+$/, '') + '.jpg';
    const steps = [[2560, 0.85], [1920, 0.82], [1920, 0.72], [1600, 0.7], [1280, 0.65]];
    let blob = null;
    for (const [maxWidth, quality] of steps) {
        blob = await renderJpeg(image, { maxWidth, quality });
        if (blob.size <= target) break;
    }
    return new File([blob], name, { type: 'image/jpeg' });
}
