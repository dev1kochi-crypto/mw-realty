<template>
    <PlanLockedCard v-if="locked" title="Ads" heading="Unlock Ads" icon="fas fa-rectangle-ad" feature="Ads" plural :locked="locked"
                    description="Run and follow your Meta, Google and Microsoft ads from the CRM, with their lead-form leads coming straight into Leads." />

    <div v-else-if="!data" class="text-center py-5">
        <span v-if="!loadError" class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></span>
        <div v-else class="text-muted">{{ loadError }}
            <button type="button" class="btn btn-link" @click="load()">Try again</button>
            <RouterLink :to="{ name: 'ad-manager.account', params: { id: route.params.id, section: 'campaigns' }, query: periodQuery(route.query) }">Back to campaigns</RouterLink>
        </div>
    </div>

    <div v-else class="am-acc" :class="{ 'am-busy': loading }" :aria-busy="loading">
        <AccountHead :account="account" section="campaigns" :sections="data.sections" :accounts="data.accounts" :period="data.p"
                     :error="data.error || ''" :loading="loading" @refresh="load(true)" />

        <template v-if="cp">
            <section class="portal-card am-card mt-3">
                <div class="am-acc-bar align-items-start">
                    <div class="min-w-0">
                        <p class="small text-muted mb-0">
                            <RouterLink :to="{ name: 'ad-manager.account', params: { id: account.id, section: 'campaigns' }, query: periodQuery(route.query) }">Campaigns</RouterLink> ›
                        </p>
                        <h2 class="am-acc-cp-name">{{ cp.name }}</h2>
                        <p class="d-flex flex-wrap align-items-center gap-2 mt-2 mb-0">
                            <span class="am-acc-chip" :class="cp.active ? 'is-ok' : 'is-no'">{{ cp.status }}</span>
                            <span v-if="cp.type" class="am-acc-chip">{{ cp.type }}</span>
                            <span v-if="cp.bid" class="am-acc-chip">{{ cp.bid }}</span>
                            <span class="small text-muted">Budget: {{ fmt(cp.budget ?? null, 'money') }} {{ account.currency }}{{ cp.budget_note ? ` · ${cp.budget_note}` : ' a day' }}</span>
                        </p>
                    </div>
                    <button v-if="actions.includes('status')" type="button" class="btn" :class="cp.active ? 'portal-btn-ghost' : 'btn-primary'" :disabled="busy" @click="toggleStatus">
                        <i class="fas me-1" :class="cp.active ? 'fa-pause' : 'fa-play'" aria-hidden="true"></i>{{ cp.active ? 'Pause campaign' : 'Enable campaign' }}
                    </button>
                </div>

                <details v-if="actions.some((a) => ['rename', 'budget', 'delete'].includes(a))" class="am-acc-detail mt-3">
                    <summary>Edit campaign</summary>
                    <div class="am-acc-form-grid mt-3">
                        <form v-if="actions.includes('rename')" class="am-acc-inline" @submit.prevent="rename">
                            <label class="visually-hidden" for="am-cp-name">Campaign name</label>
                            <input id="am-cp-name" v-model="name" type="text" class="form-control form-control-sm" maxlength="255" required>
                            <button type="submit" class="btn btn-sm portal-btn-ghost" :disabled="busy">Rename</button>
                        </form>
                        <template v-if="actions.includes('budget')">
                            <form v-if="!cp.budget_note && cp.budget !== null && cp.budget !== undefined" class="am-acc-inline" @submit.prevent="saveBudget">
                                <label class="small text-muted text-nowrap" for="am-cp-budget">Daily budget{{ account.currency ? ` (${account.currency})` : '' }}</label>
                                <input id="am-cp-budget" v-model="budget" type="number" min="1" step="0.01" class="form-control form-control-sm" required>
                                <button type="submit" class="btn btn-sm portal-btn-ghost" :disabled="busy">Save budget</button>
                            </form>
                            <p v-else class="small text-muted mb-0">{{ cp.budget_note || 'No campaign budget to change here.' }}</p>
                        </template>
                    </div>
                    <div v-if="actions.includes('delete')" class="am-acc-danger">
                        <p class="small text-muted">Deleting removes the campaign on {{ account.label }} with its ads. Its past numbers stay in reports there, but it cannot be started again.</p>
                        <button type="button" class="btn btn-sm btn-outline-danger" :disabled="busy" @click="destroy"><i class="fas fa-trash me-1" aria-hidden="true"></i>Delete campaign</button>
                    </div>
                </details>
            </section>

            <template v-if="data.overview">
                <MetricChart :series="data.overview.series" :totals="data.overview.totals" :previous="data.previous" :provider="account.provider"
                             :currency="account.currency" title="Campaign performance" class="mt-3" />
                <KpiTiles :provider="account.provider" :totals="data.overview.totals" :previous="data.previous" :currency="account.currency" :days="data.p?.days || 30" />
            </template>

            <div class="am-acc-bar mt-4">
                <h2 class="am-acc-h2 m-0">{{ childLabel }}</h2>
                <div class="d-flex flex-wrap gap-2">
                    <RouterLink :to="childTo('ads')" class="btn btn-sm portal-btn-ghost">Ads</RouterLink>
                    <RouterLink v-if="data.sections?.keywords" :to="childTo('keywords')" class="btn btn-sm portal-btn-ghost">Keywords</RouterLink>
                </div>
            </div>
            <p v-if="data.childError" class="alert alert-danger mt-3" role="alert">{{ data.childError }}</p>
            <section v-else-if="!data.rows?.total" class="portal-card am-card mt-3">
                <p class="text-muted mb-0">No {{ childLabel.toLowerCase() }} in this campaign{{ account.provider === 'microsoft' ? ' with impressions in this period' : '' }}.</p>
            </section>
            <template v-else>
                <AccountTable class="mt-3" :account="account" :columns="childColumns" :rows="data.rows.data" :totals="data.totals" sort="server"
                              :server-sort="data.sort" :server-dir="data.dir" :level="data.child" :actions="data.sections?.[data.child]?.actions || []"
                              :bulk="catalog.data?.bulk?.[account.provider]?.[data.child] || []" @changed="reload" />
                <CrmPagination class="mt-3" :meta="pageMeta(data.rows)" @change="goPage" />
            </template>
        </template>
    </div>
</template>

<script setup>
/**
 * One campaign (LeadSnap's ads_campaign.blade.php): its status, type, bid strategy and budget, with
 * pause / enable, rename, daily budget and delete; its daily chart and KPIs; then its ad groups (ad sets
 * on Meta) with their row changes, and links to its ads and keywords.
 */
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import http, { errorMessage } from '../../api/http';
import PlanLockedCard from '../../components/PlanLockedCard.vue';
import CrmPagination from '../../components/CrmPagination.vue';
import { planLocked } from '../../utils/planLocked';
import { useToast } from '../../composables/useToast';
import { useConfirm } from '../../composables/useConfirm';
import { catalog, fmt, loadCatalog, periodQuery, report } from './ads';
import AccountHead from './components/AccountHead.vue';
import MetricChart from './components/MetricChart.vue';
import KpiTiles from './components/KpiTiles.vue';
import AccountTable from './components/account/AccountTable.vue';
import { pageMeta } from './components/account/metrics';

const route = useRoute();
const router = useRouter();
const toast = useToast();
const { confirm } = useConfirm();

const data = ref(null);
const loading = ref(false);
const loadError = ref('');
const locked = ref(null);
const busy = ref(false);
const name = ref('');
const budget = ref('');

const account = computed(() => data.value?.c || {});
const cp = computed(() => data.value?.cp || null);
const actions = computed(() => data.value?.sections?.campaigns?.actions || []);
const childLabel = computed(() => data.value?.sections?.[data.value?.child]?.label || 'Ad groups');
const childColumns = computed(() => (data.value?.columns || []).filter((k) => k !== 'campaign'));
const base = computed(() => `/ad-manager/accounts/${route.params.id}`);
const childTo = (section) => ({ name: 'ad-manager.account', params: { id: account.value.id, section }, query: { ...periodQuery(route.query), campaign: cp.value.id } });

let seq = 0;
function load(refresh = false) {
    if (route.name !== 'ad-manager.campaign') return Promise.resolve();
    const mine = ++seq;
    loading.value = true;
    loadError.value = '';
    return loadCatalog()
        .then(() => http.get(`${base.value}/campaigns/${route.params.campaign}`, { params: { ...route.query, refresh: refresh ? 1 : undefined } }))
        .then((res) => {
            if (mine !== seq) return;
            data.value = res.data;
            name.value = res.data.cp?.name || '';
            budget.value = res.data.cp?.budget !== null && res.data.cp?.budget !== undefined ? Math.round(res.data.cp.budget * 100) / 100 : '';
        })
        .catch((e) => {
            if (mine !== seq) return;
            locked.value = planLocked(e);
            if (!locked.value) {
                loadError.value = e.response?.status === 404 ? 'This campaign was not found in the account. It may have been deleted.' : errorMessage(e);
                data.value = null;
            }
        })
        .finally(() => { if (mine === seq) loading.value = false; });
}
const reload = () => load();
onMounted(() => load());
watch(() => [route.name, route.params.id, route.params.campaign, JSON.stringify(route.query)], () => load());

function goPage(page) {
    router.push({ query: { ...route.query, page } });
}

function run(promise) {
    busy.value = true;
    return report(promise, toast).then((d) => { reload(); return d; }).catch(() => null).finally(() => { busy.value = false; });
}

async function toggleStatus() {
    const c = cp.value;
    if (!c.active && !(await confirm({ title: `Start ${c.name}?`, message: 'It starts spending its budget.', confirmText: 'Enable campaign', tone: 'warning' }))) return;
    run(http.post(`${base.value}/campaigns/${c.id}/status`, { name: c.name, active: c.active ? 0 : 1 }));
}
function rename() {
    run(http.post(`${base.value}/campaigns/${cp.value.id}/rename`, { name: name.value, old: cp.value.name }));
}
function saveBudget() {
    run(http.post(`${base.value}/campaigns/${cp.value.id}/budget`, { name: cp.value.name, old: cp.value.budget, amount: budget.value }));
}
async function destroy() {
    const c = cp.value;
    const ok = await confirm({
        title: `Delete "${c.name}"?`,
        message: `This removes the campaign on ${account.value.label} with its ads. Its past numbers stay in reports there, but it cannot be started again.`,
        confirmText: 'Delete campaign',
        tone: 'danger',
    });
    if (!ok) return;
    busy.value = true;
    report(http.delete(`${base.value}/campaigns/${c.id}`, { data: { name: c.name, confirm: 1 } }), toast)
        .then(() => router.push({ name: 'ad-manager.account', params: { id: account.value.id, section: 'campaigns' }, query: periodQuery(route.query) }))
        .catch(() => {})
        .finally(() => { busy.value = false; });
}
</script>
