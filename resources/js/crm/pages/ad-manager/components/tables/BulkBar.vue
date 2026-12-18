<template>
    <section v-if="selected.length" class="portal-card am-bulk" role="region" aria-label="Change the selected rows">
        <div class="am-bulk__bar">
            <strong>{{ selected.length }} selected</strong>
            <span class="am-bulk__sep" aria-hidden="true"></span>
            <!-- one click changes, right in the bar -->
            <button v-for="a in simple" :key="a" type="button" class="btn btn-sm portal-btn-ghost am-bulk__act" :class="`is-${a}`" :disabled="busy" @click="trigger(a)">
                <i :class="ICONS[a]" aria-hidden="true"></i> {{ label(a) }}
            </button>
            <!-- changes that need input: budgets, locations, languages, bid strategy, tracking -->
            <CrmDropdown v-if="more.length" button-class="btn btn-sm portal-btn-ghost" :disabled="busy">
                <template #toggle>More <i class="fas fa-chevron-down small ms-1" aria-hidden="true"></i></template>
                <li v-for="a in more" :key="a"><button type="button" class="dropdown-item" @click="trigger(a)">{{ label(a) }}</button></li>
            </CrmDropdown>
            <button type="button" class="am-linkbtn ms-auto" @click="clear">Clear selection</button>
        </div>

        <form v-if="panel" class="am-bulk__panel" @submit.prevent="apply(panel)">
            <template v-if="panel === 'budget'">
                <div class="am-inline flex-wrap">
                    <label class="fw-semibold small mb-0" for="bk-mode">Daily budget</label>
                    <select id="bk-mode" v-model="form.budget_mode" class="form-select form-select-sm w-auto">
                        <option value="set">Set to</option><option value="up">Increase by %</option><option value="down">Decrease by %</option>
                    </select>
                    <label class="visually-hidden" for="bk-val">Amount</label>
                    <input id="bk-val" ref="first" v-model="form.budget_value" type="number" min="0.01" step="0.01" required class="form-control form-control-sm am-w-10"
                           :placeholder="form.budget_mode === 'set' ? (account.currency || 'Amount') : '%'">
                    <span class="text-muted small">Shared and lifetime budgets are skipped.</span>
                </div>
            </template>
            <fieldset v-else-if="panel === 'locations'">
                <legend class="am-legend">Target these countries <span class="text-muted small fw-normal">(replaces current locations; none ticked = all countries)</span></legend>
                <div class="am-picklist am-picklist--grid">
                    <label v-for="(n, iso) in catalog.data?.countries || {}" :key="iso"><input v-model="form.countries" class="form-check-input" type="checkbox" :value="iso"> {{ n }}</label>
                </div>
            </fieldset>
            <fieldset v-else-if="panel === 'languages'">
                <legend class="am-legend">Target these languages <span class="text-muted small fw-normal">(replaces current languages; none ticked = all languages)</span></legend>
                <div class="am-picklist am-picklist--grid">
                    <label v-for="(n, id) in catalog.data?.languages || {}" :key="id"><input v-model="form.languages" class="form-check-input" type="checkbox" :value="id"> {{ n }}</label>
                </div>
            </fieldset>
            <template v-else-if="panel === 'bid_strategy'">
                <div class="am-inline flex-wrap">
                    <label class="fw-semibold small mb-0" for="bk-bid">Bid strategy</label>
                    <select id="bk-bid" ref="first" v-model="form.bid_strategy" class="form-select form-select-sm w-auto">
                        <option v-for="(n, k) in catalog.data?.bid_strategies || {}" :key="k" :value="k">{{ n }}</option>
                    </select>
                    <span class="text-muted small">Target CPA, target ROAS and portfolio strategies are set in {{ account.short }}.</span>
                </div>
            </template>
            <template v-else-if="panel === 'tracking'">
                <div class="am-inline flex-wrap">
                    <label class="fw-semibold small mb-0" for="bk-tr">Tracking template</label>
                    <input id="bk-tr" ref="first" v-model="form.tracking" type="text" maxlength="2048" class="form-control form-control-sm am-w-wide"
                           placeholder="{lpurl}?utm_source=google&amp;utm_campaign={campaignid}">
                    <span class="text-muted small">Leave empty to clear it.</span>
                </div>
            </template>
            <p v-if="error" class="text-danger small mb-0 mt-2" role="alert">{{ error }}</p>
            <div class="am-bulk__go">
                <button type="submit" class="btn btn-sm btn-primary" :disabled="busy">Apply to {{ selected.length }} selected</button>
                <button type="button" class="btn btn-sm portal-btn-ghost" @click="panel = null">Cancel</button>
            </div>
        </form>
    </section>
</template>

<script setup>
/**
 * LeadSnap's ads/_bulk: shows while rows are ticked ("3 selected"). Enable / Pause / Duplicate / Remove in one click; budgets,
 * locations, languages, bid strategy and tracking template open a panel first. One platform call per row; what worked stays.
 * `trigger(action)` is also called by Meta's toolbar (Duplicate, Edit, More).
 */
import { computed, nextTick, reactive, ref, watch } from 'vue';
import CrmDropdown from '../../../../components/CrmDropdown.vue';
import { useConfirm } from '../../../../composables/useConfirm';
import { catalog } from '../../ads';
import { useSubmit } from './tableUtils';

const props = defineProps({
    account: { type: Object, required: true },
    level: { type: String, required: true },
    bulk: { type: Array, default: () => [] },
    selected: { type: Array, default: () => [] },
});
const emit = defineEmits(['clear', 'reload']);

const { confirm } = useConfirm();
const { busy, error, submit, reset } = useSubmit();

const ICONS = { enable: 'fas fa-play', pause: 'fas fa-pause', duplicate: 'far fa-copy', remove: 'far fa-trash-can' };
const WHAT = { campaigns: 'campaign', ad_groups: 'ad group', ad_sets: 'ad set', ads: 'ad', keywords: 'keyword' };
const what = computed(() => WHAT[props.level] || 'item');
const simple = computed(() => props.bulk.filter((a) => ['enable', 'pause', 'duplicate', 'remove'].includes(a)));
const more = computed(() => props.bulk.filter((a) => !simple.value.includes(a)));
const label = (a) => catalog.data?.bulk_actions?.[a] || a;

const panel = ref(null);
const first = ref(null);
const blank = () => ({ budget_mode: 'set', budget_value: '', countries: [], languages: [], bid_strategy: Object.keys(catalog.data?.bid_strategies || {})[0] || '', tracking: '' });
const form = reactive(blank());

watch(() => props.selected.length, (n) => { if (!n) panel.value = null; });

function clear() {
    panel.value = null;
    emit('clear');
}

const CONFIRMS = {
    remove: () => ({
        title: `Remove the selected ${what.value}s on ${props.account.short}?`,
        message: props.account.provider === 'google' ? 'Removed items stay in reports but cannot be enabled again.' : 'This cannot be undone.',
        confirmText: 'Remove',
    }),
    enable: () => ({ title: `Enable the selected ${what.value}s?`, message: 'They can start spending budget.', confirmText: 'Enable', tone: 'primary' }),
    duplicate: () => ({
        title: `Duplicate the selected ${what.value}s${what.value === 'ad' ? '' : ' with everything under them'}?`,
        message: 'The copies are created paused, named "… - Copy".', confirmText: 'Duplicate', tone: 'primary',
    }),
};

/** Runs a one-click change, or opens the panel of one that needs input. */
async function trigger(action) {
    if (!props.bulk.includes(action) || !props.selected.length) return;
    reset();
    if (more.value.includes(action)) {
        Object.assign(form, blank());
        panel.value = action;
        await nextTick();
        (first.value || document.querySelector('.am-bulk__panel input'))?.focus();
        return;
    }
    if (CONFIRMS[action] && !(await confirm(CONFIRMS[action]()))) return;
    apply(action);
}

async function apply(action) {
    const body = { action, ids: [...props.selected] };
    if (action === 'budget') Object.assign(body, { budget_mode: form.budget_mode, budget_value: form.budget_value });
    if (action === 'locations') body.countries = form.countries;
    if (action === 'languages') body.languages = form.languages;
    if (action === 'bid_strategy') body.bid_strategy = form.bid_strategy;
    if (action === 'tracking') body.tracking = form.tracking;
    if (await submit('post', `/ad-manager/accounts/${props.account.id}/${props.level}/bulk`, body)) {
        panel.value = null;
        emit('clear');
        emit('reload');
    }
}

defineExpose({ trigger, has: (a) => props.bulk.includes(a) });
</script>
