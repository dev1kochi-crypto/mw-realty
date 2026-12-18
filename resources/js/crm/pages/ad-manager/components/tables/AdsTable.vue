<template>
    <div class="portal-card am-tbl am-mt">
        <div>
            <table>
                <thead>
                    <tr>
                        <th v-if="bulk.length" class="am-ck" scope="col">
                            <input ref="allBox" type="checkbox" class="form-check-input" aria-label="Select all rows on this page" :checked="allPicked" @change="pickAll($event.target.checked)">
                        </th>
                        <th v-if="hasSwitch" class="am-sw" scope="col">Off / On</th>
                        <th v-for="k in columns" :key="k" scope="col" :class="{ 'am-n': isNum(k) }" :aria-sort="sort === k ? (dir === 'asc' ? 'ascending' : 'descending') : undefined">
                            <button v-if="sort !== null && k !== 'preview'" type="button" class="am-sort" :class="{ 'is-on': sort === k }" @click="$emit('sort', k)">
                                {{ headLabel(k) }}<i v-if="sort === k" class="fas ms-1" :class="dir === 'asc' ? 'fa-arrow-up' : 'fa-arrow-down'" aria-hidden="true"></i>
                            </button>
                            <template v-else>{{ headLabel(k) }}</template>
                        </th>
                        <th v-if="canStatus && !hasSwitch" scope="col"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <!-- Meta: new campaigns saved in the CRM, as "In draft" rows -->
                    <tr v-for="d in draftRows" :key="`d${d.id}`" class="am-draft-row">
                        <td v-if="bulk.length" class="am-ck"></td>
                        <td v-if="hasSwitch" class="am-sw"><span class="am-toggle is-dim" aria-hidden="true"><i></i></span></td>
                        <template v-for="k in columns" :key="k">
                            <td v-if="k === 'name'">
                                <div class="am-nm"><RouterLink :to="draftTo(d)"><strong>{{ d.name }}</strong></RouterLink><div class="text-muted small">Saved in the CRM</div></div>
                            </td>
                            <td v-else-if="k === 'delivery'"><span class="am-dot is-draft" aria-hidden="true"></span> In draft</td>
                            <td v-else-if="k === 'budget'" class="am-n">{{ isNumber(d.data?.budget) ? fmt(d.data.budget, 'money') : '—' }}</td>
                            <td v-else-if="k === 'actions'">
                                <div class="am-row-acts">
                                    <RouterLink class="am-linkbtn" :to="draftTo(d)">Continue</RouterLink>
                                    <button type="button" class="am-linkbtn" @click="deleteDraft(d)">Delete</button>
                                </div>
                            </td>
                            <td v-else :class="{ 'am-n': isNum(k) }">—</td>
                        </template>
                    </tr>

                    <template v-for="r in rows" :key="r.id">
                        <tr :class="{ 'is-picked': selected.includes(String(r.id)) }">
                            <td v-if="bulk.length" class="am-ck">
                                <input type="checkbox" class="form-check-input" :checked="selected.includes(String(r.id))" :aria-label="`Select ${r.name || r.id}`" @change="pick(r, $event.target.checked)">
                            </td>
                            <td v-if="hasSwitch" class="am-sw">
                                <button type="button" class="am-toggle" :class="{ 'is-on': !!r.active }" role="switch" :aria-checked="r.active ? 'true' : 'false'"
                                        :aria-label="`${r.name || ''}: ${r.active ? 'on' : 'off'}`" :disabled="busyId === r.id" @click="setStatus(r)"><i></i></button>
                            </td>
                            <template v-for="k in columns" :key="k">
                                <!-- Delivery (Meta) -->
                                <td v-if="format(k) === 'delivery'" class="text-nowrap">
                                    <span class="am-dot" :class="{ 'is-on': !!r.active, 'is-bad': r.state === 'issues' }" aria-hidden="true"></span> {{ r.status || '—' }}
                                </td>
                                <!-- Row actions -->
                                <td v-else-if="format(k) === 'actions'">
                                    <div class="am-row-acts">
                                        <RouterLink v-if="level === 'campaigns'" class="am-linkbtn" :to="campaignTo(r.id)" :title="`Chart and settings of ${r.name || ''}`">Charts</RouterLink>
                                        <button v-if="canEdit" type="button" class="am-linkbtn" @click="$emit('edit-ad', r)">Edit<span class="visually-hidden"> {{ r.name }}</span></button>
                                        <template v-if="level === 'campaigns'"><RouterLink class="am-linkbtn" :to="campaignTo(r.id)">Edit</RouterLink></template>
                                        <a v-else-if="r.edit_url" class="am-linkbtn" :href="r.edit_url" target="_blank" rel="noopener">{{ canEdit ? 'Ads Manager' : 'Edit' }}</a>
                                        <button v-if="bulk.includes('duplicate')" type="button" class="am-linkbtn" :disabled="busyId === r.id" @click="duplicate(r)">Duplicate</button>
                                    </div>
                                </td>
                                <!-- Status chip -->
                                <td v-else-if="format(k) === 'status'"><span class="am-tag" :class="r.active ? 'is-ok' : 'is-no'">{{ r[k] || '—' }}</span></td>
                                <!-- Creative -->
                                <td v-else-if="format(k) === 'preview'">
                                    <img v-if="r[k]" class="am-thumb" :src="r[k]" alt="" loading="lazy" referrerpolicy="no-referrer">
                                    <span v-else class="am-thumb" aria-hidden="true"></span>
                                </td>
                                <!-- Daily budget: changed in place -->
                                <td v-else-if="format(k) === 'budget'" class="am-n">
                                    <form v-if="canBudget && !r.budget_note && r[k] !== null && r[k] !== undefined" class="am-inline justify-content-end" @submit.prevent="saveBudget(r)">
                                        <label class="visually-hidden" :for="`b${level}${r.id}`">Daily budget for {{ r.name }}</label>
                                        <input :id="`b${level}${r.id}`" v-model="budgets[r.id]" type="number" min="1" step="0.01" required class="form-control form-control-sm am-budget-input">
                                        <button class="btn btn-sm portal-btn-ghost" type="submit" :disabled="busyId === r.id">Save</button>
                                    </form>
                                    <template v-else>
                                        {{ fmt(r[k], 'money') }}
                                        <div v-if="r.budget_note" class="text-muted small">{{ r.budget_note }}</div>
                                    </template>
                                </td>
                                <!-- Text -->
                                <td v-else-if="format(k) === 'text'">
                                    <div v-if="NAME_KEYS.includes(k)" class="am-nm">
                                        <RouterLink v-if="k === 'name' && drill && drill(r)" :to="drill(r)"><strong>{{ r[k] }}</strong></RouterLink>
                                        <RouterLink v-else-if="campaignLinks && k === 'name'" :to="campaignTo(r.id)"><strong>{{ r[k] }}</strong></RouterLink>
                                        <strong v-else>{{ r[k] === '' || r[k] === null || r[k] === undefined ? '—' : r[k] }}</strong>
                                        <div v-if="k === 'name' && r.type && !columns.includes('type')" class="text-muted small">{{ r.type }}</div>
                                        <div v-if="k === 'name' && hasSwitch && canEdit && !columns.includes('actions')">
                                            <button type="button" class="am-linkbtn" @click="$emit('edit-ad', r)">Edit<span class="visually-hidden"> {{ r.name }}</span></button>
                                        </div>
                                        <details v-if="hasDetail(r)" class="am-detail">
                                            <summary>Details</summary>
                                            <dl><template v-for="(dv, dk) in r.detail" :key="dk"><dt>{{ dk }}</dt><dd>{{ dv }}</dd></template></dl>
                                        </details>
                                    </div>
                                    <RouterLink v-else-if="k === 'campaign' && r.campaign_id" :to="campaignTo(r.campaign_id)">{{ r[k] }}</RouterLink>
                                    <template v-else>{{ r[k] === '' || r[k] === null || r[k] === undefined ? '—' : r[k] }}</template>
                                </td>
                                <!-- Results of a lead campaign, ad set or ad (Meta): open its leads -->
                                <td v-else-if="k === 'results' && leadable(r)" class="am-n">
                                    <button type="button" class="am-linkbtn am-leads-open" :title="`See and download the leads of ${r.name || 'this'}`" @click="$emit('leads', r)">{{ fmt(r[k], 'num') }}</button>
                                    <div class="text-muted small">{{ r.result_label }} (Form)</div>
                                </td>
                                <!-- Numbers -->
                                <td v-else class="am-n">
                                    {{ fmt(r[k], format(k) === 'num' && k === 'quality_score' ? 'int' : format(k)) }}
                                    <div v-if="['results', 'cost_per_result'].includes(k) && r.result_label && r[k] !== null && r[k] !== undefined" class="text-muted small">
                                        {{ k === 'results' ? r.result_label : `Per ${singular(r.result_label)}` }}
                                    </div>
                                </td>
                            </template>
                            <td v-if="canStatus && !hasSwitch">
                                <div class="am-row-acts">
                                    <button v-if="canEdit" type="button" class="am-linkbtn" @click="$emit('edit-ad', r)">Edit<span class="visually-hidden"> {{ r.name }}</span></button>
                                    <button type="button" class="btn btn-sm portal-btn-ghost" :disabled="busyId === r.id" @click="setStatus(r)">
                                        {{ r.active ? 'Pause' : 'Enable' }}<span class="visually-hidden"> {{ r.name }}</span>
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <!-- Meta Breakdown: the row split by time or delivery -->
                        <template v-if="rowBreakdown !== null">
                            <tr v-for="(sub, i) in rowBreakdown[r.id] || []" :key="`${r.id}-b${i}`" class="am-sub-row">
                                <td v-if="lead" :colspan="lead"></td>
                                <template v-for="k in columns" :key="k">
                                    <td v-if="k === 'name'"><span class="am-sub-label">{{ sub.label }}</span></td>
                                    <td v-else-if="['int', 'num', 'money', 'pct'].includes(format(k)) && k in sub" class="am-n">{{ fmt(sub[k], format(k)) }}</td>
                                    <td v-else></td>
                                </template>
                            </tr>
                            <tr v-if="!(rowBreakdown[r.id] || []).length" class="am-sub-row">
                                <td :colspan="lead + columns.length" class="text-muted small">No breakdown data for this {{ NOUN[level] || 'row' }} in this period.</td>
                            </tr>
                        </template>
                    </template>
                </tbody>
                <tfoot v-if="totals">
                    <tr>
                        <td v-if="bulk.length"></td>
                        <td v-if="hasSwitch"></td>
                        <template v-for="(k, i) in columns" :key="k">
                            <td v-if="i === 0">{{ totalLabel }}</td>
                            <td v-else-if="['int', 'num', 'money', 'pct'].includes(format(k)) && k in totals && k !== 'quality_score'" class="am-n">{{ fmt(totals[k], format(k)) }}</td>
                            <td v-else></td>
                        </template>
                        <td v-if="canStatus && !hasSwitch"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</template>

<script setup>
/**
 * LeadSnap's ads/_table: a table for any section. Sortable headers, a totals row, an on/off switch (Meta) or Pause / Enable button per
 * row, the daily budget changed in place, row ticks for bulk changes, Meta's "In draft" rows and Breakdown sub-rows, and the Results
 * of a lead campaign / ad set / ad opening its leads. Every change goes live on the platform; then `reload`.
 */
import { computed, reactive, ref, watch, watchEffect } from 'vue';
import { useRoute } from 'vue-router';
import http from '../../../../api/http';
import { useConfirm } from '../../../../composables/useConfirm';
import { useToast } from '../../../../composables/useToast';
import { column, fmt, periodQuery, report } from '../../ads';
import { singular } from './tableUtils';

const props = defineProps({
    account: { type: Object, required: true },
    rows: { type: Array, default: () => [] },
    columns: { type: Array, default: () => [] },
    level: { type: String, default: null },
    actions: { type: Array, default: () => [] },
    bulk: { type: Array, default: () => [] },
    switch: { type: Boolean, default: false },
    sort: { type: String, default: null },
    dir: { type: String, default: 'desc' },
    totals: { type: Object, default: null },
    totalLabel: { type: String, default: 'Total' },
    campaignLinks: { type: Boolean, default: false },
    drill: { type: Function, default: null },
    draftRows: { type: Array, default: () => [] },
    rowBreakdown: { type: Object, default: null },
    selected: { type: Array, default: () => [] },
});
const emit = defineEmits(['sort', 'reload', 'edit-ad', 'leads', 'update:selected']);

const route = useRoute();
const toast = useToast();
const { confirm } = useConfirm();

const NAME_KEYS = ['name', 'keyword', 'label', 'asset', 'segment', 'location', 'rule', 'schedule_day', 'rec_type', 'domain'];
const NOUN = { campaigns: 'campaign', ad_sets: 'ad set', ads: 'ad' };

const provider = computed(() => props.account.provider);
const canStatus = computed(() => !!props.level && props.actions.includes('status'));
const hasSwitch = computed(() => props.switch && canStatus.value);   // Meta: a switch at the start of the row instead of a button at the end
const canBudget = computed(() => !!props.level && props.actions.includes('budget'));
const canEdit = computed(() => props.level === 'ads' && props.actions.includes('edit'));
const lead = computed(() => (props.bulk.length ? 1 : 0) + (hasSwitch.value ? 1 : 0));
const period = computed(() => periodQuery(route.query));

const format = (k) => column(provider.value, k)[1];
const isNum = (k) => ['int', 'num', 'money', 'pct', 'budget'].includes(format(k));
const isNumber = (v) => v !== null && v !== undefined && v !== '' && !Number.isNaN(Number(v));
function headLabel(k) {
    const [lbl, f] = column(provider.value, k);
    return (lbl || 'Name') + (f === 'money' && props.account.currency && ['cost', 'budget'].includes(k) ? ` (${props.account.currency})` : '');
}
const hasDetail = (r) => r.detail && typeof r.detail === 'object' && Object.keys(r.detail).length > 0;
const leadable = (r) => provider.value === 'meta' && ['campaigns', 'ad_sets', 'ads'].includes(props.level) && r.result_label === 'Leads' && Number(r.results || 0) > 0;

const campaignTo = (id) => ({ name: 'ad-manager.campaign', params: { id: props.account.id, campaign: id }, query: period.value });
const draftTo = (d) => ({ name: 'ad-manager.new', query: { account: props.account.id, draft: d.id } });
const base = computed(() => `/ad-manager/accounts/${props.account.id}`);

/* ---- ticks ---- */
const ids = computed(() => props.rows.map((r) => String(r.id)));
const allPicked = computed(() => ids.value.length > 0 && ids.value.every((id) => props.selected.includes(id)));
const allBox = ref(null);
watchEffect(() => {
    if (allBox.value) allBox.value.indeterminate = props.selected.length > 0 && !allPicked.value;
});
function pick(r, on) {
    const id = String(r.id);
    emit('update:selected', on ? [...new Set([...props.selected, id])] : props.selected.filter((x) => x !== id));
}
const pickAll = (on) => emit('update:selected', on ? [...ids.value] : []);

/* ---- budgets in place ---- */
const budgets = reactive({});
watch(() => props.rows, (rows) => {
    Object.keys(budgets).forEach((k) => delete budgets[k]);
    rows.forEach((r) => { if (r.budget !== null && r.budget !== undefined) budgets[r.id] = Math.round(Number(r.budget) * 100) / 100; });
}, { immediate: true });

/* ---- changes ---- */
const busyId = ref(null);
function run(id, promise) {
    busyId.value = id;
    return report(promise, toast).then(() => emit('reload')).catch(() => {}).finally(() => { busyId.value = null; });
}

async function setStatus(r) {
    const turnOn = !r.active;
    if (turnOn) {
        const ok = await confirm({
            title: hasSwitch.value ? `Turn on ${r.name || 'this'}?` : `Start ${r.name || 'this'}?`,
            message: 'It can start spending budget.',
            confirmText: hasSwitch.value ? 'Turn on' : 'Enable',
            tone: 'primary',
        });
        if (!ok) return;
    }
    run(r.id, http.post(`${base.value}/${props.level}/${r.id}/status`, { active: turnOn ? 1 : 0, name: r.name || '' }));
}

function saveBudget(r) {
    run(r.id, http.post(`${base.value}/${props.level}/${r.id}/budget`, { amount: budgets[r.id], name: r.name || '', old: r.budget }));
}

async function duplicate(r) {
    const ok = await confirm({ title: `Duplicate ${r.name || 'this'}?`, message: 'The copy is created paused.', confirmText: 'Duplicate', tone: 'primary' });
    if (ok) run(r.id, http.post(`${base.value}/${props.level}/bulk`, { action: 'duplicate', ids: [String(r.id)] }));
}

async function deleteDraft(d) {
    const ok = await confirm({ title: `Delete draft "${d.name}"?`, message: 'The saved campaign is removed from the CRM. Nothing changes on Meta.', confirmText: 'Delete' });
    if (ok) run(`d${d.id}`, http.delete(`${base.value}/drafts/${d.id}`));
}
</script>
