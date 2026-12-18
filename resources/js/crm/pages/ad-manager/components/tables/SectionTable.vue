<template>
    <div>
        <!-- Campaigns / Drafts / Settings (Google, Microsoft) -->
        <nav v-if="section === 'campaigns'" class="am-subnav" aria-label="Campaign views">
            <RouterLink v-for="(t, k) in CAMPAIGN_VIEWS" :key="k" :to="sectionTo(section, { view: k === 'campaigns' ? undefined : k })" class="am-subnav__item"
                        :class="{ 'is-active': view === k }" :aria-current="view === k ? 'page' : undefined">{{ t }}</RouterLink>
        </nav>
        <!-- the section's own views (Keywords › Negative keywords…) -->
        <nav v-if="subviews" class="am-subnav" :aria-label="`${sectionSpec.label} views`">
            <RouterLink v-for="(v, k) in subviews" :key="k" :to="sectionTo(section, { view: k === firstView ? undefined : k, campaign: data.campaignId || undefined })"
                        class="am-subnav__item" :class="{ 'is-active': level === k }" :aria-current="level === k ? 'page' : undefined">{{ v.label }}</RouterLink>
        </nav>

        <DraftsView v-if="section === 'campaigns' && view === 'drafts'" :account="account" :data="data" @reload="$emit('reload')" />

        <template v-else>
            <!-- chart with metric tiles, and the top insights beside it -->
            <div v-if="section === 'campaigns' && view === 'campaigns'" class="am-camp-top">
                <div class="min-w-0">
                    <MetricChart v-if="data.overview" :series="data.overview.series" :totals="data.overview.totals" :previous="data.previous" :provider="account.provider"
                                 :currency="account.currency" title="Campaign performance" />
                </div>
                <aside class="portal-card am-card-big am-insights" aria-label="Insights">
                    <h3 class="am-ins-h"><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i> Top insights</h3>
                    <p class="text-muted small am-ins-sub">{{ periodLine }}</p>
                    <div v-for="(i, n) in data.insights || []" :key="n" class="am-ins">
                        <p class="am-ins__t"><span class="am-ins__arrow" :class="i.up ? 'is-up' : 'is-down'" aria-hidden="true">{{ i.up ? '↑' : '↓' }}</span> {{ i.headline }}</p>
                        <p v-if="i.detail" class="text-muted small">{{ i.detail }}</p>
                    </div>
                    <p v-if="!(data.insights || []).length" class="text-muted small mb-0">No notable change from the period before.</p>
                </aside>
            </div>

            <form class="am-tools" role="search" @submit.prevent="applyFilter">
                <label class="visually-hidden" for="ad-q">Search {{ what }}</label>
                <input id="ad-q" v-model="q" type="search" class="form-control form-control-sm am-tools__q" :placeholder="`Search ${what}…`">
                <template v-if="hasStatus">
                    <label class="visually-hidden" for="ad-st">Status</label>
                    <select id="ad-st" v-model="status" class="form-select form-select-sm w-auto" @change="applyFilter">
                        <option value="">All statuses</option><option value="active">Active only</option><option value="paused">Paused / other</option>
                    </select>
                </template>
                <button class="btn btn-sm portal-btn-ghost" type="submit">Filter</button>
                <div class="am-tools__sp">
                    <RouterLink v-if="actions.includes('create') && section === 'campaigns'" class="btn btn-sm btn-primary" :to="{ name: 'ad-manager.new', query: { account: account.id } }">
                        <i class="fas fa-plus" aria-hidden="true"></i> New campaign
                    </RouterLink>
                    <button v-if="section === 'ad_groups' && actions.includes('create') && !data.error" type="button" class="btn btn-sm btn-primary" @click="dialog = 'ad_group'">
                        <i class="fas fa-plus" aria-hidden="true"></i> New ad group
                    </button>
                    <button v-if="adder" type="button" class="btn btn-sm btn-primary" @click="dialog = adder[0]">
                        <i :class="level === 'ad_schedule' ? 'fas fa-pen' : 'fas fa-plus'" aria-hidden="true"></i> {{ adder[1] }}
                    </button>
                    <button v-if="!data.error" type="button" class="btn btn-sm portal-btn-ghost" @click="exportCsv(apiPath, route.query)">
                        <i class="fas fa-download" aria-hidden="true"></i> Export CSV
                    </button>
                </div>
            </form>
            <p v-if="data.campaignId" class="text-muted am-mt-sm mb-0">
                Showing {{ what }} of <strong>{{ data.campaignName || `campaign ${data.campaignId}` }}</strong>.
                <RouterLink :to="sectionTo(section, {})">Show all</RouterLink>
            </p>

            <!-- Assets: chips by asset type, with how many of each -->
            <nav v-if="spec.chips && !data.error" class="am-typechips" aria-label="Asset types">
                <RouterLink :to="chipTo(null)" :class="{ 'is-on': !route.query.type }">All</RouterLink>
                <template v-for="(t, k) in data.chipLabels || {}" :key="k">
                    <RouterLink v-if="k !== 'other' || chipCount(k)" :to="chipTo(k)" :class="{ 'is-on': route.query.type === k, 'is-none': !chipCount(k) }"
                                :aria-current="route.query.type === k ? 'true' : undefined">{{ t }} <span>{{ chipCount(k) }}</span></RouterLink>
                </template>
            </nav>

            <template v-if="!data.error">
                <section v-if="total === 0 && level === 'ad_schedule' && !route.query.q" class="portal-card am-card-big am-empty am-mt">
                    <p>Your ads are eligible to appear all days of the week, at all times of the day.</p>
                    <button v-if="adder" type="button" class="btn btn-sm portal-btn-ghost" @click="dialog = 'schedule'"><i class="fas fa-plus" aria-hidden="true"></i> Edit ad schedule</button>
                </section>
                <section v-else-if="total === 0" class="portal-card am-card-big am-mt">
                    <p class="text-muted mb-0">{{ emptyText }}</p>
                </section>
                <template v-else>
                    <BulkBar v-if="bulk.length" :account="account" :level="bulkLevel" :bulk="bulk" :selected="selected" @clear="selected = []" @reload="$emit('reload')" />
                    <AdsTable v-model:selected="selected" :account="account" :rows="rows" :columns="data.columns || []" :level="isSettings ? null : level"
                              :actions="isSettings ? [] : actions" :bulk="bulk" :campaign-links="section === 'campaigns'" :sort="data.sort ?? null" :dir="data.dir || 'desc'"
                              :totals="data.totals" @sort="sortBy" @reload="$emit('reload')" @edit-ad="editing = $event" />
                    <CrmPagination class="am-mt-sm" :meta="pageMeta" @change="goPage" />
                </template>
                <p v-if="spec.note" class="text-muted small am-note">{{ spec.note }}</p>
                <p v-if="section === 'ads'" class="text-muted small am-note">New ads are added with a new campaign here, or in {{ account.short }}. The CRM can pause and enable existing ads.</p>
                <p v-if="level === 'audiences'" class="text-muted small am-note">Your data segments are read only here: build and edit them in {{ account.short }}.</p>
                <p v-if="isSettings" class="text-muted small am-note">Open a campaign to rename it, change its budget, pause or delete it. Other settings are changed in {{ account.short }}.</p>
            </template>
        </template>

        <!-- dialogs -->
        <AdGroupDialog v-if="section === 'ad_groups'" :open="dialog === 'ad_group'" :account="account" :data="data" @close="dialog = null" @done="done" />
        <template v-if="adder">
            <KeywordsDialog v-if="adder[0] === 'keywords'" :open="dialog === 'keywords'" :account="account" :data="data" @close="dialog = null" @done="done" />
            <NegativeDialog v-if="adder[0] === 'negative'" :open="dialog === 'negative'" :account="account" :data="data" @close="dialog = null" @done="done" />
            <UrlDialog v-if="adder[0] === 'url'" :open="dialog === 'url'" :account="account" :data="data" @close="dialog = null" @done="done" />
            <LocationsDialog v-if="adder[0] === 'locations'" :open="dialog === 'locations'" :account="account" :data="data" :level="level" @close="dialog = null" @done="done" />
            <ScheduleDialog v-if="adder[0] === 'schedule'" :open="dialog === 'schedule'" :account="account" :data="data" @close="dialog = null" @done="done" />
            <AudiencesDialog v-if="adder[0] === 'audiences'" :open="dialog === 'audiences'" :account="account" :data="data" :level="level" @close="dialog = null" @done="done" />
            <AssetDialog v-if="adder[0] === 'asset'" :open="dialog === 'asset'" :account="account" :data="data" @close="dialog = null" @done="done" />
        </template>
        <AdEditDialog v-if="level === 'ads'" :account="account" :target="editing" @close="editing = null" @saved="editing = null; $emit('reload')" />
    </div>
</template>

<script setup>
/**
 * One section of an ad account (LeadSnap's ads_account table branch): Campaigns (chart, insights, drafts, settings), ad groups, ads,
 * keywords, audiences, locations, ad schedule, assets… Search and status filter, add dialogs, CSV export, ticked rows changed together,
 * a sortable table with totals and pages. Filters, sorting and the page live in the address bar.
 */
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import CrmPagination from '../../../../components/CrmPagination.vue';
import { catalog, periodQuery } from '../../ads';
import MetricChart from '../MetricChart.vue';
import AdEditDialog from './AdEditDialog.vue';
import AdGroupDialog from './AdGroupDialog.vue';
import AdsTable from './AdsTable.vue';
import AssetDialog from './AssetDialog.vue';
import AudiencesDialog from './AudiencesDialog.vue';
import BulkBar from './BulkBar.vue';
import DraftsView from './DraftsView.vue';
import KeywordsDialog from './KeywordsDialog.vue';
import LocationsDialog from './LocationsDialog.vue';
import NegativeDialog from './NegativeDialog.vue';
import ScheduleDialog from './ScheduleDialog.vue';
import UrlDialog from './UrlDialog.vue';
import { exportCsv, withQuery } from './tableUtils';

const props = defineProps({
    data: { type: Object, default: null },
    account: { type: Object, default: null },
    section: { type: String, default: '' },
});
const emit = defineEmits(['reload']);

const route = useRoute();
const router = useRouter();

const CAMPAIGN_VIEWS = { campaigns: 'Campaigns', drafts: 'Drafts', settings: 'Settings' };
/** The add button and dialog of each level: [dialog, button label]. */
const ADDERS = {
    keywords: ['keywords', 'Add keywords'], negative_keywords: ['negative', 'Add negative keywords'], url_exclusions: ['url', 'Add URL exclusion'],
    locations: ['locations', 'Add locations'], location_exclusions: ['locations', 'Exclude locations'], ad_schedule: ['schedule', 'Edit ad schedule'],
    audience_segments: ['audiences', 'Add segments'], audience_exclusions: ['audiences', 'Exclude segments'], assets: ['asset', 'Add asset'],
};
const NO_PERIOD = ['negative_keywords', 'url_inclusions', 'url_exclusions', 'location_exclusions', 'audience_exclusions', 'audiences', 'recommendations', 'experiments'];

const sections = computed(() => props.data?.sections || catalog.data?.sections?.[props.account.provider] || {});
const sectionSpec = computed(() => sections.value[props.section] || {});
const spec = computed(() => props.data?.spec || sectionSpec.value);
const level = computed(() => props.data?.level || props.section);
const view = computed(() => props.data?.view || null);
const isSettings = computed(() => view.value === 'settings');
const subviews = computed(() => sectionSpec.value.views || null);
const firstView = computed(() => (subviews.value ? Object.keys(subviews.value)[0] : null));
const actions = computed(() => spec.value.actions || []);
const adder = computed(() => (actions.value.includes('add') && !props.data?.error ? ADDERS[level.value] || null : null));
const hasStatus = computed(() => ['campaigns', 'ad_groups', 'ad_sets', 'ads', 'keywords', 'assets'].includes(level.value));
const what = computed(() => String(spec.value.label || sectionSpec.value.label || '').toLowerCase());
const bulkLevel = computed(() => (isSettings.value ? 'campaigns' : level.value));
const bulk = computed(() => catalog.data?.bulk?.[props.account.provider]?.[bulkLevel.value] || []);
const rows = computed(() => props.data?.rows?.data || []);
const total = computed(() => props.data?.rows?.total || 0);
const apiPath = computed(() => `/ad-manager/accounts/${props.account.id}/${props.section}`);
const pageMeta = computed(() => {
    const r = props.data?.rows;
    if (!r) return null;
    return { ...r, from: (r.current_page - 1) * r.per_page + 1, to: Math.min(r.current_page * r.per_page, r.total) };
});

const dm = (iso) => (iso ? new Date(`${iso}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) : '');
const periodLine = computed(() => {
    const p = props.data?.p;
    if (!p) return '';
    return `${dm(p.from)} – ${dm(p.to)} compared with the ${p.days} ${p.days === 1 ? 'day' : 'days'} before`;
});

const emptyText = computed(() => {
    if (route.query.q || route.query.status || route.query.type) return 'Nothing matches the filter.';
    return `Nothing here${props.data?.campaignId ? ' for this campaign' : ''}${NO_PERIOD.includes(level.value) ? '.' : ' in this period.'}`;
});

const chipCount = (k) => props.data?.chipCounts?.[k] || 0;

/* ---- links and the address-bar query ---- */
const period = computed(() => periodQuery(route.query));
const sectionTo = (section, extra) => ({ name: 'ad-manager.account', params: { id: props.account.id, section }, query: withQuery({ ...period.value, ...extra }) });
const chipTo = (type) => sectionTo(props.section, { view: level.value === firstView.value ? undefined : level.value, type: type || undefined, campaign: props.data?.campaignId || undefined });
const push = (query) => router.push({ query });

const q = ref('');
const status = ref('');
watch(() => [route.query.q, route.query.status], ([a, b]) => { q.value = a || ''; status.value = b || ''; }, { immediate: true });
const applyFilter = () => push(withQuery(route.query, { q: q.value.trim() || undefined, status: status.value || undefined }));
const sortBy = (k) => push(withQuery(route.query, { sort: k, dir: props.data?.sort === k && props.data?.dir === 'desc' ? 'asc' : 'desc' }));
const goPage = (page) => push({ ...withQuery(route.query), page });

/* ---- ticks, dialogs ---- */
const selected = ref([]);
const dialog = ref(null);
const editing = ref(null);
watch(() => props.data, () => { selected.value = []; });

function done() {
    dialog.value = null;
    emit('reload');
}
</script>
