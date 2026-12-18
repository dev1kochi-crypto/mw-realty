<template>
    <div>
        <!-- Bulk edit (LeadSnap's ads._bulk): shows when rows are ticked -->
        <div v-if="bulkActions.length && picked.length" class="portal-card am-acc-bulk" role="region" aria-label="Change the selected rows">
            <div class="am-acc-bulk__bar">
                <strong>{{ picked.length }} selected</strong>
                <button v-for="a in simpleActions" :key="a" type="button" class="btn btn-sm portal-btn-ghost" :class="{ 'text-danger': a === 'remove' }" :disabled="busy" @click="runSimple(a)">
                    {{ bulkLabel(a) }}
                </button>
                <button v-if="bulkActions.includes('budget')" type="button" class="btn btn-sm portal-btn-ghost" :aria-expanded="panel === 'budget'" :disabled="busy"
                        @click="panel = panel === 'budget' ? null : 'budget'">{{ bulkLabel('budget') }}</button>
                <button type="button" class="btn btn-link btn-sm ms-auto" @click="picked = []; panel = null">Clear selection</button>
            </div>
            <form v-if="panel === 'budget'" class="am-acc-bulk__panel" @submit.prevent="runBudget">
                <label class="small fw-semibold" for="am-bk-mode">Daily budget</label>
                <select id="am-bk-mode" v-model="budgetMode" class="form-select form-select-sm w-auto">
                    <option value="set">Set to</option><option value="up">Increase by %</option><option value="down">Decrease by %</option>
                </select>
                <label class="visually-hidden" for="am-bk-val">Amount</label>
                <input id="am-bk-val" v-model="budgetValue" type="number" min="0.01" step="0.01" class="form-control form-control-sm w-auto" :placeholder="`${account.currency || 'Amount'} or %`" required>
                <span class="small text-muted">Shared and lifetime budgets are skipped.</span>
                <button type="submit" class="btn btn-sm btn-primary" :disabled="busy">Apply to {{ picked.length }} selected</button>
                <button type="button" class="btn btn-sm portal-btn-ghost" @click="panel = null">Cancel</button>
            </form>
        </div>

        <div class="portal-card am-acc-table">
            <div class="am-acc-tbl">
                <table>
                    <thead>
                        <tr>
                            <th v-if="bulkActions.length" class="am-acc-ck">
                                <input type="checkbox" class="form-check-input" :checked="allPicked" aria-label="Select all rows on this page" @change="toggleAll($event.target.checked)">
                            </th>
                            <th v-for="k in columns" :key="k" scope="col" :class="{ 'text-end': isNum(k) }" :aria-sort="sortKey === k ? (sortDir === 'asc' ? 'ascending' : 'descending') : undefined">
                                <button v-if="sortable && k !== 'preview'" type="button" class="am-acc-sort" @click="sortBy(k)">
                                    {{ head(k) }}<span v-if="sortKey === k" aria-hidden="true"> {{ sortDir === 'asc' ? '↑' : '↓' }}</span>
                                </button>
                                <template v-else>{{ head(k) }}</template>
                            </th>
                            <th v-if="canStatus"><span class="visually-hidden">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(r, i) in shown" :key="r.id ?? i">
                            <td v-if="bulkActions.length" class="am-acc-ck">
                                <input v-model="picked" type="checkbox" class="form-check-input" :value="String(r.id)" :aria-label="`Select ${r.name ?? r.id}`">
                            </td>
                            <td v-for="k in columns" :key="k" :class="{ 'text-end': isNum(k) }">
                                <!-- delivery -->
                                <template v-if="format(k) === 'delivery'">
                                    <span class="am-acc-dot" :class="{ 'is-on': r.active, 'is-bad': r.state === 'issues' }" aria-hidden="true"></span> {{ r.status || '—' }}
                                </template>
                                <template v-else-if="format(k) === 'status'">
                                    <span class="am-acc-chip" :class="r.active ? 'is-ok' : 'is-no'">{{ r[k] || '—' }}</span>
                                </template>
                                <template v-else-if="format(k) === 'preview'">
                                    <img v-if="r[k]" class="am-acc-thumb" :src="r[k]" alt="" loading="lazy" referrerpolicy="no-referrer">
                                    <span v-else class="am-acc-thumb" aria-hidden="true"></span>
                                </template>
                                <template v-else-if="format(k) === 'actions'">
                                    <span class="d-inline-flex gap-2">
                                        <RouterLink v-if="level === 'campaigns'" :to="campaignTo(r.id)" class="small">Charts</RouterLink>
                                        <a v-else-if="r.edit_url" :href="r.edit_url" target="_blank" rel="noopener" class="small">Edit</a>
                                    </span>
                                </template>
                                <template v-else-if="format(k) === 'budget'">
                                    <form v-if="canBudget && !r.budget_note && r[k] !== null && r[k] !== undefined" class="am-acc-inline justify-content-end" @submit.prevent="saveBudget(r, $event)">
                                        <label class="visually-hidden" :for="`am-b-${r.id}`">Daily budget for {{ r.name }}</label>
                                        <input :id="`am-b-${r.id}`" name="amount" type="number" min="1" step="0.01" class="form-control form-control-sm" :value="Math.round(r[k] * 100) / 100" required>
                                        <button type="submit" class="btn btn-sm portal-btn-ghost" :disabled="busy">Save</button>
                                    </form>
                                    <template v-else>
                                        {{ fmt(r[k], 'money') }}<div v-if="r.budget_note" class="small text-muted">{{ r.budget_note }}</div>
                                    </template>
                                </template>
                                <template v-else-if="format(k) === 'text'">
                                    <div v-if="NAME_KEYS.includes(k)" class="am-acc-name">
                                        <RouterLink v-if="campaignLinks && k === 'name' && r.id" :to="campaignTo(r.id)"><strong>{{ r[k] }}</strong></RouterLink>
                                        <strong v-else>{{ blank(r[k]) ? '—' : r[k] }}</strong>
                                        <div v-if="k === 'name' && r.type && !columns.includes('type')" class="small text-muted">{{ r.type }}</div>
                                        <details v-if="r.detail && Object.keys(r.detail).length" class="am-acc-detail">
                                            <summary>Details</summary>
                                            <dl class="mb-0"><template v-for="(dv, dk) in r.detail" :key="dk"><dt>{{ dk }}</dt><dd>{{ dv }}</dd></template></dl>
                                        </details>
                                    </div>
                                    <RouterLink v-else-if="k === 'campaign' && r.campaign_id" :to="campaignTo(r.campaign_id)">{{ r[k] }}</RouterLink>
                                    <template v-else-if="k === 'date' && r[k]">{{ formatDate(r[k]) }}</template>
                                    <template v-else>{{ blank(r[k]) ? '—' : r[k] }}</template>
                                </template>
                                <template v-else>
                                    {{ fmt(r[k], k === 'quality_score' ? 'int' : format(k)) }}
                                    <div v-if="['results', 'cost_per_result'].includes(k) && r.result_label && !blank(r[k])" class="small text-muted">
                                        {{ k === 'results' ? r.result_label : `Per ${singular(r.result_label)}` }}
                                    </div>
                                </template>
                            </td>
                            <td v-if="canStatus" class="text-end">
                                <button type="button" class="btn btn-sm portal-btn-ghost" :disabled="busy" @click="toggleStatus(r)">
                                    {{ r.active ? 'Pause' : 'Enable' }}<span class="visually-hidden"> {{ r.name }}</span>
                                </button>
                            </td>
                        </tr>
                    </tbody>
                    <tfoot v-if="totals">
                        <tr class="am-acc-total">
                            <td v-if="bulkActions.length"></td>
                            <td v-for="(k, i) in columns" :key="k" :class="{ 'text-end': isNum(k) }">
                                <template v-if="i === 0">Total</template>
                                <template v-else-if="['int', 'num', 'money', 'pct'].includes(format(k)) && k in totals && k !== 'quality_score'">{{ fmt(totals[k], format(k)) }}</template>
                            </td>
                            <td v-if="canStatus"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
</template>

<script setup>
/**
 * LeadSnap's ads._table for the account pages: one table of a report or of a campaign's ad groups / ad
 * sets. Labels and formats come from the catalog (column(provider, key)). Sorting is done here
 * (client) or by the server through ?sort=&dir= (sort="server"). With `level` and `actions` it also
 * offers LeadSnap's row changes (pause / enable, daily budget) and, with `bulk`, the bulk edit bar.
 * Emits `changed` after a change went through, so the page reloads.
 */
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import http from '../../../../api/http';
import { useToast } from '../../../../composables/useToast';
import { useConfirm } from '../../../../composables/useConfirm';
import { catalog, column, fmt, formatDate, periodQuery, report } from '../../ads';

const props = defineProps({
    account: { type: Object, required: true },
    columns: { type: Array, default: () => [] },
    rows: { type: Array, default: () => [] },
    totals: { type: Object, default: null },
    campaignLinks: { type: Boolean, default: false },
    sort: { type: String, default: 'client' }, // client | server | none
    serverSort: { type: String, default: null },
    serverDir: { type: String, default: 'desc' },
    level: { type: String, default: null },
    actions: { type: Array, default: () => [] },
    bulk: { type: Array, default: () => [] },
});
const emit = defineEmits(['changed']);

const NAME_KEYS = ['name', 'keyword', 'label', 'asset', 'segment', 'location', 'rule', 'schedule_day', 'rec_type', 'domain'];
const route = useRoute();
const router = useRouter();
const toast = useToast();
const { confirm } = useConfirm();

const format = (k) => column(props.account.provider, k)[1];
const isNum = (k) => ['int', 'num', 'money', 'pct', 'budget'].includes(format(k));
const blank = (v) => v === null || v === undefined || v === '';
const singular = (s) => String(s).toLowerCase().replace(/ies$/, 'y').replace(/s$/, '');
function head(k) {
    const [label, f] = column(props.account.provider, k);
    return (label || 'Name') + (['money', 'budget'].includes(f) && props.account.currency && ['cost', 'budget'].includes(k) ? ` (${props.account.currency})` : '');
}
const campaignTo = (id) => ({ name: 'ad-manager.campaign', params: { id: props.account.id, campaign: id }, query: periodQuery(route.query) });

/* ---- Sorting ---- */
const sortable = computed(() => props.sort !== 'none');
const localKey = ref(null);
const localDir = ref('desc');
const sortKey = computed(() => (props.sort === 'server' ? props.serverSort : localKey.value));
const sortDir = computed(() => (props.sort === 'server' ? props.serverDir : localDir.value));
function sortBy(k) {
    const dir = sortKey.value === k && sortDir.value === 'desc' ? 'asc' : 'desc';
    if (props.sort === 'server') {
        const { page, ...rest } = route.query; // eslint-disable-line no-unused-vars
        router.push({ query: { ...rest, sort: k, dir } });
        return;
    }
    localKey.value = k;
    localDir.value = dir;
}
const shown = computed(() => {
    if (props.sort !== 'client' || !localKey.value) return props.rows;
    const k = localKey.value;
    const sign = localDir.value === 'asc' ? 1 : -1;
    return [...props.rows].sort((a, b) => {
        const x = a[k];
        const y = b[k];
        const numeric = (x !== null && x !== '' && !Number.isNaN(Number(x))) || (y !== null && y !== '' && !Number.isNaN(Number(y)));
        const cmp = numeric ? (Number(x) || 0) - (Number(y) || 0) : String(x ?? '').localeCompare(String(y ?? ''), undefined, { numeric: true, sensitivity: 'base' });
        return cmp * sign;
    });
});

/* ---- Row changes ---- */
const busy = ref(false);
const canStatus = computed(() => !!props.level && props.actions.includes('status'));
const canBudget = computed(() => !!props.level && props.actions.includes('budget'));
const base = computed(() => `/ad-manager/accounts/${props.account.id}`);

function send(promise) {
    busy.value = true;
    return report(promise, toast)
        .then((d) => { emit('changed'); return d; })
        .catch(() => null)
        .finally(() => { busy.value = false; });
}

async function toggleStatus(r) {
    if (!r.active && !(await confirm({ title: `Start ${r.name || 'this'}?`, message: 'It can start spending budget.', confirmText: 'Enable', tone: 'warning' }))) return;
    send(http.post(`${base.value}/${props.level}/${r.id}/status`, { name: r.name || '', active: r.active ? 0 : 1 }));
}
function saveBudget(r, e) {
    const amount = e.target.elements.amount.value;
    send(http.post(`${base.value}/${props.level}/${r.id}/budget`, { name: r.name || '', old: r.budget, amount }));
}

/* ---- Bulk edit ---- */
const picked = ref([]);
const panel = ref(null);
const budgetMode = ref('set');
const budgetValue = ref('');
const bulkActions = computed(() => props.bulk || []);
const simpleActions = computed(() => bulkActions.value.filter((a) => ['enable', 'pause', 'duplicate', 'remove'].includes(a)));
const bulkLabel = (a) => catalog.data?.bulk_actions?.[a] || a;
const allPicked = computed(() => shown.value.length > 0 && shown.value.every((r) => picked.value.includes(String(r.id))));
function toggleAll(on) { picked.value = on ? shown.value.map((r) => String(r.id)) : []; }
const what = computed(() => ({ campaigns: 'campaign', ad_groups: 'ad group', ad_sets: 'ad set', ads: 'ad', keywords: 'keyword' }[props.level] || 'item'));

async function runSimple(a) {
    const label = props.account.short;
    const ask = {
        remove: { title: `Remove the selected ${what.value}s?`, message: `They are removed on ${label}. ${props.account.provider === 'google' ? 'Removed items stay in reports but cannot be enabled again.' : 'This cannot be undone.'}`, confirmText: 'Remove', tone: 'danger' },
        enable: { title: `Enable the selected ${what.value}s?`, message: 'They can start spending budget.', confirmText: 'Enable', tone: 'warning' },
        duplicate: { title: `Duplicate the selected ${what.value}s?`, message: `${what.value === 'ad' ? '' : 'Everything under them is copied too. '}The copies are created paused, named “… - Copy”.`, confirmText: 'Duplicate', tone: 'primary' },
    }[a];
    if (ask && !(await confirm(ask))) return;
    bulkSend({ action: a });
}
function runBudget() { bulkSend({ action: 'budget', budget_mode: budgetMode.value, budget_value: budgetValue.value }); }
function bulkSend(body) {
    send(http.post(`${base.value}/${props.level}/bulk`, { ids: picked.value, ...body })).then((d) => {
        if (d) { picked.value = []; panel.value = null; }
    });
}
</script>
