<template>
    <div v-if="!data.error" class="am-grid2">
        <section class="portal-card am-card">
            <h3 class="am-card__title"><i class="fas fa-wand-magic-sparkles me-1 text-primary" aria-hidden="true"></i>Top insights</h3>
            <p class="small text-muted mt-1 mb-2">{{ short(data.p?.from) }} – {{ short(data.p?.to) }} compared with the {{ days }} {{ days === 1 ? 'day' : 'days' }} before</p>
            <div v-for="(i, n) in data.insights || []" :key="n" class="am-acc-ins">
                <p class="am-acc-ins__t"><span class="am-acc-ins__arrow" :class="i.up ? 'is-up' : 'is-down'" aria-hidden="true">{{ i.up ? '↑' : '↓' }}</span> {{ i.headline }}</p>
                <p v-if="i.detail" class="small text-muted mb-0">{{ i.detail }}</p>
            </div>
            <p v-if="!(data.insights || []).length" class="small text-muted mb-0">No notable change from the period before.</p>
        </section>

        <section class="portal-card am-card">
            <div class="am-card__head"><div><h3 class="am-card__title">Biggest changes in clicks</h3><p class="am-card__sub">Campaigns, this period against the one before</p></div></div>
            <p v-if="!(data.movers || []).length" class="text-muted small mb-0">No campaigns yet.</p>
            <div v-else class="am-acc-tbl">
                <table>
                    <thead><tr><th>Campaign</th><th class="text-end">Before</th><th class="text-end">Now</th><th class="text-end">Change</th></tr></thead>
                    <tbody>
                        <tr v-for="m in data.movers" :key="m.id">
                            <td><RouterLink :to="{ name: 'ad-manager.campaign', params: { id: account.id, campaign: m.id }, query: periodQuery($route.query) }">{{ m.name }}</RouterLink></td>
                            <td class="text-end">{{ fmt(m.before, 'int') }}</td>
                            <td class="text-end">{{ fmt(m.clicks ?? 0, 'int') }}</td>
                            <td class="text-end" :class="diff(m) > 0 ? 'text-success' : (diff(m) < 0 ? 'text-danger' : '')">{{ diff(m) > 0 ? '+' : (diff(m) < 0 ? '−' : '') }}{{ fmt(Math.abs(diff(m)), 'int') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <BarsCard v-for="(b, dim) in data.breakdowns || {}" :key="dim" :title="b.label" :rows="b.rows" :error="b.error" metric="clicks" :currency="account.currency" />
    </div>
</template>

<script setup>
/** The Insights tab (Google) of ads_account.blade.php: top insights, biggest changes in clicks, and where and when the ads ran. */
import { computed } from 'vue';
import { fmt, periodQuery } from '../../ads';
import BarsCard from '../BarsCard.vue';

const props = defineProps({
    account: { type: Object, required: true },
    data: { type: Object, required: true },
});
const days = computed(() => props.data.p?.days || 0);
const short = (d) => (d ? new Date(`${d}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) : '');
const diff = (m) => (Number(m.clicks) || 0) - (Number(m.before) || 0);
</script>
