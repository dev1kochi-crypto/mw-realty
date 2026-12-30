<template>
    <CrmModal :open="open" title="Auto-fill with AI" size="lg" scrollable @close="close">
        <!-- 1. Pick the document, or paste a description -->
        <div v-if="step === 'pick'">
            <div class="property-segmented property-segmented--wide mb-3" role="radiogroup" aria-label="Read from">
                <input id="autofillModeFile" v-model="mode" type="radio" class="btn-check" value="file"><label for="autofillModeFile"><i class="fas fa-file-arrow-up me-1"></i>PDF / image</label>
                <input id="autofillModeText" v-model="mode" type="radio" class="btn-check" value="text"><label for="autofillModeText"><i class="fas fa-align-left me-1"></i>Paste a description</label>
            </div>
            <p v-if="mode === 'file'" class="text-muted small mb-3">
                Upload a brochure, listing sheet, permit or floor plan — as a <strong>PDF</strong> or a <strong>photo / scan</strong> (JPG, PNG).
                The AI reads it and fills in the matching fields. You check everything before it goes into the form; nothing is saved until you save the listing.
            </p>
            <p v-else class="text-muted small mb-3">
                Paste or type a description of the property — an owner's message, a listing text, your notes.
                The AI reads it and fills in the matching fields (price, size, bedrooms, location, features…). You check everything before it goes into the form; nothing is saved until you save the listing.
            </p>
            <template v-if="mode === 'text'">
                <textarea v-model="text" class="form-control autofill-text" rows="9" maxlength="24000"
                    placeholder="e.g. Spacious 2 bedroom apartment for sale in Dubai Marina, 1,250 sq.ft, high floor with full sea view, 2 bathrooms, 1 parking, furnished. Pool, gym and 24h security. AED 1,450,000."></textarea>
                <div class="d-flex justify-content-between align-items-center mt-2">
                    <small class="text-muted">{{ text.length.toLocaleString('en-US') }} / 24,000 characters</small>
                    <button type="button" class="btn btn-portal-primary btn-sm" :disabled="text.trim().length < 20" @click="readText">
                        <i class="fas fa-wand-magic-sparkles me-1"></i>Read description
                    </button>
                </div>
            </template>
            <label v-else class="autofill-drop" :class="{ 'is-hover': hover }" @dragover.prevent="hover = true" @dragleave="hover = false" @drop.prevent="onDrop">
                <input type="file" class="d-none" accept=".pdf,image/jpeg,image/png,image/webp" @change="pick($event.target.files[0]); $event.target.value = ''">
                <span class="autofill-drop-icon"><i class="fas fa-file-arrow-up"></i></span>
                <strong>Drop a PDF or image here, or click to choose</strong>
                <small>PDF, JPG, PNG or WebP · max 10 MB</small>
            </label>
            <div v-if="mode === 'file'" class="autofill-tips">
                <span><i class="fas fa-check"></i>Brochures &amp; listing sheets</span>
                <span><i class="fas fa-check"></i>Permit / Trakheesi documents</span>
                <span><i class="fas fa-check"></i>Photos of printed sheets</span>
            </div>
            <div v-if="error" class="alert alert-warning small mt-3 mb-0"><i class="fas fa-triangle-exclamation me-1"></i>{{ error }}</div>
        </div>

        <!-- 2. Reading -->
        <div v-else-if="step === 'reading'" class="autofill-reading">
            <div class="autofill-scan"><i class="fas" :class="!file ? 'fa-file-lines' : file.type === 'application/pdf' ? 'fa-file-pdf' : 'fa-file-image'"></i><span class="autofill-scan-line"></span></div>
            <div class="fw-semibold mt-3">Reading {{ sourceName }}…</div>
            <div class="text-muted small">Finding the price, size, bedrooms, location, features and more. This takes a few seconds.</div>
        </div>

        <!-- 3. Review -->
        <div v-else-if="step === 'review'">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                <div class="small"><strong>{{ rows.length }}</strong> details found in <strong>{{ sourceName }}</strong>. Untick anything you don't want.</div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-sm portal-btn-ghost" @click="rows.forEach((r) => (r.on = true))">Select all</button>
                    <button type="button" class="btn btn-sm portal-btn-ghost" @click="rows.forEach((r) => (r.on = false))">Clear</button>
                </div>
            </div>
            <div v-if="!rows.length" class="alert alert-warning small">No listing details could be found in {{ file ? 'this document. Try another file or a clearer photo.' : 'this description. Add more details (price, size, bedrooms, location) and try again.' }}</div>
            <div v-for="group in groups" :key="group.name" class="autofill-group">
                <div class="autofill-group-title">{{ group.name }}</div>
                <label v-for="row in group.rows" :key="row.id" class="autofill-row" :class="{ 'is-off': !row.on }">
                    <input v-model="row.on" type="checkbox" class="form-check-input mt-0" :disabled="row.locked">
                    <span class="autofill-row-label">{{ row.label }}</span>
                    <span class="autofill-row-value">
                        <span :class="{ 'autofill-multiline': row.multiline }">{{ row.display }}</span>
                        <small v-if="row.locked" class="text-muted d-block"><i class="fas fa-lock me-1"></i>Locked by the verified permit — kept as is</small>
                        <small v-else-if="row.current" class="text-warning d-block"><i class="fas fa-arrow-right-arrow-left me-1"></i>Replaces “{{ row.current }}”</small>
                    </span>
                </label>
            </div>
        </div>

        <template #footer>
            <template v-if="step === 'review'">
                <button type="button" class="btn portal-btn-ghost me-auto" @click="reset"><i class="fas fa-rotate-left me-1"></i>{{ file ? 'Another document' : 'Edit description' }}</button>
                <button type="button" class="btn portal-btn-ghost" @click="close">Cancel</button>
                <button type="button" class="btn btn-portal-primary" :disabled="!selectedCount" @click="apply">
                    <i class="fas fa-wand-magic-sparkles me-1"></i>Fill {{ selectedCount }} {{ selectedCount === 1 ? 'field' : 'fields' }}
                </button>
            </template>
            <button v-else type="button" class="btn portal-btn-ghost" @click="close">Cancel</button>
        </template>
    </CrmModal>
</template>

<script setup>
/**
 * Listing form › "Auto-fill with AI" (POST /properties/autofill → PropertyAutofill): upload a
 * PDF or a photo of a brochure / listing sheet / permit — or paste a description — review what the AI found (with what each one
 * replaces), then fill the ticked ones into the form. Text goes into the form's source language and
 * is auto-translated like typing it would be; feature lists are added to what's already ticked.
 */
import { computed, inject, ref } from 'vue';
import CrmModal from '../../../components/CrmModal.vue';
import http from '../../../api/http';
import { useToast } from '../../../composables/useToast';
import { ICON_COLUMNS } from './useListingForm';

defineProps({ open: { type: Boolean, default: false } });
const emit = defineEmits(['close']);

const f = inject('listingForm');
const { success: toastSuccess } = useToast();

const step = ref('pick');
const file = ref(null);
const error = ref('');
const hover = ref(false);
const rows = ref([]);
const mode = ref('file'); // 'file' | 'text' (pasted description)
const text = ref('');
const sourceName = computed(() => file.value?.name ?? 'your description');

const LABELS = {
    listing_type: 'Purpose', completion_status: 'Completion', property_type: 'Property type', category: 'Category', location: 'Location',
    emirate: 'Emirate', rental_period: 'Rent period', furnished: 'Furnishing', bedrooms: 'Bedrooms', bathrooms: 'Bathrooms', sqft: 'Size (sq.ft)',
    price: 'Price', currency: 'Currency', developer: 'Developer', unit_number: 'Unit number', owner_name: 'Owner', year_built: 'Year built',
    floor: 'Floor', parking: 'Parking', garage: 'Garage', cheques: 'Cheques', security_deposit: 'Security deposit', view: 'View',
    permit_number: 'Permit number', rera_id: 'RERA ID', postal_code: 'Postal code', video_tour_url: 'Video tour', virtual_tour_url: '360° tour',
    title: 'Title', description: 'Description', key_features: 'Key features', address: 'Address', community: 'Community', city: 'City', country: 'Country',
    amenities: 'Amenities', easy_access: 'Easy access', property_attributes: 'Attributes',
};
const GROUP_OF = (key, kind) => {
    if (kind === 'list') return 'Features';
    if (kind === 'text') return ['address', 'community', 'city', 'country'].includes(key) ? 'Location' : 'Listing text';
    if (['location', 'emirate', 'postal_code'].includes(key)) return 'Location';
    if (['permit_number', 'rera_id'].includes(key)) return 'Permit';
    return 'Property details';
};
const SELECT_NAME = { furnished: 'furnishing' };

const selectedCount = computed(() => rows.value.filter((r) => r.on).length);
const groups = computed(() => {
    const order = ['Property details', 'Location', 'Listing text', 'Features', 'Permit'];
    return order.map((name) => ({ name, rows: rows.value.filter((r) => r.group === name) })).filter((g) => g.rows.length);
});

function onDrop(event) {
    hover.value = false;
    pick(event.dataTransfer?.files?.[0]);
}

async function pick(chosen) {
    if (!chosen) return;
    error.value = '';
    if (chosen.size > 10 * 1024 * 1024) { error.value = 'That file is over 10 MB — please choose a smaller one.'; return; }
    file.value = chosen;
    const body = new FormData();
    body.append('document', chosen);
    await read(body, 'Nothing in the form was changed.', 'Please choose the file again in a minute.');
}

async function readText() {
    if (text.value.trim().length < 20) return;
    error.value = '';
    file.value = null;
    const body = new FormData();
    body.append('text', text.value);
    await read(body, 'Your text is still here.', 'Please try again in a minute.');
}

async function read(body, kept, retry) {
    const whatNow = `${kept} ${retry}`;
    step.value = 'reading';
    try {
        body.append('language', f.state.source);
        const { data } = await http.post('/properties/autofill', body);
        if (!data?.fields) throw new Error('Not the CRM\'s reply');
        rows.value = buildRows(data);
        step.value = 'review';
    } catch (e) {
        // No message = the reply didn't come from the CRM: the connection dropped, or the web host answered with its own error page.
        const status = e.response?.status;
        if (status === 429) error.value = `Too many readings in a row. ${whatNow}`;
        else if (e.response?.data?.message) error.value = e.response.data.message;
        // The CRM's own 403 always has a message, so this one is the web host's (e.g. its firewall): waiting doesn't change it.
        else if (status === 403) error.value = `The web server blocked this request before it reached the CRM (error 403). ${kept} Trying again will not help. Please tell your administrator.`;
        else if (status) error.value = `The server could not finish the reading (error ${status}). ${whatNow}`;
        else error.value = `${e.isAxiosError ? 'The connection was lost before the answer arrived.' : 'The server sent an unexpected reply.'} ${whatNow}`;
        step.value = 'pick';
    }
}

const selectLabel = (key, value) => {
    const option = (f.state.options.selects?.[SELECT_NAME[key] ?? key] ?? []).find((o) => String(o.value) === String(value));
    return option ? (option.labels?.en ?? Object.values(option.labels ?? {})[0] ?? value) : value;
};
const listLabels = (column, values) => {
    const list = Object.values(f.state.options.option_lists ?? {}).find((l) => l.column === column);
    return values.map((v) => list?.options.find((o) => o.value === v)?.label ?? v);
};
const money = (v) => Number(v).toLocaleString('en-US');

function buildRows(data) {
    const out = [];
    const isSelect = (key) => !!f.state.options.selects?.[SELECT_NAME[key] ?? key];
    Object.entries(data.fields || {}).forEach(([key, value]) => {
        const current = f.form[key] !== '' && f.form[key] !== null && String(f.form[key]) !== String(value) ? f.form[key] : '';
        const show = (v) => (isSelect(key) ? selectLabel(key, v) : ['price', 'security_deposit', 'sqft'].includes(key) ? money(v) : v);
        out.push({ id: `f:${key}`, kind: 'field', key, value, label: LABELS[key] ?? key, display: show(value), current: current ? show(current) : '', locked: f.isLocked(key), on: !f.isLocked(key), group: GROUP_OF(key, 'field') });
    });
    Object.entries(data.translations || {}).forEach(([key, value]) => {
        const now = f.form.translations[f.state.source]?.[key] ?? '';
        out.push({ id: `t:${key}`, kind: 'text', key, value, label: LABELS[key] ?? key, display: value, multiline: ['description', 'key_features'].includes(key), current: now && now !== value ? truncate(now) : '', locked: false, on: true, group: GROUP_OF(key, 'text') });
    });
    Object.entries(data.lists || {}).forEach(([column, values]) => {
        const added = values.filter((v) => !(f.form[column] ?? []).includes(v));
        if (!added.length) return;
        out.push({ id: `l:${column}`, kind: 'list', key: column, value: added, label: LABELS[column] ?? column, display: listLabels(column, added).join(', '), current: '', locked: false, on: true, group: 'Features' });
    });
    return out;
}
const truncate = (s) => (String(s).length > 60 ? `${String(s).slice(0, 60)}…` : String(s));

function apply() {
    let count = 0;
    const source = f.state.source;
    rows.value.filter((r) => r.on && !r.locked).forEach((row) => {
        if (row.kind === 'field') f.form[row.key] = String(row.value);
        else if (row.kind === 'text') {
            f.form.translations[source][row.key] = row.value;
            f.onTranslatedInput(source, row.key); // auto-translate + slug, as if typed
        } else if (row.kind === 'list' && Object.values(ICON_COLUMNS).includes(row.key)) {
            f.form[row.key] = [...new Set([...(f.form[row.key] ?? []), ...row.value])];
        }
        count += 1;
    });
    toastSuccess(`Filled ${count} ${count === 1 ? 'field' : 'fields'} from ${sourceName.value}. Check the tabs, add photos, then save.`);
    close();
}

function reset() {
    step.value = 'pick';
    file.value = null;
    rows.value = [];
    error.value = '';
}
function close() {
    reset();
    mode.value = 'file';
    text.value = '';
    emit('close');
}
</script>

<style scoped>
.autofill-drop { display: flex; flex-direction: column; align-items: center; gap: .35rem; padding: 2rem 1rem; border: 2px dashed #d6dae6; border-radius: 16px; background: #fafbfd; cursor: pointer; text-align: center; transition: border-color .15s, background .15s; }
.autofill-drop:hover, .autofill-drop.is-hover { border-color: var(--portal-primary, #6d5dfc); background: #f5f4ff; }
.autofill-drop-icon { width: 54px; height: 54px; border-radius: 16px; display: flex; align-items: center; justify-content: center; font-size: 1.4rem; color: #fff; background: linear-gradient(135deg, #6d5dfc, #2fa4ff); box-shadow: 0 8px 20px rgba(109, 93, 252, .3); margin-bottom: .35rem; }
.autofill-drop small { color: #6b7094; }
.autofill-tips { display: flex; flex-wrap: wrap; gap: .4rem 1rem; margin-top: .8rem; font-size: .76rem; color: #5b6070; }
.autofill-tips i { color: #10b981; margin-right: .3rem; }
.autofill-text { font-size: .86rem; resize: vertical; min-height: 180px; }
.autofill-reading { text-align: center; padding: 2rem 1rem; }
.autofill-scan { position: relative; width: 74px; height: 92px; margin: 0 auto; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 2.2rem; color: #6d5dfc; background: #f3f1ff; overflow: hidden; }
.autofill-scan-line { position: absolute; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, transparent, #2fa4ff, transparent); box-shadow: 0 0 12px #2fa4ff; animation: autofill-scan 1.4s ease-in-out infinite; }
@keyframes autofill-scan { 0% { top: 6%; } 50% { top: 92%; } 100% { top: 6%; } }
.autofill-group { margin-top: .9rem; }
.autofill-group-title { font-size: .72rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: #6b7094; margin-bottom: .35rem; }
.autofill-row { display: grid; grid-template-columns: auto 140px 1fr; gap: .75rem; align-items: start; padding: .55rem .7rem; border: 1px solid #eef0f6; border-radius: 10px; margin-bottom: .35rem; cursor: pointer; background: #fff; }
.autofill-row:hover { border-color: #d9dcf5; }
.autofill-row.is-off { opacity: .5; }
.autofill-row input { margin-top: .2rem !important; }
.autofill-row-label { font-size: .8rem; font-weight: 600; color: #3b4064; }
.autofill-row-value { font-size: .82rem; color: #1f2340; min-width: 0; word-break: break-word; }
.autofill-multiline { white-space: pre-line; display: -webkit-box; -webkit-line-clamp: 5; -webkit-box-orient: vertical; overflow: hidden; }
@media (max-width: 575px) { .autofill-row { grid-template-columns: auto 1fr; } .autofill-row-value { grid-column: 2; } }
</style>
