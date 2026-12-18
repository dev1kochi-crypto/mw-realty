<template>
    <form ref="form" class="am-mc" novalidate @submit.prevent="publish">
        <!-- Start: create a new campaign, or a new ad set / ad in an existing one -->
        <section v-show="stage === 'start'" class="portal-card am-bsec am-mc-start" data-start>
            <p v-if="data.draft" class="am-b-help">Continuing draft <strong>{{ data.draft.name }}</strong>, last saved {{ formatDateTime(data.draft.updated_at) }}. Choose the image again before publishing.</p>
            <div class="am-mc-modes" role="tablist">
                <label :class="{ 'is-on': f.mode === 'new' }"><input v-model="f.mode" type="radio" value="new"> Create new campaign</label>
                <label :class="{ 'is-on': f.mode === 'existing' }"><input v-model="f.mode" type="radio" value="existing"> New ad set or ad</label>
            </div>
            <div class="am-mc-tree-in">
                <div class="am-f">
                    <label class="form-label"><i class="fas fa-chart-simple"></i> Campaign</label>
                    <input v-if="f.mode === 'new'" ref="campaignName" v-model="f.campaign_name" maxlength="255" class="form-control" placeholder="Name this campaign" required
                           aria-label="Campaign name" :class="{ 'is-invalid': ctx.err('campaign_name') }">
                    <select v-else ref="targetCampaign" v-model="f.target_campaign" class="form-select" required aria-label="Campaign" :class="{ 'is-invalid': ctx.err('target_campaign') }">
                        <option value="">Choose a campaign…</option>
                        <option v-for="cp in data.campaignList || []" :key="cp.id" :value="String(cp.id)">{{ cp.name }}</option>
                    </select>
                    <div v-if="ctx.err('campaign_name', 'target_campaign')" class="invalid-feedback d-block">{{ ctx.err('campaign_name', 'target_campaign') }}</div>
                </div>
                <div class="am-f am-mc-in1">
                    <label class="form-label"><i class="fas fa-list"></i> Ad set</label>
                    <div class="am-mc-pair">
                        <select v-if="f.mode === 'existing'" v-model="f.adset_mode" class="form-select" aria-label="Ad set">
                            <option value="create">Create ad set</option>
                            <option value="existing">Use existing ad set</option>
                        </select>
                        <input v-if="f.adset_mode === 'create' || f.mode === 'new'" v-model="f.adset_name" maxlength="255" class="form-control" placeholder="Name this ad set" required
                               aria-label="Ad set name" :class="{ 'is-invalid': ctx.err('adset_name') }">
                        <select v-else v-model="f.target_adset" class="form-select" required aria-label="Existing ad set" :class="{ 'is-invalid': ctx.err('target_adset') }">
                            <option value="">Choose an ad set…</option>
                            <option v-for="as in adsetsOffered" :key="as.id" :value="String(as.id)">{{ as.name }}</option>
                        </select>
                    </div>
                    <div v-if="ctx.err('adset_name', 'target_adset', 'adset_mode')" class="invalid-feedback d-block">{{ ctx.err('adset_name', 'target_adset', 'adset_mode') }}</div>
                </div>
                <div class="am-f am-mc-in2">
                    <label class="form-label"><i class="fas fa-layer-group"></i> Ad</label>
                    <input v-model="f.ad_name" maxlength="255" class="form-control" placeholder="Name this ad" required aria-label="Ad name" :class="{ 'is-invalid': ctx.err('ad_name') }">
                    <div v-if="ctx.err('ad_name')" class="invalid-feedback">{{ ctx.err('ad_name') }}</div>
                </div>
            </div>
            <div class="am-gc-nav">
                <RouterLink class="btn portal-btn-ghost" :to="{ name: 'ad-manager.account', params: { id: data.c.id, section: 'campaigns' } }">Cancel</RouterLink>
                <button type="button" class="btn btn-primary" @click="cont">Continue</button>
            </div>
        </section>

        <!-- Editor: tree | level | review and preview -->
        <div v-show="stage === 'edit'" ref="editor" class="am-mc-editor">
            <nav class="portal-card am-mc-tree" aria-label="Campaign, ad set and ad">
                <a v-for="[key, icon, cls] in LEVELS" :key="key" href="#" :class="[cls, { 'is-on': level === key, 'is-bad': issues.some((x) => x[1] === key) }]" @click.prevent="openLevel(key)">
                    <i :class="icon"></i> <span>{{ s.names[key] }}</span>
                </a>
            </nav>

            <div class="am-mc-center">
                <MetaCampaignLevel v-show="level === 'campaign'" data-level="campaign" :f="f" :s="s" :ctx="ctx" @back="stage = 'start'" />
                <MetaAdsetLevel v-show="level === 'adset'" data-level="adset" :f="f" :s="s" :ctx="ctx" @back="stage = 'start'" />
                <MetaAdLevel v-show="level === 'ad'" data-level="ad" :f="f" :s="s" :ctx="ctx" @back="stage = 'start'" @image="pickImage" />
            </div>

            <aside class="am-mc-side">
                <section class="portal-card am-bsec am-mc-issues" :class="{ 'is-ready': !issues.length }">
                    <h3>Review</h3>
                    <ul>
                        <li v-for="[t, l] in issues" :key="t"><button type="button" class="am-b-linkbtn" @click="openLevel(l)">{{ t }}</button></li>
                        <li v-if="!issues.length" class="is-ok">Ready to publish.</li>
                    </ul>
                </section>
                <MetaPreview v-model:tab="pvTab" :f="f" :ctx="ctx" :forms="forms" :image-url="imageUrl" />
                <section v-if="f.mode === 'new' && f.special_categories.length" class="portal-card am-bsec">
                    <h3>Special Ad Categories</h3>
                    <p class="am-b-help">{{ f.special_categories.map((k) => SPECIAL_CATEGORIES[k] || k).join(', ') }}</p>
                </section>
            </aside>
        </div>

        <div v-show="stage === 'edit'" class="portal-card am-mc-bar">
            <p class="am-b-help">By clicking Publish, you acknowledge that your use of Meta's ad tools is subject to Meta's Terms and Conditions.</p>
            <label class="am-mc-start-now"><input v-model="f.start_now" class="form-check-input" type="checkbox"> Start delivering when published</label>
            <label class="am-mc-start-now"><input v-model="f.confirm" class="form-check-input" type="checkbox" required> I confirm the budget</label>
            <button type="button" class="btn portal-btn-ghost" :disabled="busy" @click="saveDraft"><i class="far fa-floppy-disk me-1"></i>Save as draft</button>
            <button type="submit" class="btn btn-success" :disabled="busy"><span v-if="busy" class="spinner-border spinner-border-sm me-1"></span>Publish</button>
            <div v-if="ctx.err('confirm')" class="invalid-feedback d-block w-100">{{ ctx.err('confirm') }}</div>
        </div>
    </form>
</template>

<script setup>
/**
 * Meta create flow (LeadSnap's ads_campaign_create_meta + ads-meta-builder.js), laid out like Ads Manager: a start
 * card (new campaign, or a new ad set / ad in an existing one), then a Campaign › Ad set › Ad tree with one level at
 * a time, a live ad and instant-form preview and a review of what is still missing, and the Publish bar.
 */
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import http from '../../../../api/http';
import { formatDateTime } from '../../ads';
import { baseKey, fieldError, firstInvalid } from './builder';
import { SPECIAL_CATEGORIES, levelOfField, metaPayload, metaState, objectiveFor } from './meta';
import MetaAdLevel from './MetaAdLevel.vue';
import MetaAdsetLevel from './MetaAdsetLevel.vue';
import MetaCampaignLevel from './MetaCampaignLevel.vue';
import MetaPreview from './MetaPreview.vue';

const props = defineProps({
    data: { type: Object, required: true },
    catalog: { type: Object, required: true },
    errors: { type: Object, default: null },
    failure: { type: String, default: '' },
    busy: { type: Boolean, default: false },
});
const emit = defineEmits(['submit']);

const LEVELS = [['campaign', 'fas fa-chart-simple', 'am-mc-lvl0'], ['adset', 'fas fa-list', 'am-mc-lvl1'], ['ad', 'fas fa-layer-group', 'am-mc-lvl2']];

const f = reactive(metaState(props.data, props.catalog));
const form = ref(null);
const editor = ref(null);
const targetCampaign = ref(null);
const stage = ref(props.data.draft ? 'edit' : 'start');
const level = ref('campaign');
const pvTab = ref(f.destination === 'instant_form' ? 'form' : 'ad');
const forms = ref([]);
const formsNote = ref('');
const imageUrl = ref('');

const ctx = computed(() => ({
    data: props.data, catalog: props.catalog, accountId: props.data.c.id, cur: props.data.c.currency || '', isDraft: !!props.data.draft,
    err: (...keys) => fieldError(props.errors, ...keys),
}));

// ---------- derived switches ----------
const campaignOpt = computed(() => (props.data.campaignList || []).find((c) => String(c.id) === f.target_campaign) || null);
const adsetsOffered = computed(() => (f.mode === 'existing' && f.target_campaign ? (props.data.adsetList || []).filter((a) => String(a.campaign_id) === f.target_campaign) : []));
const s = reactive({
    newAdset: computed(() => f.mode === 'new' || f.adset_mode === 'create'),
    existingCbo: computed(() => (f.mode === 'existing' && campaignOpt.value?.cbo ? 1 : 0)),
    cboOn: computed(() => (f.mode === 'new' ? f.cbo : !!(campaignOpt.value?.cbo))),
    locations: computed(() => Object.keys(props.catalog.meta_objectives?.[f.objective]?.[1] || {})),
    goals: computed(() => props.catalog.meta_objectives?.[f.objective]?.[1]?.[f.conversion_location] || {}),
    pixelShown: computed(() => (f.mode === 'new' || f.adset_mode === 'create') && f.conversion_location === 'website' && ['leads', 'sales'].includes(f.objective)),
    hasPixels: computed(() => (props.data.pixels || []).length > 0),
    forms, formsNote,
    names: computed(() => ({
        campaign: f.mode === 'existing' ? (campaignOpt.value?.name || 'Choose a campaign') : (f.campaign_name || 'New campaign'),
        adset: f.mode === 'existing' && f.adset_mode === 'existing' ? ((props.data.adsetList || []).find((a) => String(a.id) === f.target_adset)?.name || 'Choose an ad set') : (f.adset_name || 'New ad set'),
        ad: f.ad_name || 'New ad',
    })),
    budgetHelp: (type, amount) => {
        const a = parseFloat(amount) || 0;
        const cur = props.data.c.currency ? `${props.data.c.currency} ` : '';
        if (!a) return '';
        return type === 'lifetime' ? `You'll spend up to ${cur}${a.toFixed(2)} over the whole schedule (needs an end date).`
            : `We'll spend around ${cur}${a.toFixed(2)} per day. Your maximum daily spend is ${cur}${(a * 1.75).toFixed(2)} and your maximum weekly spend is ${cur}${(a * 7).toFixed(2)}.`;
    },
});

// a new campaign always gets a new ad set
watch(() => f.mode, (m) => { if (m === 'new') f.adset_mode = 'create'; });
// an existing campaign sets the objective; its ad sets are offered
watch(() => f.target_campaign, () => {
    if (f.mode === 'existing' && campaignOpt.value) f.objective = objectiveFor(campaignOpt.value.objective);
    if (!adsetsOffered.value.some((a) => String(a.id) === f.target_adset)) f.target_adset = '';
}, { immediate: true });
// objective → conversion locations → performance goals (keep the choice while it is still offered)
watch(() => [f.objective, s.locations.join()], () => {
    if (!s.locations.includes(f.conversion_location)) f.conversion_location = s.locations[0] || '';
    // the lead form destination only makes sense for Leads
    if (f.objective !== 'leads' && f.destination === 'instant_form') f.destination = 'website';
}, { immediate: true });
watch(() => Object.keys(s.goals).join(), () => {
    const keys = Object.keys(s.goals);
    if (!keys.includes(f.performance_goal)) f.performance_goal = keys[0] || '';
}, { immediate: true });
// show the form when it becomes the destination
watch(() => f.destination, (d) => { pvTab.value = d === 'instant_form' ? 'form' : 'ad'; });

// ---------- the page's instant forms (Use an existing form) ----------
let formsFor = null;
async function loadForms() {
    const page = f.page_id;
    if (!page || formsFor === page) return;
    formsFor = page;
    forms.value = [];
    formsNote.value = "Loading the page's forms…";
    try {
        const res = await http.get(`/ad-manager/accounts/${props.data.c.id}/meta/forms`, { params: { page } });
        forms.value = (Array.isArray(res.data) ? res.data : []).map((x) => ({ ...x, id: String(x.id), archived: !!x.archived }));
        formsNote.value = '';
    } catch (e) {
        formsNote.value = e.response?.data?.error || 'Could not load forms';
        formsFor = null;
    }
}
watch(() => [f.destination, f.form_mode, f.page_id], () => {
    if (f.destination === 'instant_form' && f.form_mode === 'existing') loadForms();
}, { immediate: true });

// ---------- image ----------
function pickImage(file) {
    imageUrl.value && URL.revokeObjectURL(imageUrl.value);
    f.image = file;
    imageUrl.value = file ? URL.createObjectURL(file) : '';
}
onBeforeUnmount(() => imageUrl.value && URL.revokeObjectURL(imageUrl.value));

// ---------- review: what is still missing ----------
const issues = computed(() => {
    const out = [];
    const need = (cond, text, lvl) => cond && out.push([text, lvl]);
    need(f.mode === 'new' && !f.campaign_name, 'Name the campaign', 'campaign');
    need(f.mode === 'existing' && !f.target_campaign, 'Choose the campaign', 'campaign');
    need(f.mode === 'new' && f.cbo && !f.budget, 'Set the campaign budget', 'campaign');
    need(f.mode === 'existing' && f.adset_mode === 'existing' && !f.target_adset, 'Choose the ad set', 'adset');
    need(s.newAdset && !f.adset_name, 'Name the ad set', 'adset');
    need(s.newAdset && !s.cboOn && !f.adset_budget, 'Set the ad set budget', 'adset');
    need(s.newAdset && !f.countries.length && !f.places.length, 'Choose at least one location', 'adset');
    need(!f.ad_name, 'Name the ad', 'ad');
    need(!f.image, 'Add an image', 'ad');
    need(!f.primary_text || !f.headline, 'Write the primary text and headline', 'ad');
    need(f.destination === 'website' && !f.website, 'Add the website URL', 'ad');
    need(f.destination === 'instant_form' && f.form_mode === 'new' && !f.privacy_url, 'Add a privacy policy link for the form', 'ad');
    need(f.destination === 'instant_form' && f.form_mode === 'existing' && !f.form_id, 'Choose the instant form', 'ad');
    need(!!f.url_tags && !/^[^\s?#]+=[^\s]*$/.test(f.url_tags), 'Fix the URL parameters (key1=value1&key2=value2)', 'ad');
    return out;
});

// ---------- stages and levels ----------
function scrollTo(el) {
    el && window.scrollTo({ top: el.getBoundingClientRect().top + window.scrollY - 16 });
}
function openLevel(l) {
    stage.value = 'edit';
    level.value = l;
    nextTick(() => editor.value?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
}
function cont() {
    const start = form.value.querySelector('[data-start]');
    const bad = firstInvalid(start);
    if (bad) {
        bad.reportValidity();
        return;
    }
    stage.value = 'edit';
    level.value = 'campaign';
    nextTick(() => scrollTo(form.value));
}

// hidden levels can't show the browser's "fill in this field": check on publish, open the level with the first gap
function publish() {
    const bad = firstInvalid(form.value);
    if (bad) {
        const l = bad.closest('[data-level]');
        if (l) openLevel(l.dataset.level);
        else stage.value = bad.closest('[data-start]') ? 'start' : 'edit';
        nextTick(() => {
            bad.scrollIntoView({ block: 'center' });
            bad.reportValidity();
        });
        return;
    }
    emit('submit', { fields: metaPayload(f, s, props.data.c.id), files: { image: f.image }, draft: false });
}
function saveDraft() {
    emit('submit', { fields: metaPayload(f, s, props.data.c.id), files: { image: f.image }, draft: true });
}

// the server refused: open where the first field it named lives, or the editor for the platform's message
const START_FIELDS = ['mode', 'campaign_name', 'target_campaign', 'adset_mode', 'adset_name', 'target_adset', 'ad_name'];
watch(() => [props.errors, props.failure], ([errors, failure]) => {
    const keys = Object.keys(errors || {});
    if (keys.length) {
        const key = baseKey(keys[0]);
        if (START_FIELDS.includes(key)) stage.value = 'start';
        else openLevel(levelOfField(key));
    } else if (failure) {
        stage.value = 'edit';
    }
});
</script>
