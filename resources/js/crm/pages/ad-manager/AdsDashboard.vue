<template>
    <div class="am-ep">
        <PlanLockedCard v-if="locked" title="Ads dashboard" heading="Unlock the Ads manager" icon="fas fa-rectangle-ad" feature="Ads" plural :locked="locked"
                        description="See every Google Ads, Facebook & Instagram and Microsoft Advertising account together: spend, clicks, conversions and the leads they bring in." />
        <template v-else>
            <div class="am-phead">
                <h1 class="am-h1">Ads dashboard</h1>
                <div class="am-acts">
                    <button v-if="data?.accounts.length" type="button" class="btn portal-btn-ghost" :disabled="loading" title="Read every account from its platform again" @click="load(true)">
                        <i class="fas fa-rotate me-1" :class="{ 'fa-spin': loading }" aria-hidden="true"></i>Refresh
                    </button>
                    <RouterLink :to="{ name: 'ad-manager.accounts' }" class="btn portal-btn-ghost">Ad accounts</RouterLink>
                </div>
            </div>
            <p v-if="data" class="am-muted am-lead">
                All your connected ad accounts together: {{ plural(data.accounts.length, 'account') }}<template v-if="data.currency"> · amounts in {{ data.currency }}</template><template v-if="data.fetchedAt"> · updated {{ ago(data.fetchedAt) }}</template>.
            </p>

            <div v-if="!data" class="text-center py-5">
                <span v-if="!loadError" class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></span>
                <div v-else class="am-muted">{{ loadError }} <button type="button" class="btn btn-link" @click="load()">Try again</button></div>
            </div>

            <template v-else>
                <div v-if="data.attention.length" class="am-box am-warnbox" role="status">
                    {{ data.attention.length }} {{ data.attention.length === 1 ? 'account needs' : 'accounts need' }} attention and {{ data.attention.length === 1 ? 'is' : 'are' }} not counted here:
                    <template v-for="(c, i) in data.attention" :key="c.id">
                        <RouterLink :to="{ name: 'ad-manager.platform', params: { provider: c.provider } }">{{ c.name || c.short }}</RouterLink>
                        ({{ c.state_label.toLowerCase() }})<template v-if="i < data.attention.length - 1">, </template>
                    </template>
                </div>

                <!-- Nothing connected yet -->
                <section v-if="!data.accounts.length" class="am-box am-box--big mt-3">
                    <h3>No ad account connected yet</h3>
                    <p class="am-muted">Connect a Google Ads, Facebook &amp; Instagram or Microsoft Advertising account. Its spend, impressions and clicks then add up here.</p>
                    <p v-if="connecting.error" class="am-err mt-0" role="alert">{{ connecting.error }}</p>
                    <div class="am-cards am-cards--empty">
                        <div v-for="p in catalog.data?.providers || []" :key="p.key" class="am-acard am-empty-p">
                            <div class="am-acard__hd"><ProviderLogo :provider="p.key" /><div><h3>{{ p.label }}</h3></div></div>
                            <div class="am-acard__acts">
                                <button v-if="p.configured" type="button" class="btn btn-primary btn-sm" :disabled="connecting.busy" @click="connect(p.key)">Connect account</button>
                                <span v-else class="am-chip is-no">Not set up on this server yet</span>
                            </div>
                        </div>
                    </div>
                    <RouterLink :to="{ name: 'ad-manager.accounts' }" class="btn portal-btn-ghost mt-3">All ad accounts</RouterLink>
                </section>

                <div v-else :class="{ 'am-dim': loading }">
                    <PeriodBar :period="data.p" :loading="loading" :refreshable="false" />

                    <p v-if="data.mixed" class="am-muted am-small mt-2 mb-0">
                        Your accounts bill in different currencies, so spend is shown per currency and cost ratios are left out of the totals.
                    </p>

                    <template v-if="data.totals">
                        <!-- Headline totals -->
                        <div class="am-dkpis" aria-label="Totals across all accounts">
                            <div v-for="k in kpiKeys" :key="k" class="am-box am-dkpi" :class="{ 'is-wide': k === 'cost' && data.mixed }">
                                <span class="am-dkpi__l">{{ kpiLabel(k) }}</span>
                                <ul v-if="k === 'cost' && data.mixed" class="am-cur">
                                    <li v-for="row in spendRows(data.totals)" :key="row.cur"><span class="am-cur__v">{{ row.amount }}</span><span class="am-cur__c">{{ row.cur }}</span></li>
                                </ul>
                                <span v-else class="am-dkpi__v">{{ k === 'cost' ? spendText(data.totals) : fmt(data.totals[k], kpiFormat(k), data.currency) }}</span>
                                <span v-if="kpiChange(k) !== null" class="am-dkpi__d" :class="kpiTone(k)" :title="`Previous ${dayWord}: ${prevText(k)}`">
                                    {{ signed(kpiChange(k)) }} vs previous {{ dayWord }}
                                </span>
                                <span v-else-if="data.previous && k === 'cost' && data.mixed" class="am-dkpi__d">
                                    Previous {{ dayWord }}: {{ spendRows(data.previous).map((r) => r.amount + (r.cur === 'Currency not set' ? '' : ` ${r.cur}`)).join(' · ') }}
                                </span>
                            </div>
                        </div>
                        <p class="am-muted am-small mt-2 mb-0">Leads received: lead-form leads that reached the CRM from all accounts in this period. Platform leads: leads as Meta reports them.</p>

                        <!-- Combined daily chart -->
                        <MetricChart :key="chartKey" :series="data.series" :totals="data.totals" :previous="data.previous" provider="all" :metrics="data.chartMetrics"
                                     :currency="data.currency" title="Performance across all accounts" />

                        <!-- By platform -->
                        <h2 class="am-h2">By platform</h2>
                        <div class="am-cards mt-0">
                            <section v-for="pf in data.platforms" :key="pf.key" class="am-box am-box--big am-acard">
                                <div class="am-acard__hd">
                                    <ProviderLogo :provider="pf.key" />
                                    <div>
                                        <h3>{{ pf.label }}</h3>
                                        <div class="am-muted am-small">{{ plural(pf.connected, 'account') }}<template v-if="pf.attention"> · {{ pf.attention }} {{ pf.attention === 1 ? 'needs' : 'need' }} attention</template></div>
                                    </div>
                                </div>
                                <template v-if="pf.totals">
                                    <dl class="am-pf">
                                        <div><dt>Spend</dt><dd>{{ spendText(pf.totals) }}</dd></div>
                                        <div><dt>Impressions</dt><dd>{{ fmt(pf.totals.impressions, 'int') }}</dd></div>
                                        <div><dt>Clicks</dt><dd>{{ fmt(pf.totals.clicks, 'int') }}</dd></div>
                                        <div><dt>CTR</dt><dd>{{ fmt(pf.totals.ctr, 'pct') }}</dd></div>
                                        <div><dt>Conversions</dt><dd>{{ fmt(pf.totals.conversions, 'num') }}</dd></div>
                                        <div><dt>Leads received</dt><dd>{{ fmt(pf.totals.ad_leads, 'int') }}</dd></div>
                                    </dl>
                                    <div v-if="pfChange(pf) !== null" class="am-muted am-small">Spend {{ signed(pfChange(pf)) }} vs previous {{ dayWord }}</div>
                                </template>
                                <p v-else class="am-muted am-small mb-0">No figures: the {{ pf.connected ? 'platform did not answer' : 'accounts need attention' }}.</p>
                                <div class="am-acard__acts">
                                    <RouterLink :to="{ name: 'ad-manager.platform', params: { provider: pf.key } }" class="btn portal-btn-ghost">View accounts</RouterLink>
                                </div>
                            </section>
                        </div>
                    </template>

                    <!-- Every account -->
                    <h2 class="am-h2">All ad accounts</h2>
                    <div class="am-box am-box--tbl am-tbl">
                        <table>
                            <thead>
                                <tr>
                                    <th>Account</th><th>Platform</th><th class="am-n">Spend</th><th class="am-n">Impressions</th><th class="am-n">Clicks</th><th class="am-n">CTR</th>
                                    <th class="am-n">Avg. CPC</th><th class="am-n">Conversions</th><th class="am-n">Leads received</th><th class="am-n">Spend change</th>
                                    <th><span class="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="a in data.accounts" :key="a.c.id">
                                    <td>
                                        <RouterLink :to="accountTo(a.c)"><strong>{{ a.c.name }}</strong></RouterLink>
                                        <div class="am-muted am-small">{{ a.c.external_account_id }}<template v-if="a.c.currency"> · {{ a.c.currency }}</template></div>
                                        <div v-if="a.error" class="am-muted am-small" role="alert">Did not answer: {{ limit(a.error, 120) }}</div>
                                    </td>
                                    <td class="text-nowrap"><ProviderLogo :provider="a.c.provider" size="sm" /> <span class="am-small">{{ a.c.short }}</span></td>
                                    <template v-if="a.totals">
                                        <td class="am-n">{{ fmt(a.totals.cost ?? 0, 'money', a.c.currency) }}</td>
                                        <td class="am-n">{{ fmt(a.totals.impressions ?? 0, 'int') }}</td>
                                        <td class="am-n">{{ fmt(a.totals.clicks ?? 0, 'int') }}</td>
                                        <td class="am-n">{{ fmt(a.totals.ctr, 'pct') }}</td>
                                        <td class="am-n">{{ a.totals.cpc !== undefined && a.totals.cpc !== null ? fmt(a.totals.cpc, 'money', a.c.currency) : '—' }}</td>
                                        <td class="am-n">{{ fmt(a.totals.conversions ?? 0, 'num') }}</td>
                                        <td class="am-n">{{ fmt(a.totals.ad_leads, 'int') }}</td>
                                        <td class="am-n">
                                            <span v-if="costChange(a.totals, a.previous) !== null" :class="changeTone(costChange(a.totals, a.previous))">{{ signed(costChange(a.totals, a.previous)) }}</span>
                                            <template v-else>—</template>
                                        </td>
                                    </template>
                                    <td v-else colspan="8" class="am-n am-muted">No figures for this period</td>
                                    <td><RouterLink :to="accountTo(a.c)" class="btn btn-sm portal-btn-ghost text-nowrap">Open dashboard</RouterLink></td>
                                </tr>
                            </tbody>
                            <tfoot v-if="data.totals && !data.mixed && data.accounts.length > 1">
                                <tr>
                                    <td colspan="2">Total</td>
                                    <td class="am-n">{{ spendText(data.totals) }}</td>
                                    <td class="am-n">{{ fmt(data.totals.impressions, 'int') }}</td>
                                    <td class="am-n">{{ fmt(data.totals.clicks, 'int') }}</td>
                                    <td class="am-n">{{ fmt(data.totals.ctr, 'pct') }}</td>
                                    <td class="am-n">{{ data.totals.cpc !== undefined && data.totals.cpc !== null ? fmt(data.totals.cpc, 'money', data.currency) : '—' }}</td>
                                    <td class="am-n">{{ fmt(data.totals.conversions, 'num') }}</td>
                                    <td class="am-n">{{ fmt(data.totals.ad_leads, 'int') }}</td>
                                    <td class="am-n">{{ costChange(data.totals, data.previous) !== null ? signed(costChange(data.totals, data.previous)) : '—' }}</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    <!-- Top campaigns across accounts -->
                    <template v-if="data.topCampaigns.length">
                        <h2 class="am-h2">Top campaigns across all accounts</h2>
                        <p class="am-muted am-small mt-n2">By {{ data.mixed ? 'impressions' : 'spend' }}, {{ String(data.p?.label || '').toLowerCase() }}.</p>
                        <div class="am-box am-box--tbl am-tbl">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Campaign</th><th>Account</th><th>Status</th><th class="am-n">Spend</th><th class="am-n">Impressions</th>
                                        <th class="am-n">Clicks</th><th class="am-n">CTR</th><th class="am-n">Conversions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="x in data.topCampaigns" :key="`${x.account.id}-${x.id}`">
                                        <td><RouterLink :to="campaignTo(x)"><strong>{{ x.name || x.id }}</strong></RouterLink></td>
                                        <td class="text-nowrap"><ProviderLogo :provider="x.account.provider" size="sm" /> <span class="am-small">{{ x.account.name }}</span></td>
                                        <td><span class="am-chip" :class="{ 'is-ok': x.active }">{{ x.status || (x.active ? 'Active' : 'Paused') }}</span></td>
                                        <td class="am-n">{{ fmt(x.cost ?? 0, 'money', x.account.currency) }}</td>
                                        <td class="am-n">{{ fmt(x.impressions ?? 0, 'int') }}</td>
                                        <td class="am-n">{{ fmt(x.clicks ?? 0, 'int') }}</td>
                                        <td class="am-n">{{ fmt(x.ctr, 'pct') }}</td>
                                        <td class="am-n">{{ fmt(x.conversions ?? 0, 'num') }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </template>
                </div>
            </template>
            <MsSignInDialog />
        </template>
    </div>
</template>

<script setup>
/**
 * CRM › Ads › Dashboard (LeadSnap's ads_dashboard.blade.php): every connected ad account together —
 * headline totals against the period before, one chart, one block per platform, every account, and the
 * top campaigns across accounts. Spend only adds up when the accounts share a currency; otherwise it is
 * shown per currency (GET /ad-manager/dashboard).
 */
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import http, { errorMessage } from '../../api/http';
import PlanLockedCard from '../../components/PlanLockedCard.vue';
import { planLocked } from '../../utils/planLocked';
import { catalog, change, fmt, loadCatalog, periodQuery, provider } from './ads';
import { useAdsConnect } from './useAdsConnect';
import ProviderLogo from './components/ProviderLogo.vue';
import PeriodBar from './components/PeriodBar.vue';
import MetricChart from './components/MetricChart.vue';
import MsSignInDialog from './components/MsSignInDialog.vue';
import { ago, plural, useFlashQuery } from './components/entry/entry';

const route = useRoute();
const { connect, state: connecting } = useAdsConnect();
useFlashQuery();

const data = ref(null);
const loadError = ref('');
const locked = ref(null);
const loading = ref(false);
const chartKey = ref(0);

/* Headline tiles: which totals, in this order; labels come from the catalog unless the dashboard names them. */
const KPIS = ['cost', 'impressions', 'clicks', 'conversions', 'leads', 'ad_leads', 'ctr', 'cpc', 'cpm', 'cost_per_conv'];
const NAMES = { cost: 'Total spend', impressions: 'Total impressions', clicks: 'Total clicks', leads: 'Platform leads', ad_leads: 'Leads received' };
const LOWER_IS_BETTER = ['cpc', 'cpm', 'cost_per_conv'];

const days = computed(() => Number(data.value?.p?.days) || 30);
const dayWord = computed(() => `${days.value} ${days.value === 1 ? 'day' : 'days'}`);
const kpiLabel = (k) => NAMES[k] || catalog.data?.metrics?.[k]?.[0] || k;
const kpiFormat = (k) => (k === 'ad_leads' ? 'int' : catalog.data?.metrics?.[k]?.[1] || 'num');

const kpiKeys = computed(() => {
    const t = data.value?.totals || {};
    const prev = data.value?.previous || {};
    return KPIS.filter((k) => (k === 'cost' || k in t) && !(k === 'leads' && !Number(t.leads) && !Number(prev.leads)));
});

const num = (v) => (v === null || v === undefined || v === '' || Number.isNaN(Number(v)) ? null : Number(v));
const changeOf = (now, before, k) => (before ? change(num(now?.[k]), num(before?.[k])) : null);
const kpiChange = (k) => (k === 'cost' && data.value.mixed ? null : changeOf(data.value.totals, data.value.previous, k));
function kpiTone(k) {
    const ch = kpiChange(k);
    if (ch === null || Math.abs(ch) < 0.05) return '';
    return (ch > 0) !== LOWER_IS_BETTER.includes(k) ? 'is-up' : 'is-down';
}
const prevText = (k) => (k === 'cost' ? spendText(data.value.previous) : fmt(data.value.previous?.[k], kpiFormat(k), data.value.currency));
const signed = (ch) => `${ch >= 0 ? '+' : '−'}${Math.abs(ch).toFixed(1)}%`;
const changeTone = (ch) => (Math.abs(ch) < 0.05 ? '' : ch > 0 ? 'am-up' : 'am-down');
const costChange = (t, prev) => changeOf(t, prev, 'cost');
const limit = (s, n) => (s && s.length > n ? `${s.slice(0, n - 1)}…` : s);

/** Spend as one figure, or one per currency when the accounts bill in different ones. */
function spendText(t) {
    if (!t) return '—';
    const per = Object.entries(t.spend || {});
    if (per.length <= 1) return fmt(t.cost ?? 0, 'money', per[0]?.[0] || null);
    return per.map(([cur, v]) => fmt(v, 'money', cur || null)).join(' · ');
}
/** Several currencies: one row each, biggest first; a currency with nothing spent is left out (unless all are zero). */
function spendRows(t) {
    const rows = Object.entries(t?.spend || {}).sort((a, b) => Number(b[1]) - Number(a[1]));
    const nonZero = rows.filter(([, v]) => Number(v) !== 0);
    return (nonZero.length ? nonZero : rows).map(([cur, v]) => ({ amount: fmt(v, 'money', cur || null), cur: cur !== '' ? cur : 'Currency not set' }));
}
const pfChange = (pf) => (Object.keys(pf.totals?.spend || {}).length === 1 ? costChange(pf.totals, pf.previous) : null);

const accountTo = (c) => ({ name: 'ad-manager.account', params: { id: c.id }, query: periodQuery(route.query) });
const campaignTo = (x) => ({ name: 'ad-manager.campaign', params: { id: x.account.id, campaign: x.id }, query: periodQuery(route.query) });

function load(refresh = false) {
    loadError.value = '';
    loading.value = true;
    return Promise.all([
        loadCatalog().catch(() => null),
        http.get('/ad-manager/dashboard', { params: { ...periodQuery(route.query), refresh: refresh ? 1 : undefined } }),
    ])
        .then(([, res]) => {
            data.value = res.data;
            chartKey.value += 1;   // the chart picks its metrics and grouping when it is made
        })
        .catch((e) => {
            locked.value = planLocked(e);
            loadError.value = errorMessage(e);
        })
        .finally(() => { loading.value = false; });
}

onMounted(() => load());
watch(() => [route.query.range, route.query.from, route.query.to], () => load());
</script>
