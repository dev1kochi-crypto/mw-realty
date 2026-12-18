<template>
    <div class="am-acc-reports">
        <nav class="portal-card am-acc-reports__nav" aria-label="Reports">
            <RouterLink v-for="(r, k) in data.reports || {}" :key="k" :to="reportTo(k)" class="am-acc-reports__item"
                        :class="{ 'is-active': k === data.reportKey }" :aria-current="k === data.reportKey ? 'page' : undefined">{{ r[0] }}</RouterLink>
        </nav>

        <div class="min-w-0">
            <div class="am-acc-bar">
                <h2 class="am-acc-h2 m-0">{{ data.reportLabel }}</h2>
                <button v-if="!data.error" type="button" class="btn btn-sm portal-btn-ghost" :disabled="exporting" @click="exportCsv">
                    <i class="fas fa-download me-1" aria-hidden="true"></i>Export CSV
                </button>
            </div>

            <template v-if="!data.error">
                <template v-if="data.kind === 'daily'">
                    <MetricChart :series="data.series" :totals="data.totals || {}" :previous="data.previous" :provider="account.provider" :currency="account.currency" title="By day" class="mt-3" />
                    <KpiTiles :provider="account.provider" :totals="data.totals || {}" :previous="data.previous" :currency="account.currency" :days="data.p?.days || 30" />
                    <AccountTable class="mt-3" :account="account" :columns="data.columns" :rows="[...(data.rows || [])].reverse()" />
                </template>
                <section v-else-if="!rows.length" class="portal-card am-card mt-3"><p class="text-muted mb-0">No data in this period.</p></section>
                <template v-else>
                    <div v-if="showBars" class="am-grid2">
                        <BarsCard title="Impressions" :rows="rows" metric="impressions" :currency="account.currency" />
                        <BarsCard :title="account.provider === 'meta' ? 'Amount spent' : 'Clicks'" :rows="rows" :metric="account.provider === 'meta' ? 'cost' : 'clicks'" :currency="account.currency" />
                    </div>
                    <AccountTable class="mt-3" :account="account" :columns="data.columns" :rows="rows.slice(0, 500)" :totals="totals"
                                  :campaign-links="['campaigns', 'leads'].includes(data.reportKey)" />
                    <p v-if="rows.length > 500" class="small text-muted mt-2">Showing the first 500 rows. Export CSV has all {{ fmt(rows.length, 'int') }}.</p>
                </template>
                <p v-if="account.provider === 'microsoft'" class="small text-muted mt-2">Microsoft reports list only what had impressions in the period.</p>
            </template>
        </div>
    </div>
</template>

<script setup>
/**
 * The "Insights & reports" tab of ads_account.blade.php: the platform's reports on the left; a daily
 * report shows the chart, KPIs and the days; breakdown and section reports show bars and a table
 * (first 500 rows, with a totals row). Export CSV downloads the whole report.
 */
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { errorMessage } from '../../../../api/http';
import { download } from '../../../../utils/download';
import { useToast } from '../../../../composables/useToast';
import { fmt, periodQuery } from '../../ads';
import MetricChart from '../MetricChart.vue';
import KpiTiles from '../KpiTiles.vue';
import BarsCard from '../BarsCard.vue';
import AccountTable from './AccountTable.vue';
import { total } from './metrics';

const props = defineProps({
    account: { type: Object, required: true },
    data: { type: Object, required: true },
});
const route = useRoute();
const toast = useToast();

const rows = computed(() => props.data.rows || []);
const showBars = computed(() => props.data.kind === 'breakdown' && !['search_terms', 'conversions', 'leads'].includes(props.data.reportKey) && rows.value.length > 1);
const totals = computed(() => (['search_terms', 'conversions'].includes(props.data.reportKey) ? null : total(rows.value)));
const reportTo = (k) => ({ name: 'ad-manager.account', params: { id: props.account.id, section: 'reports' }, query: { ...periodQuery(route.query), report: k } });

const exporting = ref(false);
function exportCsv() {
    const { page, ...rest } = route.query; // eslint-disable-line no-unused-vars
    const qs = new URLSearchParams({ ...rest, export: 'csv' }).toString();
    exporting.value = true;
    download('get', `/ad-manager/accounts/${props.account.id}/reports?${qs}`)
        .catch((e) => toast.error(errorMessage(e, 'The report could not be exported.')))
        .finally(() => { exporting.value = false; });
}
</script>
