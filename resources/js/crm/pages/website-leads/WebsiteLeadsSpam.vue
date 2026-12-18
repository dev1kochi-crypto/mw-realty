<template>
    <div v-if="!page" class="text-center py-5">
        <span v-if="!loadError" class="spinner-border text-primary"></span>
        <div v-else class="text-muted">{{ loadError }} <button type="button" class="btn btn-link" @click="load">Try again</button></div>
    </div>
    <div v-else>
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
            <div>
                <div class="portal-section-title mb-0">Website Leads</div>
                <p class="text-muted mb-0" style="font-size: 0.88rem; max-width: 780px;">Website forms our spam checks held back. Some are real buyers (e.g. a low reCAPTCHA score from a VPN) — press <strong>Not spam</strong> and they become normal leads in Lead Pool (or go to the listing's agent). Ones marked <strong>Likely bot</strong> are safe to delete.</p>
            </div>
            <div class="portal-xbtn-bar">
                <a :href="page.settings_url" target="_blank" rel="noopener" class="portal-xbtn" title="Blocked words, throwaway email domains, blocked and trusted senders"><i class="fas fa-sliders"></i><span>Spam settings</span></a>
                <button v-if="page.meta.total" type="button" class="portal-xbtn" :title="'Delete everything in Spam'" @click="clearTab"><i class="fas fa-trash"></i><span>Delete all</span></button>
            </div>
        </div>

        <!-- Same tab bar as Website Leads: its lead tabs, then Spam. -->
        <nav class="wl-tabs mb-3" aria-label="Website lead status">
            <RouterLink v-for="(label, key) in page.lead_statuses" :key="key" :to="{ name: 'website-leads.index', query: { status: key } }" class="wl-tab">
                <i class="fas" :class="leadTabIcons[key]"></i>{{ label }}<span class="wl-tab-count">{{ number(page.lead_counts[key]) }}</span>
            </RouterLink>
            <RouterLink v-for="(label, key) in page.tabs" :key="key" :to="{ query: { tab: key } }" class="wl-tab" :class="['wl-tab--' + key, { 'is-active': filters.tab === key }]" :aria-current="filters.tab === key ? 'page' : null">
                <i class="fas fa-ban"></i>{{ label }}<span class="wl-tab-count">{{ number(page.counts[key]) }}</span>
            </RouterLink>
        </nav>

        <div class="portal-card portal-filter-bar mb-3">
            <form class="portal-filter-bar__form" @submit.prevent="apply">
                <div class="portal-filter-field portal-filter-field--search" :class="{ 'is-set': filters.search !== '' }">
                    <label class="visually-hidden" for="wsFilterSearch">Search</label>
                    <div class="portal-filter-control">
                        <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                        <input id="wsFilterSearch" v-model="searchInput" type="search" class="form-control" placeholder="Name, email, phone or IP" autocomplete="off" maxlength="100">
                    </div>
                </div>
                <div class="portal-filter-actions">
                    <button type="submit" class="portal-filter-submit" title="Search" aria-label="Search"><i class="fas fa-filter" aria-hidden="true"></i></button>
                    <RouterLink v-if="filters.search" :to="{ query: { tab: filters.tab } }" class="portal-filter-bar__clear" title="Clear search"><i class="fas fa-xmark" aria-hidden="true"></i> Clear</RouterLink>
                </div>
            </form>
        </div>

        <div class="portal-card p-3 p-md-4">
            <div class="table-responsive">
                <table class="table portal-table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th style="width: 2.5rem;"><input type="checkbox" class="form-check-input" aria-label="Select all on this page" :disabled="!items.length" :checked="pageChecked" :indeterminate="pageIndeterminate" @change="togglePage($event.target.checked)"></th>
                            <th>Sender</th>
                            <th>Form</th>
                            <th>Message</th>
                            <th>Why it was held</th>
                            <th>Received</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody :class="{ 'opacity-50': loading }">
                        <template v-for="item in items" :key="item.id">
                            <tr>
                                <td><input type="checkbox" class="form-check-input" :checked="selected.has(item.id)" :aria-label="`Select ${item.name || item.email || 'entry'}`" @change="toggle(item.id, $event.target.checked)"></td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="portal-lead-avatar">{{ (item.name || item.email || '?').charAt(0).toUpperCase() }}</span>
                                        <div class="min-w-0" style="max-width: 220px;">
                                            <div class="fw-semibold text-truncate" :title="item.name">{{ item.name || '—' }}</div>
                                            <div class="text-muted text-truncate" style="font-size: 0.78rem;">{{ item.email || '-' }}</div>
                                            <div v-if="item.phone" class="text-muted" style="font-size: 0.78rem;">{{ item.phone }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td>{{ item.form }}</td>
                                <td><span class="d-inline-block text-truncate" style="max-width: 220px;" :title="item.message">{{ item.message || '—' }}</span></td>
                                <td style="min-width: 220px;">
                                    <span v-if="item.likely_bot" class="ws-bot">Likely bot</span>
                                    <div v-for="(reason, i) in item.reasons" :key="i" class="ws-reason" :class="{ 'is-bot': item.likely_bot }"><i class="fas fa-triangle-exclamation"></i>{{ reason }}</div>
                                </td>
                                <td class="text-muted text-nowrap">{{ timeAgo(item.created_at) }}</td>
                                <td class="text-end text-nowrap">
                                    <button type="button" class="btn btn-sm btn-success" :disabled="busy === item.id" @click="release(item)"><i class="fas fa-check me-1"></i>Not spam</button>
                                    <button type="button" class="btn btn-sm btn-light ms-1" :title="open.has(item.id) ? 'Hide details' : 'All details'" @click="toggleOpen(item.id)"><i class="fas" :class="open.has(item.id) ? 'fa-chevron-up' : 'fa-eye'"></i></button>
                                    <button type="button" class="btn btn-sm btn-light ms-1" title="Block this email / phone" :disabled="busy === item.id" @click="block(item)"><i class="fas fa-ban"></i></button>
                                    <button type="button" class="btn btn-sm btn-light text-danger ms-1" title="Delete" :disabled="busy === item.id" @click="remove(item)"><i class="fas fa-trash"></i></button>
                                </td>
                            </tr>
                            <tr v-if="open.has(item.id)" class="ws-detail">
                                <td></td>
                                <td colspan="6">
                                    <div class="ws-fields">
                                        <div v-for="(field, i) in item.fields" :key="i"><span>{{ field.label }}</span>{{ field.value }}</div>
                                        <div v-for="name in item.files" :key="name"><span>file</span>{{ name }}</div>
                                        <div v-if="item.page_url" class="ws-wide"><span>page</span>{{ item.page_url }}</div>
                                        <div><span>IP</span>{{ item.ip || '—' }}</div>
                                        <div><span>spam score</span>{{ item.score }}</div>
                                    </div>
                                </td>
                            </tr>
                        </template>
                        <tr v-if="!items.length">
                            <td colspan="7" class="portal-empty text-center text-muted py-5">
                                <i class="fas fa-shield-halved fa-2x mb-2 d-block opacity-50"></i>
                                {{ filters.search ? 'Nothing matches this search.' : 'No spam held — all website forms went through as leads.' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="page.meta.last_page > 1" class="mt-3"><CrmPagination :meta="page.meta" @change="goToPage" /></div>
            <p class="text-muted small mb-0 mt-3"><i class="fas fa-circle-info me-1"></i>Held forms were not saved as leads, not emailed and not sent to any agent — the visitor still saw the normal "thank you". Entries are deleted automatically after {{ page.keep_days }} days.</p>
        </div>

        <SelectionBar :count="selected.size" :total="page.meta.total" label="Selected held forms" @clear="selected = new Set()">
            <button type="button" class="btn btn-success btn-sm" @click="bulk('release')"><i class="fas fa-check me-1"></i> Not spam ({{ number(selected.size) }})</button>
            <button type="button" class="btn btn-danger btn-sm" @click="bulk('delete')"><i class="fas fa-trash me-1"></i> Delete ({{ number(selected.size) }})</button>
        </SelectionBar>
    </div>
</template>

<script setup>
/**
 * Website Leads › Spam (Super Admin) — website forms the spam checks held back
 * (App\Services\Spam\SpamGuard; API: Crm\WebsiteLeads\SpamEnquiryController). "Not spam" turns one
 * into the normal enquiry / lead and trusts the sender. Filters live in the URL (?tab=&q=&page=).
 */
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import http, { errorMessage } from '../../api/http';
import CrmPagination from '../../components/CrmPagination.vue';
import SelectionBar from '../../components/SelectionBar.vue';
import { useToast } from '../../composables/useToast';
import { useConfirm } from '../../composables/useConfirm';
import { useSession } from '../../composables/useSession';
import { number, timeAgo } from '../../utils/format';

const route = useRoute();
const router = useRouter();
const { success, error } = useToast();
const { confirm } = useConfirm();
const { refreshNavigation } = useSession();

const leadTabIcons = { pool: 'fa-inbox', routed: 'fa-share', all: 'fa-users' };

const page = ref(null);
const loading = ref(false);
const loadError = ref('');
const busy = ref(null);
const filters = reactive({ tab: 'spam', search: '' });
const searchInput = ref('');
const selected = ref(new Set());
const open = ref(new Set());

const items = computed(() => page.value?.data ?? []);
const tickedOnPage = computed(() => items.value.filter((item) => selected.value.has(item.id)).length);
const pageChecked = computed(() => tickedOnPage.value > 0 && tickedOnPage.value === items.value.length);
const pageIndeterminate = computed(() => tickedOnPage.value > 0 && tickedOnPage.value < items.value.length);

function load() {
    loading.value = true;
    loadError.value = '';
    const query = route.query;
    return http.get('/website-leads/spam', { params: { tab: query.tab, q: query.q, page: query.page } })
        .then((res) => {
            page.value = res.data;
            Object.assign(filters, res.data.filters);
            searchInput.value = filters.search;
        })
        .catch((e) => { loadError.value = errorMessage(e); })
        .finally(() => { loading.value = false; });
}

function toggle(id, checked) {
    const set = new Set(selected.value);
    checked ? set.add(id) : set.delete(id);
    selected.value = set;
}
function togglePage(checked) {
    items.value.forEach((item) => toggle(item.id, checked));
}
function toggleOpen(id) {
    const set = new Set(open.value);
    set.has(id) ? set.delete(id) : set.add(id);
    open.value = set;
}

function apply() {
    router.push({ query: { tab: filters.tab, q: searchInput.value.trim() || undefined } });
}
function goToPage(p) {
    router.push({ query: { ...route.query, page: p } });
}

// After an action: show the result, reload the list and the menu badge.
function done(message) {
    success(message);
    selected.value = new Set();
    load();
    refreshNavigation();
}

async function act(item, request) {
    busy.value = item.id;
    try {
        const res = await request();
        done(res.data.message);
    } catch (e) {
        error(errorMessage(e));
    } finally {
        busy.value = null;
    }
}

const release = (item) => act(item, () => http.post(`/website-leads/spam/${item.id}/release`));

async function block(item) {
    if (!(await confirm({ title: 'Block this sender?', message: `Future forms from ${item.email || item.phone || 'this sender'} go straight to Spam.`, confirmText: 'Block', tone: 'danger' }))) return;
    act(item, () => http.post(`/website-leads/spam/${item.id}/block`));
}

async function remove(item) {
    if (!(await confirm({ title: 'Delete this entry?', message: 'It is removed for good.', confirmText: 'Delete', tone: 'danger' }))) return;
    act(item, () => http.delete(`/website-leads/spam/${item.id}`));
}

async function bulk(action) {
    const count = selected.value.size;
    const ok = await confirm(action === 'release'
        ? { title: `Move ${count} to the leads?`, message: 'They are saved as normal enquiries / leads (Lead Pool, or the listing\'s agent) with the usual emails, and the senders are trusted.', confirmText: 'Not spam' }
        : { title: `Delete ${count} entries?`, message: 'They are removed for good.', confirmText: 'Delete', tone: 'danger' });
    if (!ok) return;
    try {
        const res = await http.post('/website-leads/spam/bulk', { action, ids: [...selected.value] });
        done(res.data.message);
    } catch (e) {
        error(errorMessage(e));
    }
}

async function clearTab() {
    if (!(await confirm({ title: 'Delete everything in Spam?', message: `All ${number(page.value.meta.total)} held forms are removed for good.`, confirmText: 'Delete all', tone: 'danger' }))) return;
    try {
        const res = await http.post('/website-leads/spam/bulk', { action: 'delete', all: true });
        done(res.data.message);
    } catch (e) {
        error(errorMessage(e));
    }
}

watch(() => route.query, () => {
    if (route.name !== 'website-leads.spam') return;
    selected.value = new Set();
    open.value = new Set();
    load();
}, { immediate: true });
</script>
