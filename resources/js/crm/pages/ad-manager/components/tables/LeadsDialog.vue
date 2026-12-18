<template>
    <CrmModal :open="!!target" title="Leads" size="xl" scrollable body-class="am-dlg-body" @close="$emit('close')">
        <div class="am-ld-head">
            <div>
                <strong>{{ res?.title || target?.name || 'Leads' }}</strong>
                <div v-if="res" class="text-muted small">{{ total.toLocaleString() }} {{ total === 1 ? 'lead' : 'leads' }} · {{ dateLabel }}</div>
            </div>
            <button v-if="total" type="button" class="btn btn-sm btn-primary" @click="downloadCsv"><i class="fas fa-download me-1" aria-hidden="true"></i>Download CSV</button>
        </div>

        <nav class="am-seg" aria-label="Date range">
            <button v-for="(t, k) in catalog.data?.periods || {}" :key="k" type="button" :class="{ 'is-on': res?.p?.key === String(k) }"
                    :aria-current="res?.p?.key === String(k) ? 'true' : undefined" @click="setRange(k)">{{ t }}</button>
        </nav>

        <form class="am-ld-tools" role="search" @submit.prevent="search">
            <label class="visually-hidden" for="ld-q">Search leads</label>
            <input id="ld-q" v-model="q" type="search" class="form-control form-control-sm" placeholder="Search name, email, phone or answers">
            <label class="visually-hidden" for="ld-st">In the CRM</label>
            <select id="ld-st" v-model="status" class="form-select form-select-sm w-auto">
                <option value="">All leads</option><option value="in">Added to Leads</option><option value="not">Not added</option>
            </select>
            <button class="btn btn-sm portal-btn-ghost" type="submit">Search</button>
        </form>

        <div :class="{ 'am-busy': loading }" :aria-busy="loading ? 'true' : 'false'">
            <p v-if="loading && !res" class="text-muted mb-0">Loading leads…</p>
            <div v-else-if="loadError" class="alert alert-danger mb-0" role="alert">{{ loadError }}</div>
            <p v-else-if="res && !total" class="text-muted mb-0">
                {{ res.leadAll ? 'No leads match the search.' : `No leads from this ${noun} have reached the CRM for these dates.` }}
                <template v-if="!res.leadAll"> Meta may count leads that have not synced yet.</template>
            </p>
            <template v-else-if="res">
                <div class="am-tbl am-ld-tbl">
                    <table>
                        <thead><tr><th>Lead</th><th>Contact</th><th>{{ target.level === 'ads' ? 'Form' : target.level === 'ad_sets' ? 'Ad' : 'Ad set / ad' }}</th><th>Submitted</th><th>In the CRM</th></tr></thead>
                        <tbody>
                            <tr v-for="x in res.leadRows.data" :key="x.lead.id">
                                <td>
                                    <strong>{{ x.lead.person?.name || 'No name given' }}</strong>
                                    <details class="am-detail">
                                        <summary>Answers</summary>
                                        <dl><template v-for="(a, i) in x.lead.answers || []" :key="i"><dt>{{ a.label || a.key }}</dt><dd>{{ a.value }}</dd></template></dl>
                                    </details>
                                </td>
                                <td class="small">
                                    <a v-if="x.lead.person?.email" :href="`mailto:${x.lead.person.email}`">{{ x.lead.person.email }}</a>
                                    <br v-if="x.lead.person?.email && x.lead.person?.phone">
                                    <a v-if="x.lead.person?.phone" :href="`tel:${x.lead.person.phone}`">{{ x.lead.person.phone }}</a>
                                    <template v-if="!x.lead.person?.email && !x.lead.person?.phone">—</template>
                                </td>
                                <td class="small">
                                    <template v-if="target.level === 'ads'">{{ x.lead.info?.form || '—' }}</template>
                                    <template v-else-if="target.level === 'ad_sets'">{{ x.ad || '—' }}</template>
                                    <template v-else>{{ x.adset || '—' }}<div v-if="x.ad" class="text-muted">{{ x.ad }}</div></template>
                                </td>
                                <td class="small text-nowrap">{{ formatDateTime(x.lead.submitted_at) }}</td>
                                <td>
                                    <RouterLink v-if="x.lead.lead_id" class="am-tag is-ok" :to="{ name: 'leads.show', params: { id: x.lead.lead_id } }">Open lead</RouterLink>
                                    <span v-else class="am-tag is-no" :title="x.lead.error || ''">Not added</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <CrmPagination class="mt-2" :meta="pageMeta" @change="load({ page: $event })" />
            </template>
        </div>

        <div class="am-ld-sync">
            <span class="text-muted small">Leads arrive from Meta as people submit your forms.</span>
            <button type="button" class="am-linkbtn" :disabled="syncing" @click="sync">Check Meta for new leads now</button>
        </div>
    </CrmModal>
</template>

<script setup>
/**
 * LeadSnap's Ads Manager leads window: the Results of a lead campaign, ad set or ad open that row's lead-form leads for a date range,
 * with search, whether each is in Leads yet, and Download CSV.
 */
import { computed, ref, watch } from 'vue';
import http, { errorMessage } from '../../../../api/http';
import CrmModal from '../../../../components/CrmModal.vue';
import CrmPagination from '../../../../components/CrmPagination.vue';
import { useToast } from '../../../../composables/useToast';
import { catalog, formatDate, formatDateTime, report } from '../../ads';
import { exportCsv } from './tableUtils';

const props = defineProps({
    account: { type: Object, required: true },
    target: { type: Object, default: null },   // {level, id, name}
    period: { type: Object, default: () => ({}) },
});
defineEmits(['close']);

const toast = useToast();
const res = ref(null);
const loading = ref(false);
const loadError = ref('');
const syncing = ref(false);
const q = ref('');
const status = ref('');
const range = ref({});
const page = ref(1);

const KEY = { campaigns: 'campaign', ad_sets: 'adset', ads: 'ad' };
const noun = computed(() => ({ campaigns: 'campaign', ad_sets: 'ad set', ads: 'ad' }[props.target?.level] || 'campaign'));
const total = computed(() => res.value?.leadRows?.total || 0);
const dateLabel = computed(() => {
    const p = res.value?.p;
    if (!p) return '';
    return p.from === p.to ? formatDate(p.from) : `${formatDate(p.from)} – ${formatDate(p.to)}`;
});
const pageMeta = computed(() => {
    const r = res.value?.leadRows;
    if (!r) return null;
    return { ...r, from: (r.current_page - 1) * r.per_page + 1, to: Math.min(r.current_page * r.per_page, r.total) };
});
const url = computed(() => `/ad-manager/accounts/${props.account.id}/leads`);
const params = () => ({
    ...range.value, [KEY[props.target.level] || 'campaign']: props.target.id, name: props.target.name || '', q: q.value || undefined, status: status.value || undefined,
});

async function load(extra = {}) {
    if (!props.target) return;
    if (extra.page) page.value = extra.page;
    loading.value = true;
    loadError.value = '';
    try {
        const r = await http.get(url.value, { params: { ...params(), page: page.value } });
        res.value = r.data;
    } catch (e) {
        loadError.value = errorMessage(e, 'The leads could not be loaded. Try again.');
    } finally {
        loading.value = false;
    }
}

watch(() => props.target, (t) => {
    res.value = null;
    q.value = '';
    status.value = '';
    page.value = 1;
    range.value = { ...props.period };
    if (t) load();
}, { immediate: true });

function setRange(k) {
    range.value = { range: k };
    page.value = 1;
    load();
}
function search() {
    page.value = 1;
    load();
}
const downloadCsv = () => exportCsv(url.value, params());

function sync() {
    syncing.value = true;
    report(http.post(`/ad-manager/accounts/${props.account.id}/sync-leads`), toast).then(() => load()).catch(() => {}).finally(() => { syncing.value = false; });
}
</script>
