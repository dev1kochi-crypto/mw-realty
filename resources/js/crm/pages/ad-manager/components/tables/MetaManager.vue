<template>
    <div>
        <!-- quick filters, and when the numbers were read -->
        <div class="am-mm-top">
            <nav class="am-mm-chips" aria-label="Quick filters">
                <RouterLink v-for="(c, k) in chips" :key="k" :to="{ query: here({ show: k || undefined }) }" :class="{ 'is-on': show === k }" :aria-current="show === k ? 'true' : undefined">
                    <i :class="c[1]" aria-hidden="true"></i> {{ c[0] }}
                </RouterLink>
            </nav>
            <div class="am-mm-fresh">
                <span v-if="data.fetchedAt" class="text-muted small">Updated {{ ago(data.fetchedAt) }}</span>
                <RouterLink class="btn btn-sm portal-btn-ghost" :to="{ query: here({ refresh: 1 }) }" title="Read the latest numbers from Meta" aria-label="Refresh">
                    <i class="fas fa-rotate-right" aria-hidden="true"></i> Refresh
                </RouterLink>
            </div>
        </div>

        <!-- Campaigns / Ad sets / Ads: ticks carry down to the next tab -->
        <nav class="am-mm-levels" aria-label="Campaigns, ad sets and ads">
            <RouterLink v-for="t in tabs" :key="t.key" :to="t.to" :class="{ 'is-on': t.key === level }" :aria-current="t.key === level ? 'page' : undefined">
                <i :class="t.icon" aria-hidden="true"></i> <span>{{ t.label }}</span> <small>{{ t.for }}</small>
            </RouterLink>
        </nav>

        <div class="am-mm-tools">
            <!-- left: what to do with the ticked rows -->
            <div class="am-mm-acts">
                <RouterLink class="btn btn-sm am-mm-create" :to="{ name: 'ad-manager.new', query: { account: account.id } }"><i class="fas fa-plus" aria-hidden="true"></i> Create</RouterLink>
                <button v-if="bulk.includes('duplicate')" type="button" class="btn btn-sm portal-btn-ghost" :disabled="!selected.length" :title="`Tick ${nouns[1]} to duplicate them`"
                        @click="act('duplicate')"><i class="far fa-copy" aria-hidden="true"></i> Duplicate</button>
                <button type="button" class="btn btn-sm portal-btn-ghost" :disabled="!selected.length" :title="`Tick one ${nouns[0]} to edit it, or several to change their budgets`"
                        @click="act('edit')"><i class="fas fa-pen" aria-hidden="true"></i> Edit</button>
                <span class="am-mm-sep" aria-hidden="true"></span>
                <RouterLink class="btn btn-sm portal-btn-ghost" :to="{ name: 'ad-manager.account', params: { id: account.id, section: 'reports' }, query: { ...period, report: level } }"
                            :title="`Ads Reporting for ${nouns[1]}`"><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i> Analyse</RouterLink>
                <a class="btn btn-sm portal-btn-ghost" :href="`https://adsmanager.facebook.com/adsmanager/manage/experiments?act=${actId}`" target="_blank" rel="noopener"
                   title="A/B tests are set up in Meta Ads Manager"><i class="fas fa-flask" aria-hidden="true"></i> A/B test</a>
                <CrmDropdown button-class="btn btn-sm portal-btn-ghost am-mm-dd">
                    <template #toggle>More <i class="fas fa-chevron-down small" aria-hidden="true"></i></template>
                    <li><button type="button" class="dropdown-item" :disabled="!selected.length" @click="act('enable')">Turn on</button></li>
                    <li><button type="button" class="dropdown-item" :disabled="!selected.length" @click="act('pause')">Turn off</button></li>
                    <li v-if="bulk.includes('budget')"><button type="button" class="dropdown-item" :disabled="!selected.length" @click="act('budget')">Change budgets</button></li>
                    <li><button type="button" class="dropdown-item text-danger" :disabled="!selected.length" @click="act('remove')">Delete</button></li>
                    <li><hr class="dropdown-divider"></li>
                    <li v-if="!data.error"><button type="button" class="dropdown-item" @click="exportTable">Export table (CSV)</button></li>
                    <li v-if="account.manage_url"><a class="dropdown-item" :href="account.manage_url" target="_blank" rel="noopener">Open in Meta Ads Manager</a></li>
                </CrmDropdown>
            </div>

            <!-- right: how the table looks -->
            <div class="am-mm-view">
                <CrmDropdown button-class="btn btn-sm portal-btn-ghost am-mm-dd" :close-on-click="false">
                    <template #toggle><i class="fas fa-table-columns" aria-hidden="true"></i> Columns: {{ colLabel }}</template>
                    <template #default="{ close }">
                        <li v-for="(p, k) in data.presets || {}" :key="k">
                            <button type="button" class="dropdown-item" :class="{ active: data.preset === k }" role="menuitemradio" :aria-checked="data.preset === k ? 'true' : 'false'"
                                    @click="close(); push(here({ cols: k === firstPreset ? undefined : k }, ['pick[]']))">{{ p[0] }}</button>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li class="am-mm-pick">
                            <form @submit.prevent="close(); push(here({ cols: 'custom', 'pick[]': picks }, ['pick[]']))">
                                <p class="text-muted small mb-1">Customise columns <span>(Name and Delivery always show)</span></p>
                                <div class="am-mm-pick__list">
                                    <label v-for="k in catalog.data?.meta_columns?.[level] || []" :key="k"><input v-model="picks" type="checkbox" class="form-check-input" :value="k"> {{ colName(k) }}</label>
                                </div>
                                <button class="btn btn-sm btn-primary mt-2" type="submit">Apply</button>
                            </form>
                        </li>
                    </template>
                </CrmDropdown>
                <CrmDropdown :button-class="['btn btn-sm portal-btn-ghost am-mm-dd', { 'is-on': !!data.breakdown }]">
                    <template #toggle><i class="fas fa-list" aria-hidden="true"></i> Breakdown{{ bdLabel ? `: ${bdLabel}` : '' }}</template>
                    <template v-for="(opts, group) in catalog.data?.meta_row_breakdowns || {}" :key="group">
                        <li><h6 class="dropdown-header">{{ group }}</h6></li>
                        <li v-for="(t, k) in opts" :key="k">
                            <button type="button" class="dropdown-item" :class="{ active: data.breakdown === k }" @click="push(here({ bd: k }))">{{ t }}</button>
                        </li>
                    </template>
                    <template v-if="data.breakdown">
                        <li><hr class="dropdown-divider"></li>
                        <li><button type="button" class="dropdown-item" @click="push(here({}, ['bd']))">Remove breakdown</button></li>
                    </template>
                </CrmDropdown>
                <button v-if="!data.error" type="button" class="btn btn-sm portal-btn-ghost" title="Export the table as CSV" aria-label="Export" @click="exportTable">
                    <i class="fas fa-download" aria-hidden="true"></i>
                </button>
            </div>
        </div>

        <!-- search and filter -->
        <form class="am-tools am-mm-search" role="search" @submit.prevent="search">
            <label class="visually-hidden" for="am-q">Search {{ nouns[1] }}</label>
            <input id="am-q" v-model="q" type="search" class="form-control form-control-sm am-tools__q" placeholder="Search by name or ID">
            <CrmDropdown :button-class="['btn btn-sm portal-btn-ghost am-mm-dd', { 'is-on': activeFilters.length > 0 }]" :close-on-click="false">
                <template #toggle><i class="fas fa-filter" aria-hidden="true"></i> Filters{{ activeFilters.length ? ` (${activeFilters.length})` : '' }}</template>
                <template #default="{ close }">
                    <li class="am-mm-filter">
                        <template v-for="k in ['objective', 'budget_type', 'bid']" :key="k">
                            <label v-if="(data.filterOptions?.[k] || []).length">{{ F_LABELS[k] }}
                                <select v-model="filters[k]" class="form-select form-select-sm">
                                    <option value="">Any</option>
                                    <option v-for="o in data.filterOptions[k]" :key="o" :value="o">{{ o }}</option>
                                </select>
                            </label>
                        </template>
                        <label class="am-mm-filter__ck"><input v-model="filters.spent" type="checkbox" class="form-check-input"> Had spend in this period</label>
                        <label class="am-mm-filter__ck"><input v-model="filters.results" type="checkbox" class="form-check-input"> Had results in this period</label>
                        <div class="d-flex gap-2">
                            <button class="btn btn-sm btn-primary" type="button" @click="close(); search()">Apply</button>
                            <button v-if="activeFilters.length" class="btn btn-sm portal-btn-ghost" type="button" @click="close(); push(here({}, fKeys))">Clear</button>
                        </div>
                    </li>
                </template>
            </CrmDropdown>
            <button class="btn btn-sm portal-btn-ghost" type="submit">Search</button>
            <div v-if="activeFilters.length || route.query.q" class="am-mm-active">
                <RouterLink v-if="route.query.q" :to="{ query: here({}, ['q']) }" class="am-tag" title="Remove">“{{ route.query.q }}” ✕</RouterLink>
                <RouterLink v-for="[k, v] in activeFilters" :key="k" :to="{ query: here({}, [`f[${k}]`]) }" class="am-tag" title="Remove">
                    {{ F_LABELS[k] || k }}{{ ['spent', 'results'].includes(k) ? '' : `: ${v}` }} ✕
                </RouterLink>
            </div>
        </form>
        <p v-if="data.breakdownError" class="portal-card am-alert am-mt-sm" role="alert">Breakdown not available: {{ data.breakdownError }}</p>

        <p v-if="selCampaigns.length || selAdsets.length" class="text-muted small am-mt-sm mb-0">
            Showing {{ nouns[1] }} of the {{ selAdsets.length && level === 'ads' ? plural(selAdsets.length, 'ad_sets') : plural(selCampaigns.length, 'campaigns') }} you selected.
            <RouterLink :to="levelTo(level, {})">Clear selection</RouterLink>
        </p>

        <template v-if="!data.error">
            <section v-if="total === 0 && !draftRows.length" class="portal-card am-card-big am-mt">
                <p class="text-muted mb-0">{{ route.query.q || route.query.show ? `No ${nouns[1]} match your filters.` : `No ${nouns[1]} in this period.` }}</p>
            </section>
            <template v-else>
                <BulkBar v-if="bulk.length && total" ref="bulkBar" :account="account" :level="level" :bulk="bulk" :selected="selected" @clear="selected = []" @reload="$emit('reload')" />
                <AdsTable v-model:selected="selected" :account="account" :rows="rows" :columns="data.columns || []" :level="level" :actions="spec.actions || []" :bulk="bulk"
                          switch :draft-rows="draftRows" :row-breakdown="data.breakdown ? data.rowBreakdown || {} : null" :drill="drill" :sort="data.sort ?? null"
                          :dir="data.dir || 'desc'" :totals="data.totals" :total-label="`Results from ${plural(total, level)}`"
                          @sort="sortBy" @reload="$emit('reload')" @edit-ad="editing = $event" @leads="openLeads" />
                <CrmPagination class="am-mt-sm" :meta="pageMeta" @change="goPage" />
            </template>
            <p class="text-muted small am-note">
                Tick {{ level === 'ads' ? 'ads to change them together' : `${nouns[1]} to see only their ${level === 'campaigns' ? 'ad sets and ads' : 'ads'} in the next tab, or to change them together` }}.
                <template v-if="level === 'ad_sets'"> Targeting and placements are changed in Meta Ads Manager. The CRM can pause and enable ad sets and change their daily budget.</template>
                <template v-if="level === 'ads'"> New ads are added with a new campaign here, or in Meta Ads Manager.</template>
            </p>
        </template>

        <AdEditDialog v-if="level === 'ads'" :account="account" :target="editing" @close="editing = null" @saved="editing = null; $emit('reload')" />
        <LeadsDialog :account="account" :target="leadsFor" :period="period" @close="leadsFor = null" />
    </div>
</template>

<script setup>
/**
 * Meta Ads Manager (LeadSnap's ads/_meta_manager): Campaigns / Ad sets / Ads tabs over one table. Ticking campaigns narrows the Ad sets
 * and Ads tabs to them ("Ad sets for 2 campaigns"), ticking ad sets narrows Ads. Quick filters, column presets or your own columns, a
 * row breakdown, filters, on/off switches, budgets, bulk changes, ad text edits and the leads of lead campaigns.
 */
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import CrmDropdown from '../../../../components/CrmDropdown.vue';
import CrmPagination from '../../../../components/CrmPagination.vue';
import { useToast } from '../../../../composables/useToast';
import { catalog, column, periodQuery } from '../../ads';
import AdEditDialog from './AdEditDialog.vue';
import AdsTable from './AdsTable.vue';
import BulkBar from './BulkBar.vue';
import LeadsDialog from './LeadsDialog.vue';
import { ago, exportCsv, filtersOf, withQuery } from './tableUtils';

const props = defineProps({
    data: { type: Object, default: null },
    account: { type: Object, default: null },
    section: { type: String, default: '' },
});
const emit = defineEmits(['reload']);

const route = useRoute();
const router = useRouter();
const toast = useToast();

const NOUNS = { campaigns: ['campaign', 'campaigns'], ad_sets: ['ad set', 'ad sets'], ads: ['ad', 'ads'] };
const F_LABELS = { objective: 'Objective', budget_type: 'Budget type', bid: 'Bid strategy', spent: 'Had spend', results: 'Had results' };

const level = computed(() => props.data?.level || props.section);
const spec = computed(() => props.data?.spec || {});
const nouns = computed(() => NOUNS[level.value] || NOUNS.campaigns);
const plural = (n, lvl) => `${n} ${(NOUNS[lvl] || NOUNS.campaigns)[n === 1 ? 0 : 1]}`;
const bulk = computed(() => catalog.data?.bulk?.meta?.[level.value] || []);
const rows = computed(() => props.data?.rows?.data || []);
const total = computed(() => props.data?.rows?.total || 0);
const draftRows = computed(() => props.data?.draftRows || []);
const selCampaigns = computed(() => props.data?.selCampaigns || []);
const selAdsets = computed(() => props.data?.selAdsets || []);
const show = computed(() => String(route.query.show || ''));
const actId = computed(() => String(props.account.external_account_id || '').replace(/^act_/, ''));
const firstPreset = computed(() => Object.keys(props.data?.presets || {})[0]);
const colLabel = computed(() => (props.data?.preset === 'custom' ? 'Custom' : props.data?.presets?.[props.data?.preset]?.[0] || ''));
const colName = (k) => column('meta', k)[0] || 'Name';
const bdLabel = computed(() => {
    const bd = props.data?.breakdown;
    if (!bd) return '';
    for (const opts of Object.values(catalog.data?.meta_row_breakdowns || {})) if (opts[bd]) return opts[bd];
    return bd;
});
const pageMeta = computed(() => {
    const r = props.data?.rows;
    if (!r) return null;
    return { ...r, from: (r.current_page - 1) * r.per_page + 1, to: Math.min(r.current_page * r.per_page, r.total) };
});

const chips = computed(() => ({
    '': ['All ads', 'fas fa-layer-group'], delivered: ['Had delivery', 'fas fa-inbox'], active: ['Active', 'fas fa-arrow-trend-up'], off: ['Off', 'fas fa-pause'],
    issues: ['With issues', 'fas fa-triangle-exclamation'], review: ['In review', 'far fa-clock'], ...(level.value === 'campaigns' ? { drafts: ['Drafts', 'fas fa-pen'] } : {}),
}));

/* ---- the address-bar query ---- */
const period = computed(() => periodQuery(route.query));
const push = (query) => router.push({ query });
/** Current query with changes (LeadSnap's $here). */
const here = (set = {}, drop = []) => withQuery(route.query, set, drop);
/** The period, columns and breakdown kept across tabs (LeadSnap's $q). */
const keep = (extra) => withQuery({ ...period.value, cols: props.data?.preset && props.data.preset !== firstPreset.value ? props.data.preset : undefined, bd: route.query.bd, ...extra });
const levelTo = (lvl, extra) => ({ name: 'ad-manager.account', params: { id: props.account.id, section: lvl }, query: keep(extra) });

/* ---- ticks: carried down to the next tab ---- */
const selected = ref([]);
watch(() => props.data, () => { selected.value = []; });
const camps = computed(() => (level.value === 'campaigns' && selected.value.length ? selected.value : selCampaigns.value));
const sets = computed(() => (level.value === 'ad_sets' && selected.value.length ? selected.value : selAdsets.value));
const forText = (n, lvl) => (n ? `for ${plural(n, lvl)}` : '');
const tabs = computed(() => [
    { key: 'campaigns', label: 'Campaigns', icon: 'fas fa-chart-column', to: levelTo('campaigns', {}), for: '' },
    { key: 'ad_sets', label: 'Ad sets', icon: 'fas fa-list', to: levelTo('ad_sets', { campaign: camps.value.join(',') || undefined }), for: forText(camps.value.length, 'campaigns') },
    {
        key: 'ads', label: 'Ads', icon: 'fas fa-layer-group', to: levelTo('ads', { campaign: camps.value.join(',') || undefined, adset: sets.value.join(',') || undefined }),
        for: sets.value.length ? forText(sets.value.length, 'ad_sets') : forText(camps.value.length, 'campaigns'),
    },
]);
const drill = (r) => {
    if (level.value === 'campaigns') return levelTo('ad_sets', { campaign: r.id });
    if (level.value === 'ad_sets') return levelTo('ads', { campaign: r.campaign_id || undefined, adset: r.id });
    return null;
};

/* ---- columns picker ---- */
const picks = ref([]);
watch(() => props.data?.columns, (cols) => { picks.value = (cols || []).filter((k) => !['name', 'delivery'].includes(k)); }, { immediate: true });

/* ---- search and filters ---- */
const q = ref('');
const filters = reactive({ objective: '', budget_type: '', bid: '', spent: false, results: false });
const fKeys = ['f[objective]', 'f[budget_type]', 'f[bid]', 'f[spent]', 'f[results]'];
const activeFilters = computed(() => Object.entries(filtersOf(route.query)));
watch(() => route.query, (query) => {
    q.value = query.q || '';
    const f = filtersOf(query);
    Object.assign(filters, { objective: f.objective || '', budget_type: f.budget_type || '', bid: f.bid || '', spent: !!f.spent, results: !!f.results });
}, { immediate: true });
function search() {
    push(here({
        q: q.value.trim() || undefined, 'f[objective]': filters.objective || undefined, 'f[budget_type]': filters.budget_type || undefined,
        'f[bid]': filters.bid || undefined, 'f[spent]': filters.spent ? '1' : undefined, 'f[results]': filters.results ? '1' : undefined,
    }, ['q', ...fKeys]));
}
const sortBy = (k) => push(here({ sort: k, dir: props.data?.sort === k && props.data?.dir === 'desc' ? 'asc' : 'desc' }));
const goPage = (page) => push({ ...here(), page });
const exportTable = () => exportCsv(`/ad-manager/accounts/${props.account.id}/${props.section}`, route.query);

/* ---- toolbar: Duplicate, Edit and More act on the ticked rows ---- */
const bulkBar = ref(null);
function act(action) {
    if (!selected.value.length) return;
    if (action === 'edit') {
        if (selected.value.length === 1) {   // one row: its page (campaigns in the CRM, ad sets and ads in Ads Manager)
            const row = rows.value.find((r) => String(r.id) === selected.value[0]);
            if (level.value === 'campaigns') {
                router.push({ name: 'ad-manager.campaign', params: { id: props.account.id, campaign: selected.value[0] }, query: period.value });
                return;
            }
            if (row?.edit_url) {
                window.open(row.edit_url, '_blank', 'noopener');
                return;
            }
        }
        if (bulk.value.includes('budget')) bulkBar.value?.trigger('budget');   // several rows: change their budgets together
        else toast.info('Tick one row to edit it.');
        return;
    }
    bulkBar.value?.trigger(action);
}

/* ---- dialogs ---- */
const editing = ref(null);
const leadsFor = ref(null);
const openLeads = (r) => { leadsFor.value = { level: level.value, id: String(r.id), name: r.name || '' }; };
</script>
