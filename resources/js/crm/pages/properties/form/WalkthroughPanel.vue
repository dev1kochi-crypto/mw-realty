<template>
    <div v-if="state && state.enabled" class="walkthrough-panel">
        <div class="walkthrough-panel-head">
            <div class="walkthrough-panel-icon"><i class="fas fa-film"></i></div>
            <div class="flex-grow-1">
                <div class="walkthrough-panel-title">Cinematic walkthrough <span class="badge walkthrough-badge">AI</span></div>
                <div class="walkthrough-panel-hint">
                    Turns your saved photos into a short film that moves through the property like a camera operator —
                    shown on the property page. Uses all your photos in the order above, so put them in walking order
                    (entrance → living → kitchen → bedrooms → outside).
                    <template v-if="state.usage?.limit"> {{ state.usage.used }} of {{ state.usage.limit }} used this month.</template>
                </div>
            </div>
        </div>

        <div v-if="running" class="walkthrough-panel-progress">
            <div class="d-flex justify-content-between small mb-1">
                <span><i class="fas fa-spinner fa-spin me-1"></i>Making your film — this takes a few minutes, you can leave this page.</span>
                <span class="fw-semibold">{{ wt.progress?.done ?? 0 }}/{{ wt.progress?.total ?? 0 }} scenes</span>
            </div>
            <div class="progress" style="height: 6px"><div class="progress-bar progress-bar-striped progress-bar-animated" :style="{ width: percent + '%' }"></div></div>
        </div>

        <div v-else-if="wt?.status === 'ready'" class="walkthrough-panel-player">
            <WalkthroughPlayer :clips="wt.clips" :poster="wt.poster" />
            <div class="small text-muted mt-1">{{ wt.seconds }} s · made {{ when(wt.completed_at) }}<template v-if="wt.cost_usd"> · cost ${{ wt.cost_usd }}</template></div>
        </div>

        <div v-else-if="wt?.status === 'failed'" class="alert alert-warning small py-2 mb-2">
            <i class="fas fa-exclamation-triangle me-1"></i>The last walkthrough could not be made. {{ wt.error }}
        </div>

        <div class="d-flex flex-wrap gap-2 align-items-center mt-2">
            <button type="button" class="btn btn-sm btn-primary" :disabled="!canCreate || busy" @click="create">
                <span v-if="busy" class="spinner-border spinner-border-sm me-1"></span><i v-else class="fas fa-magic me-1"></i>{{ wt?.status === 'ready' ? 'Make a new walkthrough' : 'Create walkthrough' }}
            </button>
            <button v-if="wt?.status === 'ready'" type="button" class="btn btn-sm btn-outline-danger" :disabled="busy" @click="removeIt">
                <i class="fas fa-trash me-1"></i>Remove
            </button>
            <span v-if="blockerText && !running" class="small text-muted">{{ blockerText }}</span>
            <span v-else-if="canCreate && totalPhotos >= 2" class="small text-muted">
                All {{ estimate.photos }} photos · ~{{ estimate.seconds }} s film · about ${{ estimate.usd.toFixed(2) }}
                <template v-if="unsaved"> · {{ unsaved }} new photo{{ unsaved > 1 ? 's' : '' }} will be saved first</template>
            </span>
        </div>
    </div>
</template>

<script setup>
/**
 * Listing form › Images › Cinematic walkthrough (PropertyWalkthroughController). Shows the current
 * film, starts a new one and polls while it is being made.
 */
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue';
import http from '../../../api/http';
import { useConfirm } from '../../../composables/useConfirm';
import { useToast } from '../../../composables/useToast';
import WalkthroughPlayer from '../../../../components/WalkthroughPlayer.vue';

const props = defineProps({ propertyId: { type: [Number, String], required: true } });
const { confirm } = useConfirm();
const { error: toastError, success: toastSuccess } = useToast();

const state = ref(null);
const busy = ref(false);
let timer = null;

// Photos picked in this form but not uploaded yet count too: "Create" saves the listing first.
const f = inject('listingForm');
const unsaved = computed(() => f.state.gallery.filter((img) => !img.saved).length);
const totalPhotos = computed(() => f.state.gallery.length);
const estimate = computed(() => {
    const max = state.value?.max_photos || 0;
    const photos = max > 0 ? Math.min(totalPhotos.value, max) : totalPhotos.value;
    const clips = Math.max(0, photos - 1);
    const seconds = clips * (state.value?.segment_seconds || 5);
    return { photos, clips, seconds, usd: seconds * (state.value?.usd_per_second || 0.08) };
});
// Too few saved photos is fine when the unsaved ones make up the difference.
const canCreate = computed(() => !!state.value && (state.value.can_create || (state.value.blocker_code === 'photos' && totalPhotos.value >= 2)));
const blockerText = computed(() => (state.value?.blocker_code === 'photos' && totalPhotos.value >= 2 ? '' : state.value?.blocker));

/** Saves the listing (uploads the new photos) and refreshes the gallery from the server; false if it failed. */
async function saveListing() {
    const missing = f.missingRequired?.() ?? [];
    if (missing.length) {
        toastError(`Please fill in "${missing[0].label}" and save the listing first.`);
        return false;
    }
    try {
        await f.save();
        const { data } = await http.get(`/properties/${props.propertyId}/edit`);
        const saved = (data.property?.gallery ?? []).map((img) => ({ key: `s${img.number}`, saved: true, number: img.number, url: img.url }));
        f.state.gallery.splice(0, f.state.gallery.length, ...saved);
        return true;
    } catch (e) {
        toastError(e.response?.data?.message || 'Could not save the listing. Check the form and try again.');
        return false;
    }
}

const wt = computed(() => state.value?.walkthrough ?? null);
const running = computed(() => ['queued', 'generating'].includes(wt.value?.status));
const percent = computed(() => {
    const p = wt.value?.progress;
    return p?.total ? Math.max(6, Math.round((p.done / p.total) * 100)) : 6;
});

async function load() {
    try {
        const { data } = await http.get(`/properties/${props.propertyId}/walkthrough`);
        const wasRunning = running.value;
        state.value = data;
        if (wasRunning && wt.value?.status === 'ready') toastSuccess?.('Your walkthrough is ready.');
    } catch {
        state.value = null;
    }
    schedule();
}
function schedule() {
    clearTimeout(timer);
    if (running.value) timer = setTimeout(load, 8000);
}

async function create() {
    const e = estimate.value;
    const ok = await confirm({
        title: 'Create a cinematic walkthrough?',
        message: `The AI films a walk through all ${e.photos} photos, in the order shown: about ${e.seconds} seconds of film (${e.clips} scenes). `
            + `Estimated cost: about $${e.usd.toFixed(2)}. It takes a few minutes.`
            + (unsaved.value ? ` Your ${unsaved.value} new photo${unsaved.value > 1 ? 's are' : ' is'} saved with the listing first.` : ''),
        confirmText: unsaved.value ? 'Save & create' : 'Create',
        tone: 'primary',
    });
    if (!ok) return;
    busy.value = true;
    try {
        if (unsaved.value && !(await saveListing())) return;
        const { data } = await http.post(`/properties/${props.propertyId}/walkthrough`);
        state.value = data;
        schedule();
    } catch (e) {
        toastError(e.response?.data?.message || 'Could not start the walkthrough.');
    } finally {
        busy.value = false;
    }
}

async function removeIt() {
    if (!(await confirm({ title: 'Remove the walkthrough?', message: 'It will no longer show on the property page.', confirmText: 'Remove', tone: 'danger' }))) return;
    busy.value = true;
    try {
        const { data } = await http.delete(`/properties/${props.propertyId}/walkthrough`);
        state.value = data;
    } catch {
        toastError('Could not remove the walkthrough.');
    } finally {
        busy.value = false;
    }
}

const when = (iso) => (iso ? new Date(iso).toLocaleString() : '');

watch(() => props.propertyId, load, { immediate: true });
onBeforeUnmount(() => clearTimeout(timer));
</script>

<style scoped>
.walkthrough-panel { margin-top: 1.25rem; padding: 1rem 1.1rem; border-radius: 14px; border: 1px solid #e3e6f0; background: linear-gradient(135deg, #f8f7ff 0%, #f3f9ff 100%); }
.walkthrough-panel-head { display: flex; gap: .85rem; align-items: flex-start; }
.walkthrough-panel-icon { width: 40px; height: 40px; flex: none; border-radius: 12px; display: flex; align-items: center; justify-content: center; color: #fff; background: linear-gradient(135deg, #6d5dfc, #2fa4ff); box-shadow: 0 6px 16px rgba(109, 93, 252, .3); }
.walkthrough-panel-title { font-weight: 700; }
.walkthrough-badge { background: linear-gradient(135deg, #6d5dfc, #2fa4ff); font-size: .62rem; vertical-align: middle; }
.walkthrough-panel-hint { font-size: .8rem; color: #6b7280; margin-top: .15rem; }
.walkthrough-panel-progress { margin-top: .9rem; }
.walkthrough-panel-player { margin-top: .9rem; max-width: 560px; }
</style>
