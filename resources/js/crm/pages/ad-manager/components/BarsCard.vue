<template>
    <section class="portal-card am-card">
        <div class="am-card__head">
            <div>
                <h3 class="am-card__title">{{ title }}</h3>
                <p class="am-card__sub">{{ metricLabel }}<template v-if="metricFormat === 'money' && currency"> ({{ currency }})</template></p>
            </div>
            <slot name="action" />
        </div>
        <p v-if="error" class="text-muted small mb-0" role="alert">Not available: {{ error }}</p>
        <p v-else-if="!top.length" class="text-muted small mb-0">{{ empty }}</p>
        <div v-else class="am-bars" role="list">
            <div v-for="(r, i) in top" :key="i" class="am-bars__row" role="listitem" :title="`${r.label ?? r.name}: ${fmt(r[metric] ?? 0, metricFormat, currency)}`">
                <component :is="r.to ? 'RouterLink' : 'span'" :to="r.to" class="am-bars__label">{{ r.label ?? r.name }}</component>
                <span class="am-bars__bar" aria-hidden="true"><i :style="{ width: `${Math.round(((Number(r[metric]) || 0) / max) * 1000) / 10}%` }"></i></span>
                <span class="am-bars__value">{{ fmt(r[metric] ?? 0, metricFormat, currency) }}</span>
            </div>
        </div>
        <slot />
    </section>
</template>

<script setup>
/**
 * LeadSnap's ads._bars: one breakdown as horizontal bars (top 8; bar length is the amount).
 * Rows are {label|name, [metric], to?} — `to` makes the label a link (top campaigns).
 */
import { computed } from 'vue';
import { catalog, fmt } from '../ads';

const props = defineProps({
    title: { type: String, required: true },
    rows: { type: Array, default: () => [] },
    metric: { type: String, default: 'clicks' },
    error: { type: String, default: null },
    currency: { type: String, default: null },
    limit: { type: Number, default: 8 },
    empty: { type: String, default: 'No data in this period.' },
});

const top = computed(() => (props.rows || []).slice(0, props.limit));
const max = computed(() => Math.max(1e-9, ...top.value.map((r) => Number(r[props.metric]) || 0)));
const metricLabel = computed(() => catalog.data?.metrics?.[props.metric]?.[0] || props.metric);
const metricFormat = computed(() => catalog.data?.metrics?.[props.metric]?.[1] || 'num');
</script>
