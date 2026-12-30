<template>
    <CrmModal :open="open" title="Edit Photo" size="lg" @close="$emit('close')">
        <div class="photo-editor">
            <div class="photo-editor-stage" ref="stage">
                <div v-if="!loaded" class="text-center text-muted py-5"><i class="fas fa-spinner fa-spin me-1"></i>Loading photo…</div>
                <div v-show="loaded && !showWatermark" class="photo-editor-canvas-wrap" :style="{ width: view.w + 'px', height: view.h + 'px' }">
                    <canvas ref="canvas"></canvas>
                    <div class="photo-editor-crop" :style="cropStyle" @pointerdown.prevent="startDrag($event, 'move')">
                        <span v-for="h in HANDLES" :key="h" class="photo-editor-handle" :class="'is-' + h" @pointerdown.stop.prevent="startDrag($event, h)"></span>
                    </div>
                </div>
                <div v-if="showWatermark" class="photo-editor-preview">
                    <div v-if="previewLoading" class="text-muted py-5"><i class="fas fa-spinner fa-spin me-1"></i>Applying your watermark…</div>
                    <img v-else-if="previewUrl" :src="previewUrl" alt="Watermark preview">
                    <div v-else class="text-danger small py-5">{{ previewError }}</div>
                </div>
            </div>

            <div class="photo-editor-tools">
                <div class="photo-editor-group">
                    <div class="photo-editor-label">Crop</div>
                    <div class="btn-group btn-group-sm flex-wrap">
                        <button v-for="a in ASPECTS" :key="a.label" type="button" class="btn portal-btn-ghost" :class="{ active: aspect === a.value }" :disabled="showWatermark" @click="setAspect(a.value)">{{ a.label }}</button>
                    </div>
                </div>
                <div class="photo-editor-group">
                    <div class="photo-editor-label">Rotate</div>
                    <div class="btn-group btn-group-sm">
                        <button type="button" class="btn portal-btn-ghost" :disabled="showWatermark" title="Rotate left" @click="rotate(-90)"><i class="fas fa-undo"></i></button>
                        <button type="button" class="btn portal-btn-ghost" :disabled="showWatermark" title="Rotate right" @click="rotate(90)"><i class="fas fa-redo"></i></button>
                        <button type="button" class="btn portal-btn-ghost" :disabled="showWatermark" @click="reset">Reset</button>
                    </div>
                </div>
                <div class="photo-editor-group">
                    <div class="photo-editor-label">Max width</div>
                    <select v-model.number="maxWidth" class="form-select form-select-sm">
                        <option v-for="w in WIDTHS" :key="w" :value="w">{{ w ? w + ' px' : 'Original' }}</option>
                    </select>
                </div>
                <div class="photo-editor-group">
                    <div class="photo-editor-label">Quality <span class="text-muted">{{ Math.round(quality * 100) }}%</span></div>
                    <input v-model.number="quality" type="range" class="form-range" min="0.5" max="0.95" step="0.05">
                </div>
                <div class="photo-editor-sizes">
                    <div><span class="text-muted">Original</span><strong>{{ formatSize(file?.size) }}</strong><small>{{ natural.w }}×{{ natural.h }}</small></div>
                    <i class="fas fa-arrow-right text-muted"></i>
                    <div><span class="text-muted">After</span><strong :class="{ 'text-success': outSize && outSize < (file?.size ?? 0) }">{{ outSize ? formatSize(outSize) : '…' }}</strong><small>{{ outDims.w }}×{{ outDims.h }}</small></div>
                </div>
                <div v-if="outSize > MAX_BYTES" class="text-danger small">Still above the 4096 KB limit — lower the quality or the max width.</div>
                <div class="form-check form-switch">
                    <input id="photoEditorWatermark" v-model="showWatermark" class="form-check-input" type="checkbox">
                    <label class="form-check-label small" for="photoEditorWatermark">Preview with watermark</label>
                </div>
                <div class="small text-muted">Your watermark is added automatically when the listing is saved.</div>
            </div>
        </div>
        <template #footer>
            <button type="button" class="btn portal-btn-ghost" @click="$emit('close')">Cancel</button>
            <button type="button" class="btn btn-primary" :disabled="!loaded || saving" @click="apply">
                <i class="fas fa-check me-1"></i>Apply
            </button>
        </template>
    </CrmModal>
</template>

<script setup>
/**
 * Crop / rotate / compress a newly picked gallery photo before it is uploaded with the listing.
 * Everything happens in the browser on a canvas; the result is a JPEG File. The watermark itself
 * is stamped by the server on upload — "Preview with watermark" asks
 * POST /properties/images/preview to show how the saved photo will look.
 */
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import CrmModal from '../../../components/CrmModal.vue';
import http from '../../../api/http';
import { compressImage, formatSize, MAX_BYTES, renderJpeg } from './photoTools';

const props = defineProps({
    open: { type: Boolean, default: false },
    file: { type: File, default: null },
    propertyId: { type: [Number, String], default: null },
});
const emit = defineEmits(['close', 'apply']);

const ASPECTS = [
    { label: 'Free', value: 0 },
    { label: '4:3', value: 4 / 3 },
    { label: '16:9', value: 16 / 9 },
    { label: '3:2', value: 3 / 2 },
    { label: '1:1', value: 1 },
];
const WIDTHS = [0, 2560, 1920, 1600, 1200];
const HANDLES = ['nw', 'ne', 'sw', 'se'];
const MIN = 40; // smallest crop side, in source pixels

const stage = ref(null);
const canvas = ref(null);
const loaded = ref(false);
const saving = ref(false);
const aspect = ref(0);
const rotation = ref(0);
const maxWidth = ref(1920);
const quality = ref(0.82);
const showWatermark = ref(false);
const previewUrl = ref('');
const previewLoading = ref(false);
const previewError = ref('');
const outSize = ref(0);
const natural = reactive({ w: 0, h: 0 });
const view = reactive({ w: 0, h: 0, scale: 1 });
// Crop rectangle in the rotated image's pixel space.
const crop = reactive({ x: 0, y: 0, w: 0, h: 0 });
let image = null;
let sourceUrl = '';
let estimateTimer = null; // declared before the immediate watch below, which runs cleanup()

const rotatedSize = () => (rotation.value % 180 === 0 ? { w: natural.w, h: natural.h } : { w: natural.h, h: natural.w });
const outDims = computed(() => {
    const ratio = maxWidth.value && crop.w > maxWidth.value ? maxWidth.value / crop.w : 1;
    return { w: Math.round(crop.w * ratio), h: Math.round(crop.h * ratio) };
});
const cropStyle = computed(() => ({
    left: crop.x * view.scale + 'px', top: crop.y * view.scale + 'px',
    width: crop.w * view.scale + 'px', height: crop.h * view.scale + 'px',
}));

watch(() => [props.open, props.file], ([open, file]) => {
    if (open && file) load(file);
    else cleanup();
}, { immediate: true });

function load(file) {
    cleanup();
    loaded.value = false;
    aspect.value = 0;
    rotation.value = 0;
    showWatermark.value = false;
    sourceUrl = URL.createObjectURL(file);
    image = new Image();
    image.onload = async () => {
        natural.w = image.naturalWidth;
        natural.h = image.naturalHeight;
        loaded.value = true;
        await nextTick();
        resetCrop();
        draw();
    };
    image.src = sourceUrl;
}

function draw() {
    if (!image || !canvas.value) return;
    const { w, h } = rotatedSize();
    const room = Math.min(stage.value?.clientWidth || 640, 640);
    view.scale = Math.min(room / w, 420 / h, 1);
    view.w = Math.round(w * view.scale);
    view.h = Math.round(h * view.scale);
    const c = canvas.value;
    c.width = view.w;
    c.height = view.h;
    const ctx = c.getContext('2d');
    ctx.save();
    ctx.translate(view.w / 2, view.h / 2);
    ctx.rotate((rotation.value * Math.PI) / 180);
    const dw = natural.w * view.scale;
    const dh = natural.h * view.scale;
    ctx.drawImage(image, -dw / 2, -dh / 2, dw, dh);
    ctx.restore();
    estimate();
}

function resetCrop() {
    const { w, h } = rotatedSize();
    if (!aspect.value) Object.assign(crop, { x: 0, y: 0, w, h });
    else {
        let cw = w;
        let ch = cw / aspect.value;
        if (ch > h) { ch = h; cw = ch * aspect.value; }
        Object.assign(crop, { x: (w - cw) / 2, y: (h - ch) / 2, w: cw, h: ch });
    }
}

function setAspect(value) {
    aspect.value = value;
    resetCrop();
    estimate();
}
function rotate(deg) {
    rotation.value = (rotation.value + deg + 360) % 360;
    resetCrop();
    draw();
}
function reset() {
    rotation.value = 0;
    aspect.value = 0;
    maxWidth.value = 1920;
    quality.value = 0.82;
    resetCrop();
    draw();
}

// Drag: move the box, or pull a corner (keeping the ratio when one is chosen).
let drag = null;
function startDrag(event, mode) {
    drag = { mode, x: event.clientX, y: event.clientY, start: { ...crop } };
    window.addEventListener('pointermove', onDrag);
    window.addEventListener('pointerup', endDrag, { once: true });
}
function onDrag(event) {
    if (!drag) return;
    const { w: W, h: H } = rotatedSize();
    const dx = (event.clientX - drag.x) / view.scale;
    const dy = (event.clientY - drag.y) / view.scale;
    const s = drag.start;
    if (drag.mode === 'move') {
        crop.x = clamp(s.x + dx, 0, W - s.w);
        crop.y = clamp(s.y + dy, 0, H - s.h);
        return;
    }
    const left = drag.mode.includes('w');
    const top = drag.mode.includes('n');
    let w = clamp(left ? s.w - dx : s.w + dx, MIN, left ? s.x + s.w : W - s.x);
    let h = clamp(top ? s.h - dy : s.h + dy, MIN, top ? s.y + s.h : H - s.y);
    if (aspect.value) {
        if (w / h > aspect.value) w = h * aspect.value;
        else h = w / aspect.value;
    }
    crop.w = w;
    crop.h = h;
    crop.x = left ? s.x + s.w - w : s.x;
    crop.y = top ? s.y + s.h - h : s.y;
}
function endDrag() {
    window.removeEventListener('pointermove', onDrag);
    drag = null;
    estimate();
}
const clamp = (v, lo, hi) => Math.max(lo, Math.min(hi, v));

const settings = () => ({ rotation: rotation.value, crop: { ...crop }, maxWidth: maxWidth.value, quality: quality.value });

// Size of the result, re-measured shortly after the last change.
function estimate() {
    clearTimeout(estimateTimer);
    estimateTimer = setTimeout(async () => {
        if (!image) return;
        const blob = await renderJpeg(image, settings());
        outSize.value = blob.size;
    }, 250);
}
watch([maxWidth, quality], estimate);

watch(showWatermark, async (on) => {
    if (!on) return;
    previewLoading.value = true;
    previewError.value = '';
    try {
        const body = new FormData();
        body.append('image', await renderJpeg(image, settings()), 'preview.jpg');
        if (props.propertyId) body.append('property_id', props.propertyId);
        const res = await http.post('/properties/images/preview', body, { responseType: 'blob' });
        if (previewUrl.value) URL.revokeObjectURL(previewUrl.value);
        previewUrl.value = URL.createObjectURL(res.data);
    } catch {
        previewUrl.value = '';
        previewError.value = 'Could not load the watermark preview.';
    } finally {
        previewLoading.value = false;
    }
});

async function apply() {
    saving.value = true;
    try {
        let blob = await renderJpeg(image, settings());
        let file = new File([blob], jpegName(props.file.name), { type: 'image/jpeg' });
        if (file.size > MAX_BYTES) file = await compressImage(file);
        emit('apply', file);
    } finally {
        saving.value = false;
    }
}
const jpegName = (name) => name.replace(/\.[^.]+$/, '') + '.jpg';

function cleanup() {
    clearTimeout(estimateTimer);
    if (sourceUrl) URL.revokeObjectURL(sourceUrl);
    if (previewUrl.value) URL.revokeObjectURL(previewUrl.value);
    sourceUrl = '';
    previewUrl.value = '';
    outSize.value = 0;
    image = null;
}
onBeforeUnmount(cleanup);
</script>

<style scoped>
.photo-editor { display: grid; grid-template-columns: minmax(0, 1fr) 230px; gap: 1rem; }
.photo-editor-stage { display: flex; align-items: center; justify-content: center; min-height: 300px; background: #f1f3f6; border-radius: 10px; padding: .75rem; overflow: hidden; }
.photo-editor-canvas-wrap { position: relative; touch-action: none; user-select: none; }
.photo-editor-canvas-wrap canvas { display: block; }
.photo-editor-crop { position: absolute; border: 2px solid #fff; box-shadow: 0 0 0 9999px rgba(15, 23, 42, .55); cursor: move; }
.photo-editor-crop::before, .photo-editor-crop::after { content: ''; position: absolute; inset: 0; pointer-events: none; }
.photo-editor-crop::before { border-left: 1px solid rgba(255,255,255,.45); border-right: 1px solid rgba(255,255,255,.45); left: 33.33%; right: 33.33%; }
.photo-editor-crop::after { border-top: 1px solid rgba(255,255,255,.45); border-bottom: 1px solid rgba(255,255,255,.45); top: 33.33%; bottom: 33.33%; }
.photo-editor-handle { position: absolute; width: 14px; height: 14px; background: #fff; border: 2px solid #1f6feb; border-radius: 3px; z-index: 1; }
.photo-editor-handle.is-nw { left: -8px; top: -8px; cursor: nwse-resize; }
.photo-editor-handle.is-ne { right: -8px; top: -8px; cursor: nesw-resize; }
.photo-editor-handle.is-sw { left: -8px; bottom: -8px; cursor: nesw-resize; }
.photo-editor-handle.is-se { right: -8px; bottom: -8px; cursor: nwse-resize; }
.photo-editor-preview { text-align: center; }
.photo-editor-preview img { max-width: 100%; max-height: 420px; border-radius: 6px; }
.photo-editor-tools { display: flex; flex-direction: column; gap: .8rem; }
.photo-editor-label { font-size: .78rem; font-weight: 600; margin-bottom: .3rem; }
.photo-editor-sizes { display: flex; align-items: center; justify-content: space-between; gap: .5rem; padding: .6rem; border: 1px solid #e5e7eb; border-radius: 8px; font-size: .78rem; }
.photo-editor-sizes > div { display: flex; flex-direction: column; }
.photo-editor-sizes small { color: #6b7280; }
@media (max-width: 767px) { .photo-editor { grid-template-columns: 1fr; } }
</style>
