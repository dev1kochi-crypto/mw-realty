<template>
    <div>
        <template v-if="data.home">
            <MetaHome :account="account" :home="data.home" />
            <h2 class="am-acc-h2">{{ data.p?.label }} in detail</h2>
        </template>

        <MetricChart :series="data.overview.series" :totals="data.overview.totals" :previous="data.previous" :provider="account.provider"
                     :currency="account.currency" title="Performance over time" class="mt-3" />
        <KpiTiles :provider="account.provider" :totals="data.overview.totals" :previous="data.previous" :currency="account.currency" :days="data.p?.days || 30" />

        <p v-if="data.leadsIn !== undefined && data.leadsIn !== null" class="small text-muted mt-2 mb-0">
            {{ fmt(data.leadsIn, 'int') }} lead-form {{ data.leadsIn === 1 ? 'lead' : 'leads' }} from this account came into the CRM in this period.
            <RouterLink :to="{ name: 'ad-manager.account', params: { id: account.id, section: 'settings' } }">Lead settings</RouterLink>
        </p>

        <div class="am-grid2">
            <BarsCard title="Campaigns" :rows="topCampaigns" metric="cost" :currency="account.currency" empty="No campaigns in this account yet.">
                <template #action>
                    <RouterLink :to="{ name: 'ad-manager.account', params: { id: account.id, section: 'campaigns' }, query: periodQuery($route.query) }" class="am-acc-viewall">All campaigns</RouterLink>
                </template>
                <p v-if="topCampaigns.length" class="small text-muted mt-2 mb-0">Highest spend in the period.</p>
            </BarsCard>
            <BarsCard v-for="(b, dim) in data.breakdowns || {}" :key="dim" :title="b.label" :rows="b.rows" :error="b.error"
                      :metric="account.provider === 'meta' ? 'cost' : 'clicks'" :currency="account.currency" />
        </div>

        <MsHome v-if="data.msHome" :account="account" :ms="data.msHome" />
    </div>
</template>

<script setup>
/** The Overview tab of ads_account.blade.php: Meta home, chart, KPIs, leads line, top campaigns, breakdowns and Microsoft's cards. */
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { fmt, periodQuery } from '../../ads';
import MetricChart from '../MetricChart.vue';
import KpiTiles from '../KpiTiles.vue';
import BarsCard from '../BarsCard.vue';
import MetaHome from './MetaHome.vue';
import MsHome from './MsHome.vue';

const props = defineProps({
    account: { type: Object, required: true },
    data: { type: Object, required: true },
});
const route = useRoute();

const topCampaigns = computed(() => (props.data.topCampaigns || []).map((c) => ({
    ...c, label: c.name, cost: c.cost ?? 0,
    to: { name: 'ad-manager.campaign', params: { id: props.account.id, campaign: c.id }, query: periodQuery(route.query) },
})));
</script>
