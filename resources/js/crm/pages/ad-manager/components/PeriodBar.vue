<template>
    <div class="ads-period">
        <div class="ads-period__left">
            <nav class="ads-period__presets" aria-label="Date range">
                <button v-for="(label, key) in presets" :key="key" type="button" class="ads-period__pill" :class="{ 'is-active': current === String(key) }"
                        :aria-current="current === String(key) ? 'true' : undefined" @click="go({ range: key })">{{ label }}</button>
            </nav>
            <details class="ads-period__custom" :class="{ 'is-active': current === 'custom' }" :open="current === 'custom'">
                <summary>Custom range</summary>
                <form class="ads-period__form" @submit.prevent="go({ range: 'custom', from, to })">
                    <input v-model="from" type="date" class="form-control form-control-sm" :max="to || today" aria-label="From" required>
                    <span class="text-muted small">to</span>
                    <input v-model="to" type="date" class="form-control form-control-sm" :min="from" :max="today" aria-label="To" required>
                    <button type="submit" class="btn btn-sm portal-btn-ghost">Apply</button>
                </form>
            </details>
        </div>
        <div class="ads-period__right">
            <span v-if="period" class="ads-period__dates">{{ dates }}</span>
            <button v-if="refreshable" type="button" class="btn btn-sm portal-btn-ghost" :disabled="loading" title="Read the numbers from the platform again" @click="$emit('refresh')">
                <i class="fas fa-rotate" :class="{ 'fa-spin': loading }" aria-hidden="true"></i><span class="d-none d-sm-inline ms-1">Refresh</span>
            </button>
        </div>
    </div>
</template>

<script setup>
/**
 * LeadSnap's ads._range: Today / Yesterday / Last 7, 30, 90 days, or a custom range (at most a year),
 * kept in the address bar (?range=…&from=&to=) so links and reloads keep it. Other query parameters stay;
 * the page number is dropped. `period` is the API's p ({from, to, label}) for the dates shown.
 */
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { catalog } from '../ads';

const props = defineProps({
    period: { type: Object, default: null },
    loading: { type: Boolean, default: false },
    refreshable: { type: Boolean, default: true },
});
defineEmits(['refresh']);

const route = useRoute();
const router = useRouter();
const today = new Date().toISOString().slice(0, 10);
const presets = computed(() => catalog.data?.periods || { today: 'Today', yesterday: 'Yesterday', 7: 'Last 7 days', 30: 'Last 30 days', 90: 'Last 90 days' });
const current = computed(() => String(route.query.range || '30'));
const from = ref(route.query.from || props.period?.from || '');
const to = ref(route.query.to || props.period?.to || '');
watch(() => props.period, (p) => {
    if (p && !from.value) from.value = p.from;
    if (p && !to.value) to.value = p.to;
});

const dates = computed(() => {
    const f = (d) => new Date(`${d}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
    return props.period.from === props.period.to ? f(props.period.from) : `${f(props.period.from)} – ${f(props.period.to)}`;
});

function go(q) {
    const { range: _r, from: _f, to: _t, page: _p, ...rest } = route.query;
    router.push({ query: { ...rest, ...q } });
}
</script>
