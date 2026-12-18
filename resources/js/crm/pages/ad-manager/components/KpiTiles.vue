<template>
    <div v-if="keys.length" class="am-kpis" aria-label="Key metrics">
        <div v-for="k in keys" :key="k" class="am-kpi">
            <span class="am-kpi__label">{{ label(k) }}</span>
            <span class="am-kpi__value">{{ fmt(totals?.[k], format(k), currency) }}</span>
            <span v-if="delta(k) !== null" class="am-kpi__delta" :class="tone(k)"
                  :title="`Previous ${days} ${days === 1 ? 'day' : 'days'}: ${fmt(previous?.[k], format(k), currency)}`">
                {{ delta(k) >= 0 ? '+' : '−' }}{{ Math.abs(delta(k)).toFixed(1) }}% vs previous {{ days }} {{ days === 1 ? 'day' : 'days' }}
            </span>
            <span v-else-if="previous" class="am-kpi__delta">No earlier data to compare</span>
        </div>
    </div>
</template>

<script setup>
/**
 * LeadSnap's ads._kpis: the ratios and other totals not already on the chart's tiles, each with its
 * change against the period before (green when it is good news: costs going down count as good).
 */
import { computed } from 'vue';
import { catalog, change, fmt } from '../ads';

const props = defineProps({
    provider: { type: String, required: true },
    totals: { type: Object, default: () => ({}) },
    previous: { type: Object, default: null },
    currency: { type: String, default: null },
    days: { type: Number, default: 30 },
});

const LOWER_IS_BETTER = ['cpc', 'cpm', 'cost_per_conv', 'cost_per_result'];
const keys = computed(() => {
    const chart = catalog.data?.chart?.[props.provider] || [];
    return (catalog.data?.kpis?.[props.provider] || []).filter((k) => !chart.includes(k));
});
const label = (k) => catalog.data?.metrics?.[k]?.[0] || k;
const format = (k) => catalog.data?.metrics?.[k]?.[1] || 'num';
const delta = (k) => (props.previous ? change(props.totals?.[k], props.previous?.[k]) : null);
function tone(k) {
    const ch = delta(k);
    if (ch === null || k === 'frequency' || Math.abs(ch) < 0.05) return '';
    return (ch > 0) !== LOWER_IS_BETTER.includes(k) ? 'is-up' : 'is-down';
}
</script>
