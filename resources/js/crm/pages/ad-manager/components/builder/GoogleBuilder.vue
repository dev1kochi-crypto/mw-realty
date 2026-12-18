<template>
    <div class="am-gc">
        <nav class="portal-card am-gc-steps" aria-label="Campaign steps">
            <template v-for="(s, i) in STEPS" :key="s.key">
                <a href="#" class="am-gc-st" :class="{ 'is-on': i === at, 'is-done': i < at }" :aria-current="i === at ? 'step' : null" @click.prevent="show(i)">
                    <span aria-hidden="true"></span>{{ s.title }}
                </a>
                <div v-if="s.parts.length && i === at" class="am-gc-subs">
                    <a v-for="[id, t] in s.parts" :key="id" href="#" @click.prevent="jump(i, id)">{{ t }}</a>
                </div>
            </template>
        </nav>

        <form ref="form" class="am-gc-form" novalidate @submit.prevent="publish">
            <p v-if="data.draft" class="portal-card am-bsec am-b-draft">
                <span>Continuing draft <strong>{{ data.draft.name }}</strong>, last saved {{ formatDateTime(data.draft.updated_at) }}. Choose images again before publishing.</span>
            </p>

            <div v-show="current === 'start'" class="am-gc-step" data-step="start">
                <GoogleStepStart :f="f" :ctx="ctx" />
                <div class="am-gc-nav"><button type="button" class="btn btn-primary" @click="next">Next</button></div>
            </div>

            <div v-show="current === 'bidding'" class="am-gc-step" data-step="bidding">
                <GoogleStepBidding :f="f" :ctx="ctx" />
                <div class="am-gc-nav"><button type="button" class="btn portal-btn-ghost" @click="show(at - 1)">Back</button><button type="button" class="btn btn-primary" @click="next">Next</button></div>
            </div>

            <div v-show="current === 'settings'" class="am-gc-step" data-step="settings">
                <GoogleStepSettings :f="f" :ctx="ctx" />
                <div class="am-gc-nav"><button type="button" class="btn portal-btn-ghost" @click="show(at - 1)">Back</button><button type="button" class="btn btn-primary" @click="next">Next</button></div>
            </div>

            <div v-show="current === 'aimax'" class="am-gc-step" data-step="aimax">
                <h2 class="am-gc-title">AI Max for search campaigns</h2>
                <section id="g-ai" class="portal-card am-bsec">
                    <h3>Get the best AI powered performance on Google Search</h3>
                    <ul class="am-b-help am-gc-bullets">
                        <li>Engage more customers: expand your keywords with broad match technology and your landing pages to show on more relevant searches.</li>
                        <li>Tailor your ads: Google AI serves the most relevant ad copy and landing pages to each customer.</li>
                        <li>Search terms reports show how AI Max improves performance.</li>
                    </ul>
                    <label class="am-b-row"><input v-model="f.ai_max" class="form-check-input" type="checkbox"><span><strong>Optimise your campaign with AI Max</strong></span></label>
                    <div v-if="f.ai_max" class="d-grid gap-2">
                        <label class="am-b-row"><input v-model="f.ai_text" class="form-check-input" type="checkbox">
                            <span><strong>Text customisation</strong><small>Match your ad copy to what people are searching for with new headlines and descriptions using your website and assets</small></span></label>
                        <label class="am-b-row"><input v-model="f.ai_url" class="form-check-input" type="checkbox">
                            <span><strong>Final URL expansion</strong><small>Direct people to the most relevant pages of your site for their search (needs text customisation). Exclude pages under Keywords › URL exclusions.</small></span></label>
                        <p class="am-b-help">Brand lists are managed in Google Ads.</p>
                    </div>
                </section>
                <div class="am-gc-nav"><button type="button" class="btn portal-btn-ghost" @click="show(at - 1)">Back</button><button type="button" class="btn btn-primary" @click="next">Next</button></div>
            </div>

            <div v-show="current === 'ads'" class="am-gc-step" data-step="ads">
                <GoogleStepAds :f="f" :ctx="ctx" />
                <div class="am-gc-nav"><button type="button" class="btn portal-btn-ghost" @click="show(at - 1)">Back</button><button type="button" class="btn btn-primary" @click="next">Next</button></div>
            </div>

            <div v-show="current === 'budget'" class="am-gc-step" data-step="budget">
                <h2 class="am-gc-title">Budget</h2>
                <p class="am-b-help am-b-lead">Decide how much you want to spend.</p>
                <section id="g-budget" class="portal-card am-bsec">
                    <div class="am-b-side">
                        <div class="d-grid gap-2">
                            <p class="am-b-help">Your budget type (daily or campaign total) can't be changed once this campaign has started. You can change your budget amount at any time.</p>
                            <strong>Select budget type</strong>
                            <label class="am-b-row"><input v-model="f.budget_type" class="form-check-input" type="radio" value="daily">
                                <span><strong>Average daily budget</strong><small>Set your average daily budget for this campaign</small></span></label>
                            <label class="am-b-row"><input v-model="f.budget_type" class="form-check-input" type="radio" value="total">
                                <span><strong>Campaign total budget</strong><small>Set a budget for the duration of your campaign (needs an end date under Campaign settings › More settings)</small></span></label>
                            <div class="input-group am-b-w240">
                                <span v-if="ctx.cur" class="input-group-text">{{ ctx.cur }}</span>
                                <input v-model="f.budget" type="number" min="1" step="0.01" class="form-control" required aria-label="Budget" :class="{ 'is-invalid': ctx.err('budget') }">
                            </div>
                            <div v-if="ctx.err('budget', 'budget_type')" class="invalid-feedback d-block">{{ ctx.err('budget', 'budget_type') }}</div>
                        </div>
                        <p class="am-b-help">{{ f.budget_type === 'total'
                            ? "You won't pay more than this amount over the whole campaign, from its start date to its end date."
                            : "For the month, you won't pay more than your daily budget times the average number of days in a month. Some days you might spend less than your daily budget, and on others you might spend up to twice as much." }}</p>
                    </div>
                </section>
                <section id="g-promo" class="portal-card am-bsec am-b-off">
                    <h3>Promotion mode</h3>
                    <p class="am-b-help">To turn on promotion mode, change your bid strategy to Target ROAS. Then set it in Google Ads.</p>
                </section>
                <section id="g-chan" class="portal-card am-bsec am-b-off">
                    <h3>Channel prioritisation</h3>
                    <p class="am-b-help">This campaign uses the account settings for how budget is spread across Google Search, search partners and the Display Network. Customise it in Google Ads after publishing.</p>
                </section>
                <div class="am-gc-nav"><button type="button" class="btn portal-btn-ghost" @click="show(at - 1)">Back</button><button type="button" class="btn btn-primary" @click="next">Next</button></div>
            </div>

            <div v-show="current === 'review'" class="am-gc-step" data-step="review">
                <h2 class="am-gc-title">{{ issues.length ? 'Your campaign is almost ready to publish' : 'Your campaign is ready to publish' }}</h2>
                <section v-if="issues.length" class="portal-card am-bsec am-gc-issues">
                    <h3>Issues</h3>
                    <p class="am-b-help">Fix these issues to run your campaign</p>
                    <ul>
                        <li v-for="[text, step] in issues" :key="text">{{ text }} <button type="button" class="am-b-linkbtn" @click="show(stepIndex(step))">View</button></li>
                    </ul>
                </section>
                <section class="portal-card am-bsec">
                    <div class="am-gc-review-groups">
                        <div v-for="[title, rows] in summary" :key="title">
                            <h3>{{ title }}</h3>
                            <dl class="am-gc-review">
                                <template v-for="[k, v] in rows" :key="k"><dt>{{ k }}</dt><dd>{{ v || '—' }}</dd></template>
                            </dl>
                        </div>
                    </div>
                </section>
                <section class="portal-card am-bsec">
                    <label class="am-b-row"><input v-model="f.start_now" class="form-check-input" type="checkbox">
                        <span><strong>Start running the campaign when it's published</strong><small>Otherwise it is created paused, and you enable it from Campaigns when you're ready.</small></span></label>
                    <label class="am-b-check"><input v-model="f.confirm" class="form-check-input" type="checkbox" required>
                        I understand this campaign spends from {{ data.c.display }}'s budget on Google Ads.</label>
                    <div v-if="ctx.err('confirm')" class="invalid-feedback d-block">{{ ctx.err('confirm') }}</div>
                    <div class="am-gc-nav justify-content-between">
                        <button type="button" class="btn portal-btn-ghost" @click="show(at - 1)">Back</button>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn portal-btn-ghost" :disabled="busy" @click="saveDraft"><i class="far fa-floppy-disk me-1"></i>Save as draft</button>
                            <button type="submit" class="btn btn-primary" :disabled="busy">
                                <span v-if="busy" class="spinner-border spinner-border-sm me-1"></span>Publish campaign</button>
                        </div>
                    </div>
                </section>
            </div>
        </form>
    </div>
</template>

<script setup>
/**
 * Google Ads campaign builder (LeadSnap's ads_campaign_create_google + ads-builder.js): one step at a time with
 * Back / Next, a rail of steps and their parts, live preview and ad strength, and a review with the issues still
 * to fix. Publishing checks every step and opens the one with the first problem.
 */
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { formatDateTime } from '../../ads';
import { baseKey, checkFields, fieldError, firstInvalid } from './builder';
import { EU, FOCUS, MATCH, OBJECTIVES, ROTATION, SCHEDULE_GROUPS, STEPS, googlePayload, googleState, hourLabel, stepOfField } from './google';
import GoogleStepAds from './GoogleStepAds.vue';
import GoogleStepBidding from './GoogleStepBidding.vue';
import GoogleStepSettings from './GoogleStepSettings.vue';
import GoogleStepStart from './GoogleStepStart.vue';

const props = defineProps({
    data: { type: Object, required: true }, // GET /ad-manager/campaigns/new
    catalog: { type: Object, required: true },
    errors: { type: Object, default: null }, // the server's validation errors
    failure: { type: String, default: '' }, // the platform's refusal
    busy: { type: Boolean, default: false },
});
const emit = defineEmits(['submit']);

const f = reactive(googleState(props.data));
const form = ref(null);
const at = ref(0);
const current = computed(() => STEPS[at.value].key);
const stepIndex = (key) => Math.max(0, STEPS.findIndex((s) => s.key === key));

const ctx = computed(() => ({
    data: props.data, catalog: props.catalog, accountId: props.data.c.id, cur: props.data.c.currency || '', today: props.data.today,
    isDraft: !!props.data.draft, err: (...keys) => fieldError(props.errors, ...keys),
}));

// ---------- step navigation ----------
function scrollTop() {
    const el = form.value;
    el && window.scrollTo({ top: el.getBoundingClientRect().top + window.scrollY - 16, behavior: 'smooth' });
}
function show(i, toTop = true) {
    at.value = Math.max(0, Math.min(STEPS.length - 1, i));
    toTop && nextTick(scrollTop);
}
function stepEl(key) {
    return form.value?.querySelector(`[data-step="${key}"]`);
}
// a step is complete when its shown required fields are filled in
function next() {
    if (checkFields(stepEl(current.value))) show(at.value + 1);
}
function jump(i, id) {
    show(i, false);
    nextTick(() => document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
}

// hidden steps can't show the browser's "fill in this field": check here, open the step with the first problem, point at it
function publish() {
    const bad = firstInvalid(form.value);
    if (bad) {
        show(stepIndex(bad.closest('[data-step]')?.dataset.step), false);
        nextTick(() => {
            bad.scrollIntoView({ block: 'center' });
            bad.reportValidity();
        });
        return;
    }
    emit('submit', { fields: googlePayload(f, props.data.c.id), files: { images: f.images, business_logo: f.business_logo }, draft: false });
}
function saveDraft() {
    emit('submit', { fields: googlePayload(f, props.data.c.id), files: { images: f.images, business_logo: f.business_logo }, draft: true });
}

// the server refused: open the step of the first field it named, or the review for the platform's message
watch(() => [props.errors, props.failure], ([errors, failure]) => {
    const keys = Object.keys(errors || {});
    if (keys.length) show(stepIndex(stepOfField(baseKey(keys[0]))));
    else if (failure) show(stepIndex('review'));
});

// ---------- review: issues still to fix, and every choice grouped like Google's summary ----------
const filled = (a) => a.map((x) => String(x || '').trim()).filter(Boolean);
const keywords = computed(() => f.keywords.split(/[\n,]+/).map((s) => s.trim()).filter(Boolean));
const hs = computed(() => filled(f.headlines));
const ds = computed(() => filled(f.descriptions));

const issues = computed(() => [
    [hs.value.length < 3 || ds.value.length < 2, 'Create an ad: add at least 3 headlines and 2 descriptions', 'ads'],
    [!keywords.value.length, 'Add keywords to your ad group', 'ads'],
    [!f.website, 'Add a final URL', 'ads'],
    [!f.budget, 'Add a budget', 'budget'],
    [f.location_mode === 'custom' && !f.countries.length && !f.geo.length, 'Choose locations, or target all countries', 'settings'],
    [f.budget_type === 'total' && !f.end_date, 'A campaign total budget needs an end date', 'settings'],
].filter((x) => x[0]).map((x) => [x[1], x[2]]));

const summary = computed(() => {
    const c = props.catalog;
    const goalNames = { website: 'Website visits', calls: 'Phone calls', lead_form: 'Lead form submissions' };
    const goals = f.objective === 'none' ? [] : f.goals.map((g) => goalNames[g]).filter(Boolean);
    const days = { ...SCHEDULE_GROUPS, ...(c.days || {}) };
    const sched = f.schedule.filter((r) => r.day).map((r) => `${days[r.day] || r.day} ${hourLabel(r.start)}–${hourLabel(r.end)}`);
    const locs = f.location_mode === 'all' ? 'All countries and territories' : [...f.countries.map((iso) => c.countries?.[iso] || iso), ...f.geo.map((g) => g.name)].join(', ');
    const audiences = props.data.audienceList || {};
    const sitelinks = filled(f.sitelinks.map((s) => s.text)).length;
    const callouts = filled(f.callouts).length;
    const assets = [sitelinks && `${sitelinks} sitelinks`, callouts && `${callouts} callouts`, f.images.length && `${f.images.length} images`, f.business_name && 'business name'].filter(Boolean).join(', ');
    return [
        ['Overview', [['Campaign name', f.name], ['Campaign type', 'Search'], ['Objective', OBJECTIVES.find((o) => o.value === f.objective)?.title], ['Goal', goals.join(', ')]]],
        ['Bidding', [['Bidding', FOCUS[f.bid_focus]], ['Customer acquisition', f.new_customers ? 'Bid higher for new customers' : 'Bid equally for new and existing customers'], ['Customer retention', 'Off']]],
        ['Campaign settings', [
            ['Networks', ['Google Search', f.search_partners && 'Search partners', f.display_network && 'Display Network'].filter(Boolean).join(', ')],
            ['Locations', locs], ['Languages', f.languages.map((id) => c.languages?.[id] || id).join(', ') || 'All languages'], ['EU political ads', EU[f.eu_political]],
            ['Audience segments', f.audience_lists.map((id) => audiences[id] || id).join(', ') || 'No segments'], ['Ad schedule', sched.join('; ') || 'All day'],
            ['Ad rotation', ROTATION[f.ad_rotation]], ['Dates', `${f.start_date || 'Today'} – ${f.end_date || 'no end date'}`],
        ]],
        ['AI Max', [['AI Max', f.ai_max ? `On${f.ai_text ? ', text customisation' : ''}${f.ai_url ? ', final URL expansion' : ''}` : 'Off']]],
        ['Keywords and ads', [
            ['Final URL', f.website], ['Keywords', keywords.value.length ? `${keywords.value.length} · ${MATCH[f.match]}` : 'None'],
            ['Ads', hs.value.length >= 3 && ds.value.length >= 2 ? `${hs.value.length} headlines, ${ds.value.length} descriptions` : 'None'], ['Assets', assets],
        ]],
        ['Budget', [['Budget', f.budget ? `${f.budget}${ctx.value.cur ? ` ${ctx.value.cur}` : ''}${f.budget_type === 'total' ? ' total' : '/day'}` : '']]],
    ];
});
</script>
