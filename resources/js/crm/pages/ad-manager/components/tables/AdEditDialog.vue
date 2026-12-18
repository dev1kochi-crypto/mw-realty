<template>
    <CrmModal :open="!!target" :title="title" size="lg" scrollable @close="$emit('close')">
        <p v-if="loading" class="text-muted mb-0">Loading the ad…</p>
        <div v-else-if="loadError || !ad" class="alert alert-danger mb-0" role="alert">{{ loadError || 'The ad could not be loaded.' }}</div>

        <form v-else :id="formId" class="am-form" novalidate @submit.prevent="save">
            <!-- Meta: primary text, headline, description, website -->
            <template v-if="isMeta">
                <div class="am-f">
                    <label class="form-label" for="ae-msg">Primary text</label>
                    <textarea id="ae-msg" v-model="form.message" class="form-control" maxlength="2200" rows="5" required></textarea>
                    <span class="am-count" aria-hidden="true">{{ form.message.length }}/2200</span>
                </div>
                <div class="am-f">
                    <label class="form-label" for="ae-hl">Headline</label>
                    <input id="ae-hl" v-model="form.headline" class="form-control" maxlength="255" required>
                    <span class="am-count" aria-hidden="true">{{ form.headline.length }}/255</span>
                </div>
                <div class="am-f">
                    <label class="form-label" for="ae-desc">Description <span class="text-muted small">(optional)</span></label>
                    <input id="ae-desc" v-model="form.description" class="form-control" maxlength="255">
                    <span class="am-count" aria-hidden="true">{{ form.description.length }}/255</span>
                </div>
                <p v-if="ad.lead_form" class="text-muted small mb-0">This is a lead ad: people go to its instant form, so its destination stays as it is.</p>
                <div v-else class="am-f">
                    <label class="form-label" for="ae-link">Website URL</label>
                    <input id="ae-link" v-model="form.link" type="url" class="form-control" maxlength="1000" placeholder="https://">
                </div>
                <p class="text-muted small mb-0">The image or video, Page, Instagram account and button stay the same.</p>
            </template>

            <!-- Search ads (Google, Microsoft): headlines, descriptions, final URL, display path -->
            <template v-else>
                <fieldset class="am-f">
                    <legend class="am-legend">Headlines <span class="text-muted small fw-normal">(3 to 15, up to 30 characters each)</span></legend>
                    <div v-for="(h, i) in form.headlines.slice(0, shownHeadlines)" :key="`h${i}`" class="am-inline mb-1">
                        <label class="visually-hidden" :for="`ae-h${i}`">Headline {{ i + 1 }}</label>
                        <input :id="`ae-h${i}`" v-model="form.headlines[i]" class="form-control form-control-sm flex-grow-1" maxlength="30" :required="i < 3">
                        <span class="am-count" aria-hidden="true">{{ form.headlines[i].length }}/30</span>
                        <span v-if="h !== '' && ad.pins && ad.pins[h] !== undefined" class="am-tag" :title="`Pinned in ${platform}: it keeps its pin while its text stays the same`">Pinned</span>
                    </div>
                    <button v-if="shownHeadlines < 15" type="button" class="am-linkbtn" @click="shownHeadlines = 15">+ More headlines</button>
                </fieldset>
                <fieldset class="am-f">
                    <legend class="am-legend">Descriptions <span class="text-muted small fw-normal">(2 to 4, up to 90 characters each)</span></legend>
                    <div v-for="(d, i) in form.descriptions" :key="`d${i}`" class="am-inline mb-1">
                        <label class="visually-hidden" :for="`ae-d${i}`">Description {{ i + 1 }}</label>
                        <input :id="`ae-d${i}`" v-model="form.descriptions[i]" class="form-control form-control-sm flex-grow-1" maxlength="90" :required="i < 2">
                        <span class="am-count" aria-hidden="true">{{ form.descriptions[i].length }}/90</span>
                    </div>
                </fieldset>
                <div class="am-f">
                    <label class="form-label" for="ae-url">Final URL</label>
                    <input id="ae-url" v-model="form.final_url" type="url" class="form-control" maxlength="1000" required placeholder="https://">
                </div>
                <fieldset class="am-f">
                    <legend class="am-legend">Display path <span class="text-muted small fw-normal">(optional, up to 15 characters each)</span></legend>
                    <div class="am-inline">
                        <span class="text-muted small">{{ host }}/</span>
                        <label class="visually-hidden" for="ae-p1">Path 1</label>
                        <input id="ae-p1" v-model="form.path1" class="form-control form-control-sm am-w-8" maxlength="15" pattern="[^\s/]*">
                        <span>/</span>
                        <label class="visually-hidden" for="ae-p2">Path 2</label>
                        <input id="ae-p2" v-model="form.path2" class="form-control form-control-sm am-w-8" maxlength="15" pattern="[^\s/]*">
                    </div>
                </fieldset>
            </template>

            <div v-if="error" class="alert alert-danger py-2 small mb-2" role="alert">{{ error }}</div>
            <p class="text-muted small mb-0">Saving changes the live ad in {{ platform }}. {{ platform }} reviews the new text first, so the ad may show as under review for a while.</p>
        </form>

        <template #footer>
            <button type="button" class="btn btn-sm portal-btn-ghost" @click="$emit('close')">Cancel</button>
            <button v-if="ad && !loadError && !loading" type="submit" :form="formId" class="btn btn-sm btn-primary" :disabled="busy">Save changes</button>
        </template>
    </CrmModal>
</template>

<script setup>
/**
 * LeadSnap's ads/_ad_edit: one ad's text from the platform, in a dialog. Search ads (Google, Microsoft): 3–15 headlines, 2–4
 * descriptions, final URL and display path. Meta: primary text, headline, description and website. The platform reviews the new text.
 */
import { computed, reactive, ref, watch } from 'vue';
import http, { errorMessage } from '../../../../api/http';
import CrmModal from '../../../../components/CrmModal.vue';
import { useSubmit } from './tableUtils';

const props = defineProps({
    account: { type: Object, required: true },
    target: { type: Object, default: null },   // the row: {id, name}
});
const emit = defineEmits(['close', 'saved']);

const formId = 'am-ad-edit-form';
const loading = ref(false);
const loadError = ref('');
const ad = ref(null);
const shownHeadlines = ref(5);
const form = reactive({ message: '', headline: '', description: '', link: '', headlines: [], descriptions: [], final_url: '', path1: '', path2: '' });
const { busy, error, submit, reset } = useSubmit();

const isMeta = computed(() => props.account.provider === 'meta');
const platform = computed(() => props.account.short || 'The platform');
const name = computed(() => props.target?.name || '');
const title = computed(() => `Edit ad${name.value ? `: ${name.value.length > 50 ? `${name.value.slice(0, 50)}…` : name.value}` : ''}`);
const host = computed(() => {
    try { return new URL(form.final_url).host || 'example.com'; } catch (e) { return 'example.com'; }
});
const pad = (list, n) => [...(list || []).map((x) => String(x ?? '')), ...Array(Math.max(0, n - (list || []).length)).fill('')].slice(0, n);

watch(() => props.target, async (t) => {
    reset();
    ad.value = null;
    loadError.value = '';
    if (!t) return;
    loading.value = true;
    try {
        const res = await http.get(`/ad-manager/accounts/${props.account.id}/ads/${t.id}/edit`, { params: { name: t.name || '' } });
        if (res.data.error) loadError.value = res.data.error;
        const a = res.data.ad;
        ad.value = a || null;
        if (a) {
            Object.assign(form, {
                message: a.message || '', headline: a.headline || '', description: a.description || '', link: a.link || '',
                headlines: pad(a.headlines, 15), descriptions: pad(a.descriptions, 4), final_url: a.final_url || '', path1: a.path1 || '', path2: a.path2 || '',
            });
            shownHeadlines.value = Math.min(15, Math.max((a.headlines || []).length, 3) + 2);
        }
    } catch (e) {
        loadError.value = errorMessage(e, 'The ad could not be loaded. Try again.');
    } finally {
        loading.value = false;
    }
}, { immediate: true });

async function save() {
    reset();
    let body;
    if (isMeta.value) {
        if (!form.message.trim()) { error.value = 'Add the primary text.'; return; }
        if (!form.headline.trim()) { error.value = 'Add a headline.'; return; }
        body = { name: name.value, message: form.message, headline: form.headline, description: form.description, ...(ad.value.lead_form ? {} : { link: form.link }) };
    } else {
        const filled = (list) => list.filter((x) => x.trim() !== '').length;
        const msg = filled(form.headlines) < 3 ? 'Add at least 3 headlines.'
            : filled(form.descriptions) < 2 ? 'Add at least 2 descriptions.'
                : !form.path1.trim() && form.path2.trim() ? 'Fill in the first display path part before the second.'
                    : /[\s/]/.test(form.path1) || /[\s/]/.test(form.path2) ? 'Display path parts cannot contain spaces or slashes.'
                        : !form.final_url.trim() ? 'Add the final URL.' : '';
        if (msg) { error.value = msg; return; }
        body = { name: name.value, headlines: form.headlines, descriptions: form.descriptions, final_url: form.final_url, path1: form.path1, path2: form.path2 };
    }
    if (await submit('post', `/ad-manager/accounts/${props.account.id}/ads/${props.target.id}/edit`, body)) emit('saved');
}
</script>
