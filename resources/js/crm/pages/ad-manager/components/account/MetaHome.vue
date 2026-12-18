<template>
    <div class="am-acc-home">
        <section class="portal-card am-acc-strip">
            <div><strong>{{ account.name }}</strong>
                <span v-if="!home.trends?.error" class="small text-muted ms-2">{{ trends.length }} active {{ trends.length === 1 ? 'campaign' : 'campaigns' }}</span></div>
            <span class="small text-muted">Amount spent in the last 7 days: <strong class="text-body">{{ money(now?.cost) }}</strong></span>
        </section>

        <div class="am-grid2">
            <!-- Opportunity score & recommendations -->
            <section class="portal-card am-card">
                <div class="am-card__head">
                    <div><h3 class="am-card__title">Opportunity score</h3><p class="am-card__sub">Meta's recommendations to improve your campaigns' performance</p></div>
                    <a v-if="account.manage_url" :href="account.manage_url" target="_blank" rel="noopener" class="am-acc-viewall">Open in Ads Manager</a>
                </div>
                <p v-if="home.recommendations?.error" class="text-muted small mb-0" role="alert">Not available: {{ home.recommendations.error }}</p>
                <template v-else>
                    <div class="am-acc-score">
                        <span class="am-acc-ring" :style="{ '--p': recs.score ?? 0 }" aria-hidden="true"><b>{{ recs.score ?? '—' }}</b></span>
                        <p class="small text-muted mb-0">
                            {{ recs.score !== null && recs.score !== undefined ? 'Out of 100. Applying the recommendations below raises it.' : 'Meta has no score for this account yet.' }}
                            <template v-if="items.length"> {{ items.length }} {{ items.length === 1 ? 'recommendation' : 'recommendations' }} available ({{ points }} points).</template>
                        </p>
                    </div>
                    <MetaRec v-for="(i, n) in items.slice(0, 3)" :key="n" :item="i" />
                    <p v-if="!items.length" class="small text-muted mb-0">No recommendations right now.</p>
                    <details v-if="items.length > 3" class="am-acc-more">
                        <summary>Show more recommendations ({{ items.length - 3 }})</summary>
                        <MetaRec v-for="(i, n) in items.slice(3)" :key="n" :item="i" />
                    </details>
                </template>
            </section>

            <!-- Latest results -->
            <section class="portal-card am-card">
                <div class="am-card__head"><div><h3 class="am-card__title">Latest results</h3><p class="am-card__sub">Last 7 days, against the 7 days before</p></div></div>
                <p v-if="!now" class="text-muted small mb-0">Not available.</p>
                <div v-else class="am-acc-latest">
                    <div v-for="t in tiles" :key="t.label">
                        <span class="am-acc-latest__l">{{ t.label }}</span>
                        <span class="am-acc-latest__v">{{ fmt(t.value, t.format, account.currency) }}</span>
                        <span v-if="t.change !== null" class="am-acc-delta" :class="t.tone" :title="`Previous 7 days: ${fmt(t.was, t.format, account.currency)}`">{{ pct(t.change) }}</span>
                    </div>
                </div>
            </section>
        </div>

        <!-- Campaign trends -->
        <section class="portal-card am-card mt-3">
            <div class="am-card__head">
                <div><h3 class="am-card__title">Campaign trends</h3><p class="am-card__sub">Active campaigns, last 7 days</p></div>
                <RouterLink :to="{ name: 'ad-manager.new', query: { account: account.id } }" class="btn btn-sm btn-primary"><i class="fas fa-plus me-1" aria-hidden="true"></i>Create</RouterLink>
            </div>
            <p v-if="home.trends?.error" class="text-muted small mb-0" role="alert">Not available: {{ home.trends.error }}</p>
            <p v-else-if="!trends.length" class="text-muted small mb-0">No active campaigns.</p>
            <div v-else class="am-acc-trends" role="list">
                <div v-for="t in trends" :key="t.id" class="am-acc-trend" role="listitem">
                    <MetaThumbs :thumbs="t.thumbs" />
                    <div class="am-acc-trend__name">
                        <RouterLink :to="{ name: 'ad-manager.campaign', params: { id: account.id, campaign: t.id }, query: { range: '7' } }" :title="t.name">{{ t.name }}</RouterLink>
                        <span class="am-acc-chip is-ok">{{ t.status }}</span>
                    </div>
                    <div class="am-acc-trend__m">
                        <span class="small text-muted">{{ t.result_label }}</span>
                        <span class="fw-bold">{{ fmt(t.results, 'num') }}</span>
                        <span v-if="t.change !== null && t.change !== undefined" class="am-acc-delta" :class="Math.abs(t.change) < 0.5 ? '' : (t.change > 0 ? 'is-up' : 'is-down')"
                              :title="`Previous 7 days: ${fmt(t.before, 'num')}`">{{ pct(t.change) }}</span>
                    </div>
                    <div v-if="t.results > 0" class="am-acc-spark" :aria-label="`${t.result_label} by day`">
                        <i v-for="(v, d) in t.days" :key="d" :class="{ 'is-on': v > 0 }" :style="{ height: `${Math.max(4, Math.round((v / sparkMax(t)) * 100))}%` }"
                           :title="`${dayLabel(d)}: ${fmt(v, 'num')}`"></i>
                    </div>
                    <p v-else class="small text-muted mb-0">This campaign has no results for the last 7 days.</p>
                </div>
            </div>
        </section>

        <div class="am-grid2">
            <!-- Ad creative insights -->
            <section class="portal-card am-card">
                <div class="am-card__head"><div><h3 class="am-card__title">Ad creative insights</h3><p class="am-card__sub">How ads compare in your top 3 campaigns · Last 14 days</p></div></div>
                <p v-if="home.creative?.error" class="text-muted small mb-0" role="alert">Not available: {{ home.creative.error }}</p>
                <p v-else-if="!(home.creative?.data || []).length" class="text-muted small mb-0">No spend in the last 14 days.</p>
                <div v-else class="am-acc-tbl">
                    <table>
                        <thead><tr><th>Campaign</th><th class="text-end">Spend</th><th class="text-end">Frequency</th><th>Creative insights</th></tr></thead>
                        <tbody>
                            <tr v-for="x in home.creative.data" :key="x.id">
                                <td>
                                    <div class="am-acc-camp">
                                        <MetaThumbs :thumbs="x.thumbs" />
                                        <div class="min-w-0">
                                            <RouterLink :to="{ name: 'ad-manager.campaign', params: { id: account.id, campaign: x.id } }" :title="x.name">{{ x.name }}</RouterLink>
                                            <div class="small text-muted">{{ x.objective }} · {{ x.ads }} {{ x.ads === 1 ? 'ad' : 'ads' }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td class="text-end">{{ money(x.cost) }}</td>
                                <td class="text-end"><span v-if="x.frequency" class="am-acc-chip is-ok">{{ Number(x.frequency).toFixed(1) }}</span><template v-else>—</template></td>
                                <td class="small">{{ x.insight }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Setup tasks -->
            <section class="portal-card am-card">
                <div class="am-card__head">
                    <div>
                        <h3 class="am-card__title">{{ open ? `${open} ${open === 1 ? 'task' : 'tasks'} to complete` : 'Setup complete' }}</h3>
                        <p class="am-card__sub">Complete setup to get the most out of your ad account</p>
                    </div>
                </div>
                <template v-if="known.length">
                    <div class="progress am-acc-prog" role="progressbar" :aria-valuenow="done100" aria-valuemin="0" aria-valuemax="100">
                        <div class="progress-bar" :style="{ width: `${Math.max(3, done100)}%` }"></div>
                    </div>
                    <p class="small text-muted mt-1 mb-2">{{ done100 }}% complete</p>
                </template>
                <ul class="am-acc-tasks">
                    <li v-for="t in tasks" :key="t.label" :class="t.ok === null ? '' : (t.ok ? 'is-ok' : 'is-todo')">
                        <span class="am-acc-tasks__ico" aria-hidden="true"><i :class="t.ok === null ? 'fas fa-question' : (t.ok ? 'fas fa-check' : 'fas fa-exclamation')"></i></span>
                        <div class="min-w-0">
                            <strong>{{ t.label }}</strong>
                            <span v-if="t.detail" class="small text-muted d-block">{{ t.detail }}</span>
                            <span v-else-if="t.ok === null" class="small text-muted d-block">Could not be checked.</span>
                        </div>
                        <a v-if="t.ok === false" :href="t.url" target="_blank" rel="noopener" class="btn btn-sm portal-btn-ghost">Set up</a>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>

<script setup>
/**
 * LeadSnap's ads._meta_home: the blocks of Meta Ads Manager's home over Meta's fixed windows — latest
 * results, opportunity score with recommendations, campaign trends, ad creative insights and setup tasks.
 * `home` is show()'s home (AdAccountController::metaHome); each block has its own error.
 */
import { computed } from 'vue';
import { change, fmt } from '../../ads';
import MetaRec from './MetaRec.vue';
import MetaThumbs from './MetaThumbs.vue';

const props = defineProps({
    account: { type: Object, required: true },
    home: { type: Object, required: true },
});

const money = (v) => fmt(v, 'money', props.account.currency);
const pct = (ch) => (ch === null || ch === undefined ? '' : `${ch >= 0 ? '↑' : '↓'} ${Math.abs(ch).toFixed(0)}%`);
const dayLabel = (d) => new Date(`${d}T00:00:00`).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' });

const trends = computed(() => props.home.trends?.data || []);
const now = computed(() => props.home.latest?.now || null);
const before = computed(() => props.home.latest?.before || null);
const recs = computed(() => props.home.recommendations?.data || { score: null, items: [] });
const items = computed(() => recs.value.items || []);
const points = computed(() => items.value.reduce((s, i) => s + (Number(i.points) || 0), 0));
const sparkMax = (t) => Math.max(1e-9, ...Object.values(t.days || {}).map(Number));

/** Leads and cost per lead when the account had lead results, else results and cost per result; then amount spent. */
const tiles = computed(() => {
    const n = now.value || {};
    const b = before.value || {};
    const leadMode = (n.leads || 0) > 0 || (b.leads || 0) > 0;
    const list = leadMode
        ? [['Leads', n.leads || 0, b.leads ?? null, 'int', false],
            ['Cost per lead', n.leads ? n.cost / n.leads : null, b.leads ? b.cost / b.leads : null, 'money', true]]
        : [['Results', n.results || 0, b.results ?? null, 'num', false], ['Cost per result', n.cost_per_result ?? null, b.cost_per_result ?? null, 'money', true]];
    list.push(['Amount spent', n.cost || 0, b.cost ?? null, 'money', null]);
    return list.map(([label, value, was, format, lowerBetter]) => {
        const ch = value === null ? null : change(value, was);
        const good = ch === null || lowerBetter === null || Math.abs(ch) < 0.5 ? null : (ch > 0) !== lowerBetter;
        return { label, value, was, format, change: ch, tone: good === null ? '' : (good ? 'is-up' : 'is-down') };
    });
});

/* Setup tasks: account active, payment method, pixel sending events. */
const tasks = computed(() => {
    const acct = props.home.account?.data || null;
    const pixels = props.home.events?.data?.pixels ?? null;
    const activePixel = pixels ? pixels.some((x) => x.active) : false;
    const actId = String(props.account.external_account_id || '').replace(/^act_/, '');
    return [
        { label: 'Ad account is active', ok: acct ? !!acct.active : null,
            detail: acct && !acct.active ? `Status: ${acct.status}${acct.disable_reason ? ` (${acct.disable_reason})` : ''}` : null, url: props.account.manage_url },
        { label: 'Payment method added', ok: acct ? !!acct.payment_method : null, detail: acct?.payment_method || null,
            url: `https://business.facebook.com/billing_hub/payment_settings?asset_id=${actId}` },
        { label: 'Meta pixel / Conversions API sending events', ok: pixels === null ? null : activePixel,
            detail: pixels === null ? null : (!pixels.length ? 'No pixel yet' : pixels.map((x) => `${x.name}: ${String(x.status).toLowerCase()}${x.active ? `, last event ${x.last}` : ''}`).join(' · ')),
            url: 'https://business.facebook.com/events_manager2/overview' },
    ];
});
const known = computed(() => tasks.value.filter((t) => t.ok !== null));
const open = computed(() => known.value.filter((t) => !t.ok).length);
const done100 = computed(() => (known.value.length ? Math.round(((known.value.length - open.value) / known.value.length) * 100) : 0));
</script>
