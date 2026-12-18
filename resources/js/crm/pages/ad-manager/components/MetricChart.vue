<template>
    <section class="portal-card am-perf">
        <h3 class="visually-hidden">{{ title }}</h3>
        <div class="am-tiles" role="group" aria-label="Metrics on the chart (choose up to two)">
            <button v-for="m in keys" :key="m" type="button" class="am-tile" :class="tileClass(m)" :aria-pressed="picked.includes(m)" @click="toggle(m)">
                <span class="am-tile__label">{{ label(m) }}</span>
                <span class="am-tile__value">{{ fmt(totals?.[m], format(m), currency) }}</span>
                <span v-if="delta(m) !== null" class="am-tile__delta">{{ delta(m) >= 0 ? '+' : '−' }}{{ Math.abs(delta(m)).toFixed(1) }}% vs previous {{ days }} {{ days === 1 ? 'day' : 'days' }}</span>
            </button>
        </div>
        <div class="am-gran" role="group" aria-label="Group the chart by">
            <button v-for="(l, g) in GRANS" :key="g" type="button" class="am-gran__btn" :class="{ 'is-active': gran === g }" :aria-pressed="gran === g" @click="gran = g">{{ l }}</button>
        </div>
        <div v-if="!dates.length" class="text-muted small py-4 text-center">No data in this period.</div>
        <div v-else class="am-chart"><ChartCanvas :config="config" /></div>
        <details class="mt-2">
            <summary class="small">Show as table</summary>
            <div class="table-responsive mt-2">
                <table class="table table-sm am-table mb-0">
                    <thead><tr><th>Date</th><th v-for="m in keys" :key="m" class="text-end">{{ label(m) }}</th></tr></thead>
                    <tbody>
                        <tr v-for="d in dates" :key="d"><td>{{ dayLabel(d, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }) }}</td>
                            <td v-for="m in keys" :key="m" class="text-end">{{ fmt(series[d]?.[m] ?? 0, format(m), currency) }}</td></tr>
                    </tbody>
                </table>
            </div>
        </details>
    </section>
</template>

<script setup>
/**
 * LeadSnap's ads._chart: metric tiles on top (click to show or hide; two at a time, each with its own
 * scale — left the first, right the second), the lines grouped by day, week or month, and the same
 * numbers as a table. `series` is {date: {metric: value}}; `metrics` defaults to catalog.chart[provider].
 */
import { computed, ref } from 'vue';
import ChartCanvas from '../../../components/ChartCanvas.vue';
import { catalog, change, fmt } from '../ads';

const props = defineProps({
    series: { type: [Object, Array], default: () => ({}) },
    totals: { type: Object, default: () => ({}) },
    previous: { type: Object, default: null },
    provider: { type: String, default: 'google' },
    metrics: { type: Array, default: null },
    currency: { type: String, default: null },
    title: { type: String, default: 'Performance over time' },
});

const GRANS = { day: 'Daily', week: 'Weekly', month: 'Monthly' };
const COLORS = ['#244373', '#e8710a'];

const keys = computed(() => props.metrics || catalog.data?.chart?.[props.provider] || []);
const dates = computed(() => Object.keys(props.series || {}).sort());
const days = computed(() => dates.value.length);
const picked = ref(keys.value.slice(0, 2));
const gran = ref(dates.value.length <= 31 ? 'day' : dates.value.length <= 190 ? 'week' : 'month');

const label = (m) => catalog.data?.metrics?.[m]?.[0] || m;
const format = (m) => catalog.data?.metrics?.[m]?.[1] || 'num';
const delta = (m) => (props.previous ? change(props.totals?.[m], props.previous?.[m]) : null);
const tileClass = (m) => { const i = picked.value.indexOf(m); return i < 0 ? '' : `is-on is-s${i + 1}`; };

function toggle(m) {
    const i = picked.value.indexOf(m);
    if (i >= 0) {
        if (picked.value.length > 1) picked.value = picked.value.filter((x) => x !== m);
    } else {
        picked.value = [...picked.value.slice(-1), m];
    }
}

const dayLabel = (d, opts = { day: 'numeric', month: 'short' }) => new Date(`${d}T00:00:00`).toLocaleDateString(undefined, opts);
const iso = (dt) => `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}-${String(dt.getDate()).padStart(2, '0')}`;

/** Days summed per day, week (Microsoft weeks start on Sunday, others on Monday) or month. */
const view = computed(() => {
    const weekStart = props.provider === 'microsoft' ? 0 : 1;
    const out = { labels: [], values: {} };
    const at = {};
    picked.value.forEach((m) => { out.values[m] = []; });
    dates.value.forEach((d) => {
        let k = d;
        if (gran.value === 'month') k = d.slice(0, 7);
        else if (gran.value === 'week') {
            const dt = new Date(`${d}T00:00:00`);
            dt.setDate(dt.getDate() - ((dt.getDay() - weekStart + 7) % 7));
            k = iso(dt);
        }
        if (!(k in at)) {
            at[k] = out.labels.length;
            out.labels.push(gran.value === 'month' ? dayLabel(d, { month: 'short', year: '2-digit' }) : dayLabel(gran.value === 'week' ? k : d));
            picked.value.forEach((m) => out.values[m].push(0));
        }
        picked.value.forEach((m) => { out.values[m][at[k]] += Number(props.series[d]?.[m] || 0); });
    });
    return out;
});

const config = computed(() => {
    const v = view.value;
    return () => ({
        type: 'line',
        data: {
            labels: v.labels,
            datasets: picked.value.map((m, i) => ({
                label: label(m), data: v.values[m], yAxisID: i ? 'y1' : 'y', borderColor: COLORS[i], backgroundColor: COLORS[i],
                borderWidth: 2, tension: 0.3, pointRadius: v.labels.length > 40 ? 0 : 2.5, pointHoverRadius: 4,
            })),
        },
        options: {
            responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { label: (ctx) => `${ctx.dataset.label}: ${fmt(ctx.parsed.y, format(picked.value[ctx.datasetIndex]), props.currency)}` } },
            },
            scales: {
                x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } },
                y: { beginAtZero: true, position: 'left', grid: { color: '#eef0f6' }, ticks: { color: COLORS[0] } },
                ...(picked.value.length > 1 ? { y1: { beginAtZero: true, position: 'right', grid: { display: false }, ticks: { color: COLORS[1] } } } : {}),
            },
        },
    });
});
</script>
