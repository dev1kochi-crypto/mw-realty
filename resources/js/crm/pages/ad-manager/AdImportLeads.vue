<template>
    <div class="am-ep">
        <PlanLockedCard v-if="locked" title="Import ad leads" heading="Unlock the Ads manager" icon="fas fa-rectangle-ad" feature="Ads" plural :locked="locked"
                        description="Bring the leads of your Google Ads, Facebook & Instagram and Microsoft Advertising lead forms into the CRM." />
        <template v-else>
            <div v-if="!data" class="text-center py-5">
                <span v-if="!loadError" class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></span>
                <div v-else class="am-muted">{{ loadError }}
                    <button type="button" class="btn btn-link" @click="load()">Try again</button>
                    <RouterLink :to="{ name: 'ad-manager.accounts' }" class="btn btn-link">Ad accounts</RouterLink>
                </div>
            </div>

            <template v-else>
                <AccountHead :account="data.c" section="settings" :sections="catalog.data?.sections?.[data.c.provider] || {}" />

                <!-- Microsoft Advertising: leads from a CSV export -->
                <section v-if="data.csv" class="am-box am-box--big am-narrow mt-3">
                    <div class="am-phead">
                        <div>
                            <h3 class="mb-0">Import leads from a file</h3>
                            <p class="am-muted mt-1 mb-0">Bring leads submitted on Microsoft Advertising lead forms into the CRM. New leads arrive by themselves through the webhook; use this for leads from before, or ones the webhook missed.</p>
                        </div>
                        <RouterLink :to="settingsTo" class="btn portal-btn-ghost">Back to settings</RouterLink>
                    </div>

                    <ol class="am-steps">
                        <li>
                            In <a v-if="data.c.manage_url" :href="data.c.manage_url" target="_blank" rel="noopener">Microsoft Advertising</a><template v-else>Microsoft Advertising</template>,
                            open <strong>Tools → Lead forms</strong> (or the lead form asset) and download the leads as a <strong>CSV</strong> file.
                        </li>
                        <li>Upload that file here. Any CSV with a header row works: columns such as Email, Phone, First name, Last name, Company, Campaign name, Submit time.</li>
                        <li>
                            The CRM adds each lead to Leads. A lead already in the CRM (from an earlier upload or the webhook) is not added again, so uploading the same file twice is safe.
                            The same person from the same campaign is skipped as a duplicate; from a different campaign they become a new lead.
                        </li>
                    </ol>

                    <form class="am-tools am-csvform" @submit.prevent="uploadCsv">
                        <label class="visually-hidden" for="am-csv-file">CSV file with the leads</label>
                        <input id="am-csv-file" ref="fileInput" type="file" class="form-control" accept=".csv,text/csv" required @change="file = $event.target.files[0] || null">
                        <button type="submit" class="btn btn-primary" :disabled="!file || saving">
                            <span v-if="saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span><i v-else class="fas fa-download me-1" aria-hidden="true"></i>Import leads
                        </button>
                    </form>
                    <p class="am-muted am-small mt-2 mb-0">Up to 5 MB and 5,000 leads per file. Comma, semicolon or tab separated.</p>

                    <div v-if="result" class="mt-3" role="status">
                        <p v-if="result.message" class="mb-1 fw-semibold" :class="result.success === false ? 'text-danger' : 'text-success'">{{ result.message }}</p>
                        <p v-if="result.error" class="am-warn mb-0">{{ result.error }}</p>
                    </div>
                </section>

                <!-- Meta / Google: the platform's lead-form leads -->
                <template v-else>
                    <section class="am-box am-box--big mt-3">
                        <div class="am-phead">
                            <div>
                                <h3 class="mb-0">Import existing leads</h3>
                                <p class="am-muted mt-1 mb-0">Leads submitted on {{ data.c.label }} lead forms. Tick the ones you want in the CRM. Leads that arrive from now on are added by themselves.</p>
                            </div>
                            <RouterLink :to="settingsTo" class="btn portal-btn-ghost">Back to settings</RouterLink>
                        </div>

                        <form class="am-tools" role="search" @submit.prevent="apply({ q: q || undefined })">
                            <label class="visually-hidden" for="il-days">Submitted</label>
                            <select id="il-days" class="form-select" :value="String(data.days)" @change="apply({ days: $event.target.value })">
                                <option v-for="(t, k) in data.dayOptions" :key="k" :value="String(k)">{{ t }}</option>
                            </select>
                            <template v-if="campaignList.length">
                                <label class="visually-hidden" for="il-c">Campaign</label>
                                <select id="il-c" class="form-select" :value="String(route.query.campaign || '')" @change="apply({ campaign: $event.target.value || undefined })">
                                    <option value="">All campaigns</option>
                                    <option v-for="[cid, n] in campaignList" :key="cid" :value="String(cid)">{{ n }}</option>
                                </select>
                            </template>
                            <label class="visually-hidden" for="il-show">Show</label>
                            <select id="il-show" class="form-select" :value="data.show" @change="apply({ show: $event.target.value })">
                                <option value="new">Not in the CRM yet</option>
                                <option value="all">All leads</option>
                            </select>
                            <label class="visually-hidden" for="il-q">Search</label>
                            <input id="il-q" v-model="q" type="search" class="form-control" placeholder="Search name, email, phone, campaign or ad">
                            <button type="submit" class="btn portal-btn-ghost">Filter</button>
                            <div class="am-tools__sp">
                                <button type="button" class="btn portal-btn-ghost" :disabled="loading" :title="`Read the leads from ${data.c.label} again`" @click="load(true)">
                                    <i class="fas fa-rotate me-1" :class="{ 'fa-spin': loading }" aria-hidden="true"></i>Refresh
                                </button>
                            </div>
                        </form>
                        <p class="am-muted am-small mt-2 mb-0">
                            {{ plural(data.total, 'lead') }} on {{ data.c.label }} in the {{ String(data.dayOptions[data.days] || '').toLowerCase() }}, {{ Number(data.newCount).toLocaleString() }} not in the CRM yet.
                            <template v-if="data.c.provider === 'meta'">Meta keeps lead-form leads for 90 days.</template>
                            <template v-else>Google keeps lead form submissions for a limited time; older ones are only in Google Ads.</template>
                            The same person from the same ad is skipped as a duplicate; from a different ad they become a new lead.
                        </p>
                    </section>

                    <p v-if="data.error" class="am-box am-err mt-3" role="alert">{{ data.c.label }} did not answer: {{ data.error }}</p>

                    <section v-else-if="!data.rows.length" class="am-box am-box--big mt-3">
                        <p class="am-muted mb-0">
                            {{ data.total ? 'Nothing to show with these filters.' : 'No lead-form leads in this period.' }}
                            <a v-if="data.total && data.show === 'new'" href="#" @click.prevent="apply({ show: 'all' })">Show all leads</a>
                        </p>
                    </section>

                    <div v-else :class="{ 'am-dim': loading || saving }">
                        <div class="am-box am-ilbar">
                            <strong>{{ picked.length }} selected</strong>
                            <button type="button" class="btn btn-primary" :disabled="!picked.length || saving" @click="importLeads(false)">Import selected</button>
                            <button v-if="data.newCount" type="button" class="btn portal-btn-ghost" :disabled="saving" @click="importLeads(true)">Import all {{ Number(data.newCount).toLocaleString() }} new</button>
                        </div>

                        <div class="am-box am-box--tbl am-tbl mt-2">
                            <table>
                                <thead>
                                    <tr>
                                        <th class="am-ck">
                                            <input class="form-check-input" type="checkbox" aria-label="Select all new leads on this page" :disabled="!pickable.length"
                                                   :checked="pickable.length > 0 && picked.length === pickable.length" :indeterminate.prop="picked.length > 0 && picked.length < pickable.length"
                                                   @change="picked = $event.target.checked ? pickable.map((l) => l.id) : []">
                                        </th>
                                        <th>Lead</th><th>Contact</th><th>Campaign / {{ groupWord.toLowerCase() }} / ad</th><th>Form</th><th>Submitted</th><th>In the CRM</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="l in data.rows" :key="l.id" :class="{ 'is-picked': picked.includes(l.id) }">
                                        <td class="am-ck">
                                            <input v-if="canPick(l)" v-model="picked" class="form-check-input" type="checkbox" :value="l.id" :aria-label="`Select ${l.who?.name || `lead ${l.id}`}`">
                                        </td>
                                        <td>
                                            <strong>{{ l.who?.name || 'No name given' }}</strong>
                                            <details v-if="l.answers?.length" class="am-detail">
                                                <summary>Answers</summary>
                                                <dl><template v-for="(a, i) in l.answers" :key="i"><dt>{{ a.label || a.key }}</dt><dd>{{ a.value }}</dd></template></dl>
                                            </details>
                                        </td>
                                        <td class="am-small">
                                            <template v-if="l.who?.email || l.who?.phone">{{ l.who?.email || '' }}<br v-if="l.who?.email && l.who?.phone">{{ l.who?.phone || '' }}</template>
                                            <template v-else>—</template>
                                        </td>
                                        <td class="am-small">
                                            {{ l.info?.campaign || l.info?.campaign_id || '—' }}
                                            <div v-if="l.info?.adset || l.info?.ad_group" class="am-muted">{{ groupWord }}: {{ l.info.adset || l.info.ad_group }}</div>
                                            <div v-if="l.info?.ad || l.info?.ad_id" class="am-muted">Ad: {{ l.info.ad || l.info.ad_id }}</div>
                                        </td>
                                        <td class="am-small">
                                            {{ l.info?.form || '—' }}
                                            <div v-if="l.info?.page" class="am-muted">{{ l.info.page }}</div>
                                        </td>
                                        <td class="am-small text-nowrap">{{ l.at ? formatDateTime(l.at) : '—' }}</td>
                                        <td>
                                            <span v-if="!l.stored" class="am-chip">New</span>
                                            <RouterLink v-else-if="l.stored.lead_id" :to="{ name: 'leads.show', params: { id: l.stored.lead_id } }" class="am-chip is-ok">Added</RouterLink>
                                            <RouterLink v-else-if="l.stored.duplicate_of" :to="{ name: 'leads.show', params: { id: l.stored.duplicate_of } }" class="am-chip"
                                                        title="The same person already came from this ad">Duplicate</RouterLink>
                                            <span v-else-if="l.stored.is_test" class="am-chip">Test</span>
                                            <template v-else>
                                                <span class="am-chip is-no" :title="l.stored.error">Not added</span>
                                                <div v-if="l.stored.error" class="am-muted am-small">{{ limit(l.stored.error, 80) }}</div>
                                            </template>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </template>
            </template>
        </template>
    </div>
</template>

<script setup>
/**
 * CRM › Ads › an ad account › Import existing leads (LeadSnap's ads_import_leads + ads_import_leads_csv):
 * Meta and Google: the lead-form leads of the last 7 / 30 / 90 days, filtered by campaign, state and a
 * search, ticked and added to Leads. Microsoft has no lead download in its API, so its leads come from a
 * CSV export of Microsoft Advertising.
 */
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import http, { errorMessage } from '../../api/http';
import PlanLockedCard from '../../components/PlanLockedCard.vue';
import { planLocked } from '../../utils/planLocked';
import { useToast } from '../../composables/useToast';
import { useConfirm } from '../../composables/useConfirm';
import { catalog, formatDateTime, loadCatalog, report } from './ads';
import AccountHead from './components/AccountHead.vue';
import { plural } from './components/entry/entry';

const route = useRoute();
const router = useRouter();
const toast = useToast();
const { confirm } = useConfirm();

const data = ref(null);
const loadError = ref('');
const locked = ref(null);
const loading = ref(false);
const saving = ref(false);
const picked = ref([]);
const q = ref(String(route.query.q || ''));
const file = ref(null);
const fileInput = ref(null);
const result = ref(null);

const id = computed(() => route.params.id);
const settingsTo = computed(() => ({ name: 'ad-manager.account', params: { id: id.value, section: 'settings' } }));
const groupWord = computed(() => (data.value?.c?.provider === 'meta' ? 'Ad set' : 'Ad group'));
const campaignList = computed(() => Object.entries(data.value?.campaigns || {}));
const canPick = (l) => !l.stored || (!l.stored.lead_id && !l.stored.duplicate_of && !l.stored.is_test);
const pickable = computed(() => (data.value?.rows || []).filter(canPick));
const limit = (s, n) => (s && s.length > n ? `${s.slice(0, n - 1)}…` : s);

function load(refresh = false) {
    loadError.value = '';
    loading.value = true;
    const { days, campaign, show } = route.query;
    return Promise.all([
        loadCatalog().catch(() => null),
        http.get(`/ad-manager/accounts/${id.value}/import-leads`, { params: { days, campaign, show, q: route.query.q, refresh: refresh ? 1 : undefined } }),
    ])
        .then(([, res]) => {
            data.value = res.data;
            const ids = new Set((res.data.rows || []).filter(canPick).map((l) => l.id));
            picked.value = picked.value.filter((x) => ids.has(x));
        })
        .catch((e) => {
            locked.value = planLocked(e);
            loadError.value = e.response?.status === 404 ? 'This ad account cannot import leads: it is not connected, or its platform has no lead forms to read.' : errorMessage(e);
        })
        .finally(() => { loading.value = false; });
}

/** Filters live in the address bar (like LeadSnap's GET form). */
function apply(set) {
    const next = { ...route.query, q: q.value || undefined, ...set };
    Object.keys(next).forEach((k) => { if (next[k] === '' || next[k] === undefined) delete next[k]; });
    router.replace({ query: next });
}

async function importLeads(allNew) {
    if (allNew) {
        const ok = await confirm({
            title: 'Import all new leads?',
            message: `Import all ${Number(data.value.newCount).toLocaleString()} leads that are not in the CRM yet (the ${String(data.value.dayOptions[data.value.days] || '').toLowerCase()})?`,
            confirmText: 'Import',
            tone: 'primary',
        });
        if (!ok) return;
    } else if (!picked.value.length) {
        toast.error('Tick at least one lead to import.');
        return;
    }
    saving.value = true;
    const body = allNew ? { days: data.value.days, all_new: 1 } : { days: data.value.days, ids: picked.value };
    report(http.post(`/ad-manager/accounts/${id.value}/import-leads`, body), toast)
        .then(() => { picked.value = []; return load(); })
        .catch(() => { /* toast shown */ })
        .finally(() => { saving.value = false; });
}

function uploadCsv() {
    if (!file.value) {
        toast.error('Choose the CSV file with the leads.');
        return;
    }
    saving.value = true;
    result.value = null;
    const form = new FormData();
    form.append('file', file.value);
    http.post(`/ad-manager/accounts/${id.value}/import-leads-csv`, form, { headers: { 'Content-Type': 'multipart/form-data' } })
        .then((res) => {
            result.value = res.data;
            if (res.data?.message) toast.success(res.data.message);
            if (res.data?.error) toast.error(res.data.error);
            file.value = null;
            if (fileInput.value) fileInput.value.value = '';
        })
        .catch((e) => {
            result.value = { success: false, message: errorMessage(e) };
            toast.error(errorMessage(e));
        })
        .finally(() => { saving.value = false; });
}

onMounted(() => load());
watch(() => [route.query.days, route.query.campaign, route.query.show, route.query.q], () => load());
watch(id, () => { data.value = null; picked.value = []; result.value = null; load(); });
</script>
