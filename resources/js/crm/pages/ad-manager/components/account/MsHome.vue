<template>
    <div class="am-grid2">
        <section v-for="b in lists" :key="b.key" class="portal-card am-card">
            <div class="am-card__head">
                <div><h3 class="am-card__title">{{ b.title }}</h3><p class="am-card__sub">Most clicks in the period</p></div>
                <RouterLink :to="b.all" class="am-acc-viewall">View all</RouterLink>
            </div>
            <p v-if="part(b.key).error" class="text-muted small mb-0" role="alert">Not available: {{ part(b.key).error }}</p>
            <p v-else-if="!part(b.key).data.length" class="text-muted small mb-0">No {{ b.title.toLowerCase() }} with impressions in this period.</p>
            <div v-else class="am-acc-tbl">
                <table>
                    <thead><tr><th>{{ b.col }}</th><th class="text-end">Clicks</th><th class="text-end">Impr.</th><th class="text-end">CTR</th><th class="text-end">Spend</th></tr></thead>
                    <tbody>
                        <tr v-for="(r, i) in part(b.key).data.map(derive)" :key="i">
                            <td class="am-acc-cut"><span :title="r[b.field] || ''">{{ r[b.field] || '—' }}</span><div v-if="r.campaign" class="small text-muted">{{ r.campaign }}</div></td>
                            <td class="text-end">{{ fmt(r.clicks ?? 0, 'int') }}</td>
                            <td class="text-end">{{ fmt(r.impressions ?? 0, 'int') }}</td>
                            <td class="text-end">{{ fmt(r.ctr ?? null, 'pct') }}</td>
                            <td class="text-end">{{ fmt(r.cost ?? 0, 'money', account.currency) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- Recommendations -->
        <section class="portal-card am-card">
            <div class="am-card__head">
                <div><h3 class="am-card__title">Recommendations</h3>
                    <p class="am-card__sub">{{ part('recommendations').error ? 'Microsoft\'s suggestions' : `${recs.length} ${recs.length === 1 ? 'suggestion' : 'suggestions'} to improve performance` }}</p></div>
                <RouterLink :to="sectionTo('recommendations')" class="am-acc-viewall">View all</RouterLink>
            </div>
            <p v-if="part('recommendations').error" class="text-muted small mb-0" role="alert">Not available: {{ part('recommendations').error }}</p>
            <p v-else-if="!recs.length" class="text-muted small mb-0">No recommendations right now.</p>
            <ul v-else class="am-acc-list">
                <li v-for="(x, i) in recs.slice(0, 4)" :key="i">
                    <span class="min-w-0"><strong>{{ x.rec_type }}</strong><span v-if="x.campaign" class="small text-muted"> · {{ x.campaign }}</span><br>
                        <span class="small text-muted">{{ cut(x.detail_text, 90) }}</span></span>
                    <span v-if="x.est_conversions > 0" class="am-acc-chip is-ok">+{{ fmt(x.est_conversions, 'num') }} conv.</span>
                    <span v-else-if="x.est_clicks > 0" class="am-acc-chip is-ok">+{{ fmt(x.est_clicks, 'num') }} clicks</span>
                </li>
            </ul>
        </section>

        <!-- Competition -->
        <section class="portal-card am-card">
            <div class="am-card__head">
                <div><h3 class="am-card__title">Competition</h3><p class="am-card__sub">Impression share in the same auctions</p></div>
                <RouterLink :to="sectionTo('competition')" class="am-acc-viewall">View all</RouterLink>
            </div>
            <p v-if="part('competition').error" class="text-muted small mb-0" role="alert">Not available: {{ part('competition').error }}</p>
            <p v-else-if="!comp.length" class="text-muted small mb-0">No auction insights for this period: new campaigns and ones with few impressions have none.</p>
            <div v-else class="am-bars" role="list">
                <div v-for="(x, i) in comp" :key="i" class="am-bars__row" role="listitem"
                     :title="`${x.domain}: overlap ${fmt(x.overlap_rate, 'pct')}, outranking ${fmt(x.outranking_share, 'pct')}`">
                    <span class="am-bars__label">{{ x.domain }}</span>
                    <span class="am-bars__bar" aria-hidden="true"><i :style="{ width: `${Math.round(((Number(x.impression_share) || 0) / maxShare) * 1000) / 10}%` }"></i></span>
                    <span class="am-bars__value">{{ fmt(x.impression_share, 'pct') }}</span>
                </div>
            </div>
        </section>

        <!-- Recent changes -->
        <section class="portal-card am-card">
            <div class="am-card__head">
                <div><h3 class="am-card__title">Recent changes</h3><p class="am-card__sub">Change history in the period</p></div>
                <RouterLink :to="sectionTo('change_history')" class="am-acc-viewall">View all</RouterLink>
            </div>
            <p v-if="part('changes').error" class="text-muted small mb-0" role="alert">Not available: {{ part('changes').error }}</p>
            <p v-else-if="!part('changes').data.length" class="text-muted small mb-0">No changes in this period.</p>
            <ul v-else class="am-acc-list">
                <li v-for="(x, i) in part('changes').data" :key="i">
                    <span class="min-w-0"><strong>{{ x.item }}{{ x.attribute ? ` · ${x.attribute}` : '' }}</strong> <span class="small text-muted">{{ String(x.how || '').toLowerCase() }}</span><br>
                        <span class="small text-muted">{{ x.name || x.campaign }}{{ x.new_value !== '' && x.new_value !== null && x.new_value !== undefined ? `: ${cut(x.new_value, 50)}` : '' }}</span></span>
                    <span class="small text-muted text-end">{{ x.changed_at }}<br>{{ x.changed_by }}</span>
                </li>
            </ul>
        </section>
    </div>
</template>

<script setup>
/**
 * LeadSnap's ads._ms_home: Microsoft Advertising's Overview cards under the chart — top keywords and
 * search terms, recommendations, competition and recent changes. `ms` is show()'s msHome.
 */
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { fmt, periodQuery } from '../../ads';
import { derive } from './metrics';

const props = defineProps({
    account: { type: Object, required: true },
    ms: { type: Object, required: true },
});
const route = useRoute();

const part = (k) => props.ms?.[k] || { data: [], error: null };
const cut = (s, n) => { const t = String(s ?? ''); return t.length > n ? `${t.slice(0, n - 1)}…` : t; };
const sectionTo = (section, extra = {}) => ({ name: 'ad-manager.account', params: { id: props.account.id, section }, query: { ...periodQuery(route.query), ...extra } });
const lists = computed(() => [
    { key: 'keywords', title: 'Keywords', col: 'Keyword', all: sectionTo('keywords'), field: 'keyword' },
    { key: 'search_terms', title: 'Search terms', col: 'Search term', all: sectionTo('reports', { report: 'search_terms' }), field: 'label' },
]);
const recs = computed(() => part('recommendations').data || []);
const comp = computed(() => part('competition').data || []);
const maxShare = computed(() => Math.max(1e-9, ...comp.value.map((x) => Number(x.impression_share) || 0)));
</script>
