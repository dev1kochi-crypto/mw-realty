<template>
    <!-- Super Admin: how much Ads is used, by whom and on which platforms (it connects no ad accounts itself) -->
    <div v-if="isAdmin" class="am-ep"><AdsUsage /></div>
    <div v-else class="am-ep">
        <PlanLockedCard v-if="locked" title="Ads dashboard" heading="Unlock the Ads manager" icon="fas fa-rectangle-ad" feature="Ads" plural :locked="locked"
                        description="See every Google Ads, Facebook and Microsoft Advertising account together: spend, clicks, conversions and the leads they bring in." />
        <div v-else class="dl am-x">
            <div class="am-x-head">
                <div>
                    <div class="portal-section-title mb-0">Ads dashboard</div>
                    <p class="am-x-head-sub">
                        <template v-if="data && data.accounts.length">
                            All your connected ad accounts together: {{ plural(data.accounts.length, 'account') }}<template v-if="data.currency"> · amounts in {{ data.currency }}</template><template v-if="data.fetchedAt"> · updated {{ ago(data.fetchedAt) }}</template>.
                        </template>
                        <template v-else>Every Google Ads, Facebook and Microsoft Advertising account together: spend, clicks, conversions and the leads they bring in.</template>
                    </p>
                </div>
                <div class="am-x-head-acts">
                    <button v-if="data?.accounts.length" type="button" class="am-x-hbtn is-icon" :disabled="loading" title="Refresh: read every account from its platform again" aria-label="Refresh" @click="load(true)">
                        <i class="fas fa-rotate" :class="{ 'fa-spin': loading }" aria-hidden="true"></i>
                    </button>
                    <CrmDropdown v-if="data?.currencies?.length" button-class="am-x-hbtn am-x-curpick" title="Show amounts in" aria-label="Show amounts in">
                        <template #toggle><i class="fas fa-coins" aria-hidden="true"></i>{{ data.display }}<i class="fas fa-chevron-down am-x-curpick-caret" aria-hidden="true"></i></template>
                        <li class="dropdown-header">Show amounts in</li>
                        <li v-for="c in data.currencies" :key="c.code">
                            <button type="button" class="dropdown-item am-x-curitem" :class="{ active: c.code === data.display }" @click="setCurrency(c.code)">
                                <strong>{{ c.code }}</strong><span>{{ c.name }}</span>
                            </button>
                        </li>
                    </CrmDropdown>
                    <RouterLink :to="{ name: 'ad-manager.accounts' }" class="am-x-hbtn"><i class="fas fa-plug" aria-hidden="true"></i>Ad accounts</RouterLink>
                    <RouterLink v-if="data?.accounts.length" :to="{ name: 'ad-manager.new' }" class="am-x-hbtn is-main"><i class="fas fa-plus" aria-hidden="true"></i>New campaign</RouterLink>
                </div>
            </div>

            <div v-if="data?.attention.length" class="am-x-alert" role="status">
                <span class="am-x-alert-ic"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i></span>
                <div>
                    <strong>{{ data.attention.length }} {{ data.attention.length === 1 ? 'account needs' : 'accounts need' }} attention and {{ data.attention.length === 1 ? 'is' : 'are' }} not counted here:</strong>
                    <template v-for="(c, i) in data.attention" :key="c.id">
                        <RouterLink :to="{ name: 'ad-manager.platform', params: { provider: c.provider } }">{{ c.name || c.short }}</RouterLink>
                        ({{ c.state_label.toLowerCase() }})<template v-if="i < data.attention.length - 1">, </template>
                    </template>
                </div>
            </div>

            <div v-if="!data" class="text-center py-5">
                <span v-if="!loadError" class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></span>
                <div v-else class="text-muted">{{ loadError }} <button type="button" class="btn btn-link" @click="load()">Try again</button></div>
            </div>

            <template v-else>
                <!-- ============ Nothing connected yet ============ -->
                <template v-if="!data.accounts.length">
                    <div class="dl-panel am-x-empty dl-anim">
                        <span class="am-x-empty-ic"><i class="fas fa-bullhorn" aria-hidden="true"></i></span>
                        <h2 class="dl-title serif">No ad account connected yet</h2>
                        <p class="dl-sub">Connect a Google Ads, Facebook or Microsoft Advertising account. Its spend, impressions and clicks then add up here.</p>
                        <div v-if="connecting.error" class="alert alert-danger small mt-3 mb-0" role="alert">{{ connecting.error }}</div>
                    </div>
                    <div class="row mt-1">
                        <div v-for="(p, i) in catalog.data?.providers || []" :key="p.key" class="col-md-4">
                            <section class="am-x-pcard dl-anim" :class="`is-${p.key}`" :style="{ '--pc': provider(p.key).color, '--pbg': provider(p.key).bg, '--pfg': provider(p.key).fg, animationDelay: `${i * 70}ms` }">
                                <div class="am-x-pcard-band">
                                    <span class="am-x-pcard-logo"><BrandMark :provider="p.key" /></span>
                                    <div class="min-w-0"><h3 class="am-x-pcard-name">{{ p.label }}</h3><span class="am-x-pcard-short">{{ p.short }}</span></div>
                                </div>
                                <div class="am-x-pcard-body"><p class="am-x-pcard-empty">{{ CONNECT_TEXT[p.key] }}</p></div>
                                <div class="am-x-pcard-foot">
                                    <button v-if="p.configured" type="button" class="btn am-x-btn" :disabled="connecting.busy" @click="connect(p.key)"><i class="fas fa-plus me-1" aria-hidden="true"></i>Connect account</button>
                                    <span v-else class="am-x-pill is-bad">Not set up on this server yet</span>
                                </div>
                            </section>
                        </div>
                    </div>
                </template>

                <div v-else :class="{ 'am-dim': loading }">
                    <PeriodBar :period="data.p" :loading="loading" :refreshable="false" />
                    <p v-if="data.mixed" class="am-x-hint"><i class="fas fa-coins me-1" aria-hidden="true"></i>Your accounts bill in different currencies, so spend is shown per currency and cost ratios are left out of the totals.</p>

                    <template v-if="data.totals">
                        <!-- ============ Headline totals ============ -->
                        <div class="am-x-kpis" aria-label="Totals across all accounts">
                            <div v-for="(k, i) in kpiKeys" :key="k" class="dl-stat dl-anim" :class="[KPI_LOOK[k]?.[1] || 'g-grey', { 'am-x-wide': k === 'cost' && data.mixed, 'am-x-has-spark': SPARK.includes(k) }]"
                                 :style="{ animationDelay: `${i * 40}ms` }">
                                <div class="dl-stat-top">
                                    <span class="dl-stat-ic"><i class="fas" :class="KPI_LOOK[k]?.[0] || 'fa-chart-simple'"></i></span>
                                    <span v-if="kpiChange(k) !== null" class="dl-delta" :class="deltaClass(k)" :title="`Previous ${dayWord}: ${prevText(k)}`">{{ signed(kpiChange(k)) }}</span>
                                </div>
                                <ul v-if="k === 'cost' && data.mixed" class="am-cur am-x-cur">
                                    <li v-for="row in spendRows(data.totals)" :key="row.cur"><span class="am-cur__v num">{{ row.amount }}</span><span class="am-cur__c">{{ row.cur }}</span></li>
                                </ul>
                                <div v-else class="dl-stat-value num">{{ k === 'cost' ? spendText(data.totals) : fmt(data.totals[k], kpiFormat(k), data.currency) }}</div>
                                <div class="dl-stat-label">{{ kpiLabel(k) }}</div>
                                <div class="dl-stat-note">{{ data.previous ? `Previous ${dayWord}: ${prevText(k)}` : 'No earlier data to compare' }}</div>
                                <div v-if="SPARK.includes(k) && sparkReady" class="dl-stat-spark"><ChartCanvas :config="spark(k)" /></div>
                            </div>
                        </div>
                        <p class="am-x-hint">Leads received: lead-form leads that reached the CRM from all accounts in this period. Platform leads: leads as Meta reports them.
                            Cost per lead: spend ÷ leads received. Won deals: those leads that are now in a won (closed, not lost) stage.</p>

                        <!-- ============ Combined chart ============ -->
                        <div class="dl-panel am-x-chart mt-3 dl-anim">
                            <div class="dl-head">
                                <div><h6 class="dl-title serif">Performance across all accounts</h6><p class="dl-sub">Pick up to two metrics; group by day, week or month.</p></div>
                            </div>
                            <MetricChart :key="chartKey" :series="data.series" :totals="data.totals" :previous="data.previous" provider="all" :metrics="data.chartMetrics"
                                         :currency="data.currency" title="Performance across all accounts" />
                        </div>

                        <!-- ============ By platform ============ -->
                        <div class="row mt-1">
                            <div v-for="(pf, i) in data.platforms" :key="pf.key" class="col-md-6 col-xl-4">
                                <section class="am-x-pcard dl-anim" :class="`is-${pf.key}`" :style="{ '--pc': provider(pf.key).color, '--pbg': provider(pf.key).bg, '--pfg': provider(pf.key).fg, animationDelay: `${i * 70}ms` }">
                                    <div class="am-x-pcard-band">
                                        <span class="am-x-pcard-logo"><BrandMark :provider="pf.key" /></span>
                                        <div class="min-w-0">
                                            <h3 class="am-x-pcard-name">{{ pf.label }}</h3>
                                            <span class="am-x-pcard-short">{{ plural(pf.connected, 'account') }}<template v-if="pf.attention"> · {{ pf.attention }} {{ pf.attention === 1 ? 'needs' : 'need' }} attention</template></span>
                                        </div>
                                        <span v-if="pfChange(pf) !== null" class="dl-delta" :class="pfChange(pf) > 0 ? 'up' : pfChange(pf) < 0 ? 'down' : 'flat'" :title="`Spend vs previous ${dayWord}`">{{ signed(pfChange(pf)) }}</span>
                                    </div>
                                    <div class="am-x-pcard-body">
                                        <div v-if="pf.totals" class="am-x-pcard-stats am-x-pcard-stats--6">
                                            <div><span class="num">{{ spendText(pf.totals) }}</span><small>Spend</small></div>
                                            <div><span class="num">{{ fmt(pf.totals.impressions, 'int') }}</span><small>Impressions</small></div>
                                            <div><span class="num">{{ fmt(pf.totals.clicks, 'int') }}</span><small>Clicks</small></div>
                                            <div><span class="num">{{ fmt(pf.totals.ctr, 'pct') }}</span><small>CTR</small></div>
                                            <div><span class="num">{{ fmt(pf.totals.conversions, 'num') }}</span><small>Conversions</small></div>
                                            <div><span class="num">{{ fmt(pf.totals.ad_leads, 'int') }}</span><small>Leads received</small></div>
                                        </div>
                                        <p v-else class="am-x-pcard-empty">No figures: the {{ pf.connected ? 'platform did not answer' : 'accounts need attention' }}.</p>
                                    </div>
                                    <div class="am-x-pcard-foot">
                                        <RouterLink :to="{ name: 'ad-manager.platform', params: { provider: pf.key } }" class="dl-link ms-auto">View accounts <i class="fas fa-arrow-right"></i></RouterLink>
                                    </div>
                                </section>
                            </div>
                        </div>
                    </template>

                    <!-- ============ Every account ============ -->
                    <div class="dl-panel mt-3 dl-anim">
                        <div class="dl-head">
                            <div><h6 class="dl-title serif">All ad accounts</h6><p class="dl-sub">{{ plural(data.accounts.length, 'account') }} · {{ String(data.p?.label || '').toLowerCase() }}</p></div>
                            <RouterLink :to="{ name: 'ad-manager.accounts' }" class="dl-link">Manage <i class="fas fa-arrow-right"></i></RouterLink>
                        </div>
                        <div class="am-x-tbl">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Account</th><th class="am-n">Spend</th><th class="am-n">Impressions</th><th class="am-n">Clicks</th><th class="am-n">CTR</th>
                                        <th class="am-n">Avg. CPC</th><th class="am-n">Conversions</th><th class="am-n">Leads received</th><th class="am-n" title="Spend ÷ leads received">CPL</th><th class="am-n">Won</th><th class="am-n">Spend change</th>
                                        <th><span class="visually-hidden">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="a in data.accounts" :key="a.c.id">
                                        <td>
                                            <div class="am-x-acct">
                                                <span class="am-x-acct-logo"><BrandMark :provider="a.c.provider" /></span>
                                                <div class="min-w-0">
                                                    <RouterLink :to="accountTo(a.c)" class="am-x-acct-name">{{ a.c.name }}</RouterLink>
                                                    <div class="am-x-acct-sub">{{ a.c.short }} · {{ a.c.external_account_id }}<template v-if="a.c.currency && a.c.currency !== a.cur"> · billed in {{ a.c.currency }}</template></div>
                                                    <div v-if="a.error" class="am-x-acct-err" role="alert">Did not answer: {{ limit(a.error, 120) }}</div>
                                                </div>
                                            </div>
                                        </td>
                                        <template v-if="a.totals">
                                            <td class="am-n"><strong>{{ fmt(a.totals.cost ?? 0, 'money', a.cur) }}</strong></td>
                                            <td class="am-n">{{ fmt(a.totals.impressions ?? 0, 'int') }}</td>
                                            <td class="am-n">{{ fmt(a.totals.clicks ?? 0, 'int') }}</td>
                                            <td class="am-n">{{ fmt(a.totals.ctr, 'pct') }}</td>
                                            <td class="am-n">{{ a.totals.cpc !== undefined && a.totals.cpc !== null ? fmt(a.totals.cpc, 'money', a.cur) : '—' }}</td>
                                            <td class="am-n">{{ fmt(a.totals.conversions ?? 0, 'num') }}</td>
                                            <td class="am-n">{{ fmt(a.totals.ad_leads, 'int') }}</td>
                                            <td class="am-n">{{ fmt(a.totals.cpl, 'money', a.cur) }}</td>
                                            <td class="am-n">{{ fmt(a.totals.won ?? 0, 'int') }}</td>
                                            <td class="am-n">
                                                <span v-if="costChange(a.totals, a.previous) !== null" class="dl-delta" :class="deltaDir(costChange(a.totals, a.previous))">{{ signed(costChange(a.totals, a.previous)) }}</span>
                                                <template v-else>—</template>
                                            </td>
                                        </template>
                                        <td v-else colspan="10" class="am-n text-muted">No figures for this period</td>
                                        <td class="text-end"><RouterLink :to="accountTo(a.c)" class="dl-link">Open <i class="fas fa-arrow-right"></i></RouterLink></td>
                                    </tr>
                                </tbody>
                                <tfoot v-if="data.totals && !data.mixed && data.accounts.length > 1">
                                    <tr>
                                        <td>Total</td>
                                        <td class="am-n">{{ spendText(data.totals) }}</td>
                                        <td class="am-n">{{ fmt(data.totals.impressions, 'int') }}</td>
                                        <td class="am-n">{{ fmt(data.totals.clicks, 'int') }}</td>
                                        <td class="am-n">{{ fmt(data.totals.ctr, 'pct') }}</td>
                                        <td class="am-n">{{ data.totals.cpc !== undefined && data.totals.cpc !== null ? fmt(data.totals.cpc, 'money', data.currency) : '—' }}</td>
                                        <td class="am-n">{{ fmt(data.totals.conversions, 'num') }}</td>
                                        <td class="am-n">{{ fmt(data.totals.ad_leads, 'int') }}</td>
                                        <td class="am-n">{{ fmt(data.totals.cpl, 'money', data.currency) }}</td>
                                        <td class="am-n">{{ fmt(data.totals.won ?? 0, 'int') }}</td>
                                        <td class="am-n">{{ costChange(data.totals, data.previous) !== null ? signed(costChange(data.totals, data.previous)) : '—' }}</td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>

                    <!-- ============ Top campaigns across accounts ============ -->
                    <div v-if="data.topCampaigns.length" class="dl-panel mt-3 dl-anim">
                        <div class="dl-head">
                            <div><h6 class="dl-title serif">Top campaigns across all accounts</h6><p class="dl-sub">By {{ data.mixed ? 'impressions' : 'spend' }}, {{ String(data.p?.label || '').toLowerCase() }}.</p></div>
                        </div>
                        <div class="am-x-tbl">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Campaign</th><th>Status</th><th class="am-n">Spend</th><th class="am-n">Impressions</th>
                                        <th class="am-n">Clicks</th><th class="am-n">CTR</th><th class="am-n">Conversions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="(x, i) in data.topCampaigns" :key="`${x.account.id}-${x.id}`">
                                        <td>
                                            <div class="am-x-acct">
                                                <span class="am-x-rank">{{ i + 1 }}</span>
                                                <div class="min-w-0">
                                                    <RouterLink :to="campaignTo(x)" class="am-x-acct-name">{{ x.name || x.id }}</RouterLink>
                                                    <div class="am-x-acct-sub"><span class="am-x-mini"><BrandMark :provider="x.account.provider" /></span>{{ x.account.name }}</div>
                                                </div>
                                            </div>
                                        </td>
                                        <td><span class="am-x-pill" :class="x.active ? 'is-ok' : 'is-off'">{{ x.status || (x.active ? 'Active' : 'Paused') }}</span></td>
                                        <td class="am-n">
                                            <strong>{{ fmt(x.cost ?? 0, 'money', x.cur) }}</strong>
                                            <div class="am-x-share"><span :style="{ width: `${share(x)}%` }"></span></div>
                                        </td>
                                        <td class="am-n">{{ fmt(x.impressions ?? 0, 'int') }}</td>
                                        <td class="am-n">{{ fmt(x.clicks ?? 0, 'int') }}</td>
                                        <td class="am-n">{{ fmt(x.ctr, 'pct') }}</td>
                                        <td class="am-n">{{ fmt(x.conversions ?? 0, 'num') }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </template>
            <MsSignInDialog />
        </div>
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
import ChartCanvas from '../../components/ChartCanvas.vue';
import { planLocked } from '../../utils/planLocked';
import { catalog, change, fmt, loadCatalog, periodQuery, provider } from './ads';
import { useAdsConnect } from './useAdsConnect';
import ProviderLogo from './components/ProviderLogo.vue';
import BrandMark from './components/BrandMark.vue';
import PeriodBar from './components/PeriodBar.vue';
import MetricChart from './components/MetricChart.vue';
import MsSignInDialog from './components/MsSignInDialog.vue';
import { ago, plural, useFlashQuery } from './components/entry/entry';
import AdsUsage from './AdsUsage.vue';
import CrmDropdown from '../../components/CrmDropdown.vue';
import { useSession } from '../../composables/useSession';

const route = useRoute();
const { connect, state: connecting } = useAdsConnect();
useFlashQuery();

const data = ref(null);
const loadError = ref('');
const locked = ref(null);
const loading = ref(false);
const chartKey = ref(0);

/* Headline tiles: which totals, in this order; labels come from the catalog unless the dashboard names them. */
const KPIS = ['cost', 'impressions', 'clicks', 'conversions', 'leads', 'ad_leads', 'cpl', 'won', 'ctr', 'cpc', 'cpm', 'cost_per_conv'];
const NAMES = { cost: 'Total spend', impressions: 'Total impressions', clicks: 'Total clicks', leads: 'Platform leads', ad_leads: 'Leads received', cpl: 'Cost per lead', won: 'Won deals' };
const LOWER_IS_BETTER = ['cpc', 'cpm', 'cost_per_conv', 'cpl'];

/* Look of each headline card: [icon, colour] (the CRM Dashboard's g-* gradients), and which carry a sparkline. */
const KPI_LOOK = {
    cost: ['fa-wallet', 'g-red'], impressions: ['fa-eye', 'g-navy'], clicks: ['fa-arrow-pointer', 'g-teal'], conversions: ['fa-bullseye', 'g-green'],
    leads: ['fa-id-card', 'g-violet'], ad_leads: ['fa-address-book', 'g-red'], ctr: ['fa-percent', 'g-amber'], cpc: ['fa-hand-pointer', 'g-navy'],
    cpm: ['fa-chart-simple', 'g-teal'], cost_per_conv: ['fa-tags', 'g-violet'], cpl: ['fa-coins', 'g-amber'], won: ['fa-trophy', 'g-green'],
};
const SPARK = ['cost', 'impressions', 'clicks', 'conversions'];
const SPARK_COLOR = { cost: '#ca2844', impressions: '#1b3358', clicks: '#16706b', conversions: '#22704a' };
const CONNECT_TEXT = {
    meta: 'Facebook campaigns, ad sets, ads and lead forms.',
    google: 'Search, Performance Max and the other Google campaigns, with lead forms.',
    microsoft: 'Bing search campaigns, ad groups, keywords and ads.',
};

const days = computed(() => Number(data.value?.p?.days) || 30);
const dayWord = computed(() => `${days.value} ${days.value === 1 ? 'day' : 'days'}`);
const kpiLabel = (k) => NAMES[k] || catalog.data?.metrics?.[k]?.[0] || k;
const kpiFormat = (k) => ({ ad_leads: 'int', won: 'int', cpl: 'money' }[k] || catalog.data?.metrics?.[k]?.[1] || 'num');

const kpiKeys = computed(() => {
    const t = data.value?.totals || {};
    const prev = data.value?.previous || {};
    return KPIS.filter((k) => (k === 'cost' || k in t) && !(k === 'leads' && !Number(t.leads) && !Number(prev.leads)));
});

const num = (v) => (v === null || v === undefined || v === '' || Number.isNaN(Number(v)) ? null : Number(v));
const changeOf = (now, before, k) => (before ? change(num(now?.[k]), num(before?.[k])) : null);
const kpiChange = (k) => (k === 'cost' && data.value.mixed ? null : changeOf(data.value.totals, data.value.previous, k));
const prevText = (k) => (k === 'cost' ? spendText(data.value.previous) : fmt(data.value.previous?.[k], kpiFormat(k), data.value.currency));
const signed = (ch) => `${ch >= 0 ? '+' : '−'}${Math.abs(ch).toFixed(1)}%`;
const deltaDir = (ch) => (Math.abs(ch) < 0.05 ? 'flat' : ch > 0 ? 'up' : 'down');
function deltaClass(k) {
    const ch = kpiChange(k);
    if (ch === null || Math.abs(ch) < 0.05) return 'flat';
    return (ch > 0) !== LOWER_IS_BETTER.includes(k) ? 'up' : 'down';
}
const costChange = (t, prev) => changeOf(t, prev, 'cost');
const limit = (s, n) => (s && s.length > n ? `${s.slice(0, n - 1)}…` : s);

/** Spend as one figure, or one per currency when the accounts bill in different ones. */
function spendText(t) {
    if (!t) return '—';
    const per = Object.entries(t.spend || {});
    if (per.length <= 1) return fmt(t.cost ?? 0, 'money', per[0]?.[0] || null);
    return spendRows(t).map((r) => r.amount).join(' · ');   // nothing-spent currencies left out
}
/** Several currencies: one row each, biggest first; a currency with nothing spent is left out (unless all are zero). */
function spendRows(t) {
    const rows = Object.entries(t?.spend || {}).sort((a, b) => Number(b[1]) - Number(a[1]));
    const nonZero = rows.filter(([, v]) => Number(v) !== 0);
    return (nonZero.length ? nonZero : rows).map(([cur, v]) => ({ amount: fmt(v, 'money', cur || null), cur: cur !== '' ? cur : 'Currency not set' }));
}
/* Top campaigns: each one's share of the biggest, as a thin bar under its spend. */
function share(x) {
    const key = data.value.mixed ? 'impressions' : 'cost';
    const max = Math.max(1e-9, ...data.value.topCampaigns.map((c) => Number(c[key]) || 0));
    return Math.round(((Number(x[key]) || 0) / max) * 100);
}

/* Sparkline of a metric over the period, under its headline card. */
const sparkReady = computed(() => Object.keys(data.value?.series || {}).length > 1);
function spark(k) {
    const dates = Object.keys(data.value.series).sort();
    const values = dates.map((d) => Number(data.value.series[d]?.[k] || 0));
    const color = SPARK_COLOR[k] || '#1b3358';
    return (canvas) => {
        const g = canvas.getContext('2d').createLinearGradient(0, 0, 0, 32);
        g.addColorStop(0, `${color}40`);
        g.addColorStop(1, `${color}00`);
        return {
            type: 'line',
            data: { labels: dates, datasets: [{ data: values, borderColor: color, backgroundColor: g, fill: true, borderWidth: 1.6, tension: 0.4, pointRadius: 0 }] },
            options: { responsive: true, maintainAspectRatio: false, animation: false, plugins: { legend: { display: false }, tooltip: { enabled: false } },
                scales: { x: { display: false }, y: { display: false, beginAtZero: true } } },
        };
    };
}

const pfChange = (pf) => (Object.keys(pf.totals?.spend || {}).length === 1 ? costChange(pf.totals, pf.previous) : null);

const accountTo = (c) => ({ name: 'ad-manager.account', params: { id: c.id }, query: periodQuery(route.query) });
const campaignTo = (x) => ({ name: 'ad-manager.campaign', params: { id: x.account.id, campaign: x.id }, query: periodQuery(route.query) });

const { user } = useSession();

/** The currency every amount is shown in (converted with General Settings › Currencies rates); AED unless changed, kept per browser. */
const CUR_KEY = 'crm.ads.currency';
const display = ref(localStorage.getItem(CUR_KEY) || 'AED');
function setCurrency(code) {
    if (code === display.value) return;
    display.value = code;
    localStorage.setItem(CUR_KEY, code);
    load();
}
const isAdmin = computed(() => !!user.value?.is_super_admin);

function load(refresh = false) {
    if (isAdmin.value) return Promise.resolve();   // Super Admin sees AdsUsage instead
    loadError.value = '';
    loading.value = true;
    return Promise.all([
        loadCatalog().catch(() => null),
        http.get('/ad-manager/dashboard', { params: { ...periodQuery(route.query), currency: display.value, refresh: refresh ? 1 : undefined } }),
    ])
        .then(([, res]) => {
            data.value = res.data;
            if (res.data.display) display.value = res.data.display;   // the server falls back to AED for an unknown code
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
