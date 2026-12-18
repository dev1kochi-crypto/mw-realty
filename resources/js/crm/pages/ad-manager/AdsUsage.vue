<template>
    <div class="dl am-x am-u">
        <div class="am-x-head">
            <div>
                <div class="portal-section-title mb-0">Ads dashboard</div>
                <p class="am-x-head-sub">Who uses Ads across the CRM, and on which platforms. Counts only: each agency's and agent's numbers stay in their own dashboard.</p>
            </div>
            <div class="am-x-head-acts">
                <button type="button" class="am-x-hbtn is-icon" :disabled="loading" title="Refresh" aria-label="Refresh" @click="load()">
                    <i class="fas fa-rotate" :class="{ 'fa-spin': loading }" aria-hidden="true"></i>
                </button>
            </div>
        </div>

        <div v-if="!data" class="text-center py-5">
            <span v-if="!loadError" class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></span>
            <div v-else class="text-muted">{{ loadError }} <button type="button" class="btn btn-link" @click="load()">Try again</button></div>
        </div>

        <template v-else>
            <!-- Totals -->
            <div class="am-u-kpis">
                <div v-for="(k, i) in KPIS" :key="k.key" class="dl-stat dl-anim" :class="k.tone" :style="{ animationDelay: `${i * 40}ms` }">
                    <div class="dl-stat-top"><span class="dl-stat-ic"><i class="fas" :class="k.icon"></i></span></div>
                    <div class="dl-stat-value num"><CountUp :to="data.totals[k.key] || 0" /></div>
                    <div class="dl-stat-label">{{ k.label }}</div>
                    <div class="dl-stat-note">{{ k.note(data.totals) }}</div>
                </div>
            </div>

            <!-- Platforms -->
            <div class="row g-3 mt-1">
                <div v-for="(p, i) in data.platforms" :key="p.key" class="col-md-6 col-xl-4">
                    <section class="am-x-pcard dl-anim" :class="`is-${p.key}`" :style="{ '--pc': provider(p.key).color, '--pbg': provider(p.key).bg, '--pfg': provider(p.key).fg, animationDelay: `${i * 70}ms` }">
                        <div class="am-x-pcard-band">
                            <span class="am-x-pcard-logo"><BrandMark :provider="p.key" /></span>
                            <div class="min-w-0">
                                <h3 class="am-x-pcard-name">{{ p.label }}</h3>
                                <span class="am-x-pcard-short">{{ p.short }}</span>
                            </div>
                            <span class="am-x-pill" :class="p.users ? 'is-ok' : 'is-off'">{{ p.users ? 'In use' : 'Not used yet' }}</span>
                        </div>
                        <div class="am-x-pcard-body">
                            <div class="am-x-pcard-stats">
                                <div><strong class="num"><CountUp :to="p.users" /></strong><small>Users</small></div>
                                <div><strong class="num"><CountUp :to="p.accounts" /></strong><small>Ad accounts</small></div>
                                <div><strong class="num"><CountUp :to="p.leads" /></strong><small>Leads · 30 days</small></div>
                            </div>
                            <p class="am-u-foot">
                                <span v-if="p.attention" class="am-u-warn"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> {{ plural(p.attention, 'account') }} need{{ p.attention === 1 ? 's' : '' }} attention</span>
                                <span v-else-if="p.accounts"><i class="fas fa-circle-check" aria-hidden="true"></i> Every account is working</span>
                                <span v-else>No agency or agent has connected {{ p.short }} yet.</span>
                            </p>
                        </div>
                    </section>
                </div>
            </div>

            <!-- Users -->
            <section class="dl-panel am-u-users mt-3">
                <div class="am-u-users-head">
                    <div>
                        <h3 class="dl-title serif mb-0">Who uses Ads</h3>
                        <p class="dl-sub mb-0">{{ plural(data.meta.total, 'agency or agent', 'agencies and agents') }}{{ filter.provider || filter.search ? ' match' : ' have connected an ad account' }}</p>
                    </div>
                    <div class="am-u-tools">
                        <div class="am-u-chips" role="group" aria-label="Platform">
                            <button type="button" :class="{ on: !filter.provider }" @click="setProvider(null)">All</button>
                            <button v-for="p in data.platforms" :key="p.key" type="button" :class="{ on: filter.provider === p.key }" @click="setProvider(p.key)">
                                <span class="am-u-mark"><BrandMark :provider="p.key" /></span>{{ p.short }}
                            </button>
                        </div>
                        <input v-model="search" type="search" class="form-control form-control-sm am-u-search" placeholder="Search name, company or email…" aria-label="Search users">
                    </div>
                </div>

                <div class="am-x-tbl" :class="{ 'am-dim': loading }">
                    <table>
                        <thead>
                            <tr><th>Agency / agent</th><th>Platforms</th><th class="text-end">Ad accounts</th><th>Status</th><th class="text-end">Leads · 30 days</th><th>Last synced</th><th>Using since</th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="u in data.users" :key="u.id">
                                <td>
                                    <div class="am-u-who">
                                        <span class="am-u-av">{{ initials(u.name) }}</span>
                                        <div class="min-w-0">
                                            <strong>{{ u.name }}</strong>
                                            <small>{{ u.type }}<template v-if="u.email"> · {{ u.email }}</template></small>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="am-u-plats">
                                        <span v-for="p in u.platforms" :key="p.key" class="am-u-plat" :title="`${provider(p.key).short}: ${plural(p.accounts, 'ad account')}`">
                                            <span class="am-u-mark"><BrandMark :provider="p.key" /></span>{{ p.accounts }}
                                        </span>
                                    </div>
                                </td>
                                <td class="text-end num">{{ u.accounts }}</td>
                                <td>
                                    <span v-if="u.attention" class="am-x-pill is-warn">{{ u.attention }} need{{ u.attention === 1 ? 's' : '' }} attention</span>
                                    <span v-else class="am-x-pill is-ok">Working</span>
                                </td>
                                <td class="text-end num">{{ u.leads }}</td>
                                <td class="text-nowrap">{{ u.last_synced_at ? ago(u.last_synced_at) : 'Not yet' }}</td>
                                <td class="text-nowrap">{{ u.since ? formatDate(u.since) : '—' }}</td>
                            </tr>
                            <tr v-if="!data.users.length">
                                <td colspan="7" class="text-center text-muted py-4">{{ filter.provider || filter.search ? 'No one matches.' : 'No agency or agent has connected an ad account yet.' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <CrmPagination v-if="data.meta.last_page > 1" :meta="data.meta" class="mt-2" @change="goPage" />
            </section>
        </template>
    </div>
</template>

<script setup>
/**
 * CRM › Ads › Dashboard for Super Admin (GET /ad-manager/usage): how much the Ads module is used, across every
 * agency and agent — per platform the users, ad accounts and the last 30 days' ad leads, then who uses which
 * platforms (searched, filtered and paged on the server). Super Admin connects no ad accounts of its own.
 */
import { onMounted, reactive, ref, watch } from 'vue';
import http, { errorMessage } from '../../api/http';
import CountUp from '../../components/CountUp.vue';
import CrmPagination from '../../components/CrmPagination.vue';
import BrandMark from './components/BrandMark.vue';
import { formatDate, provider } from './ads';
import { ago, plural } from './components/entry/entry';

const KPIS = [
    { key: 'users', label: 'Users using Ads', icon: 'fa-users', tone: 'g-navy', note: () => 'Agencies and agents with an ad account' },
    { key: 'accounts', label: 'Ad accounts connected', icon: 'fa-plug', tone: 'g-teal', note: () => 'Across Meta, Google Ads and Microsoft' },
    { key: 'attention', label: 'Need attention', icon: 'fa-triangle-exclamation', tone: 'g-amber', note: (t) => (t.attention ? 'Sign-in expired or sync failing' : 'Every account is working') },
    { key: 'leads', label: 'Ad leads · 30 days', icon: 'fa-inbox', tone: 'g-red', note: (t) => `${(t.added || 0).toLocaleString()} added to Leads` },
];

const data = ref(null);
const loadError = ref('');
const loading = ref(false);
const filter = reactive({ provider: null, search: '', page: 1 });
const search = ref('');

const initials = (name) => String(name || '?').trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase() || '?';

let seq = 0;
function load() {
    const mine = ++seq;
    loading.value = true;
    loadError.value = '';
    http.get('/ad-manager/usage', { params: { provider: filter.provider || undefined, search: filter.search || undefined, page: filter.page } })
        .then((res) => { if (mine === seq) data.value = res.data; })
        .catch((e) => { if (mine === seq) loadError.value = errorMessage(e); })
        .finally(() => { if (mine === seq) loading.value = false; });
}

function setProvider(key) {
    filter.provider = key;
    filter.page = 1;
    load();
}
function goPage(page) {
    filter.page = page;
    load();
}

let timer = null;
watch(search, (v) => {
    clearTimeout(timer);
    timer = setTimeout(() => { filter.search = v.trim(); filter.page = 1; load(); }, 300);
});

onMounted(load);
</script>
