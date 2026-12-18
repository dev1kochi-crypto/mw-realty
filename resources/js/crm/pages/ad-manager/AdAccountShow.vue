<template>
    <PlanLockedCard v-if="locked" title="Ads" heading="Unlock Ads" icon="fas fa-rectangle-ad" feature="Ads" plural :locked="locked"
                    description="Run and follow your Meta, Google and Microsoft ads from the CRM, with their lead-form leads coming straight into Leads." />

    <div v-else-if="notReady" class="portal-card am-card am-acc-state">
        <div class="d-flex align-items-center gap-3 mb-3">
            <ProviderLogo :provider="notReady.account?.provider" size="lg" />
            <div class="min-w-0">
                <h1 class="am-head__name">{{ notReady.account?.name || 'Ad account' }}</h1>
                <p class="am-head__info mb-0">{{ notReady.account?.label }}<template v-if="notReady.account?.external_account_id"> · {{ notReady.account.external_account_id }}</template></p>
            </div>
        </div>
        <p class="mb-1"><span class="am-acc-chip is-warn">{{ notReady.account?.state_label || 'Not ready' }}</span></p>
        <p class="text-muted">{{ notReady.message }} Sign in to {{ notReady.account?.short || 'the platform' }} again to see its numbers here.</p>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-primary" :disabled="connecting.busy" @click="connect(notReady.account.provider, { account: notReady.account.id })">
                <i class="fas fa-plug me-1" aria-hidden="true"></i>Reconnect
            </button>
            <RouterLink :to="{ name: 'ad-manager.account', params: { id: route.params.id, section: 'settings' } }" class="btn portal-btn-ghost">
                <i class="fas fa-sliders me-1" aria-hidden="true"></i>Settings
            </RouterLink>
            <RouterLink :to="{ name: 'ad-manager.accounts' }" class="btn portal-btn-ghost">All ad accounts</RouterLink>
        </div>
        <p v-if="connecting.error" class="small text-danger mt-2 mb-0" role="alert">{{ connecting.error }}</p>
        <MsSignInDialog />
    </div>

    <div v-else-if="!data" class="text-center py-5">
        <span v-if="!loadError" class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></span>
        <div v-else class="text-muted">{{ loadError }} <button type="button" class="btn btn-link" @click="load()">Try again</button></div>
    </div>

    <div v-else class="am-acc" :class="{ 'am-busy': loading }" :aria-busy="loading">
        <AccountHead :account="account" :section="data.section" :sections="data.sections" :accounts="data.accounts" :period="data.p"
                     :error="data.error || ''" :loading="loading" @refresh="load(true)" />

        <template v-if="data.section === 'overview'">
            <OverviewSection v-if="!data.error && data.overview" :account="account" :data="data" />
        </template>
        <ReportsSection v-else-if="data.section === 'reports'" :account="account" :data="data" />
        <InsightsSection v-else-if="data.section === 'insights'" :account="account" :data="data" />
        <SettingsSection v-else-if="data.section === 'settings'" :account="account" :data="data" @reload="reload" />
        <MetaManager v-else-if="spec.manager" :data="data" :account="account" :section="data.section" @reload="reload" />
        <SectionTable v-else :data="data" :account="account" :section="data.section" @reload="reload" />
    </div>
</template>

<script setup>
/**
 * One ad account (LeadSnap's ads_account.blade.php): the header with switcher, menu and period, then the
 * section — Overview, Insights & reports, Insights (Google), Settings, or a table / Ads Manager section
 * (SectionTable, MetaManager). Filters, tabs and pages change the address; the page reloads in place,
 * keeping the current view dimmed while the new one loads.
 */
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import http, { errorMessage } from '../../api/http';
import PlanLockedCard from '../../components/PlanLockedCard.vue';
import { planLocked } from '../../utils/planLocked';
import { loadCatalog } from './ads';
import { useAdsConnect } from './useAdsConnect';
import AccountHead from './components/AccountHead.vue';
import ProviderLogo from './components/ProviderLogo.vue';
import MsSignInDialog from './components/MsSignInDialog.vue';
import OverviewSection from './components/account/OverviewSection.vue';
import ReportsSection from './components/account/ReportsSection.vue';
import InsightsSection from './components/account/InsightsSection.vue';
import SettingsSection from './components/account/SettingsSection.vue';
import SectionTable from './components/tables/SectionTable.vue';
import MetaManager from './components/tables/MetaManager.vue';
import { useFlashQuery } from './components/entry/entry';

const route = useRoute();
const router = useRouter();
useFlashQuery(); // ?ok= / ?error= from the platform sign-in → toasts
const { connect, state: connecting } = useAdsConnect();

const data = ref(null);
const loading = ref(false);
const loadError = ref('');
const notReady = ref(null);
const locked = ref(null);

const account = computed(() => data.value?.c || {});
const spec = computed(() => data.value?.spec || data.value?.sections?.[data.value?.section] || {});

let seq = 0;
let skipNext = false; // the address only lost ?refresh=1: nothing new to load
function load(refresh = false) {
    if (route.name !== 'ad-manager.account') return Promise.resolve();
    const id = route.params.id;
    const section = route.params.section || '';
    const { refresh: asked, ...query } = route.query; // ?refresh=1 (Ads Manager's Refresh) reads the platform again once
    const params = { ...query, refresh: (refresh || asked) ? 1 : undefined };
    const mine = ++seq;
    loading.value = true;
    loadError.value = '';
    return loadCatalog()
        .then(() => http.get(`/ad-manager/accounts/${id}${section ? `/${section}` : ''}`, { params }))
        .then((res) => {
            if (mine !== seq) return;
            notReady.value = null;
            locked.value = null;
            data.value = res.data;
            if (asked) {
                skipNext = true;
                router.replace({ query });
            }
        })
        .catch((e) => {
            if (mine !== seq) return;
            locked.value = planLocked(e);
            if (e.response?.status === 409) {
                notReady.value = { message: e.response.data?.message || '', account: e.response.data?.account || null };
                data.value = null;
            } else if (!locked.value) {
                loadError.value = errorMessage(e);
                if (data.value) data.value = null;
            }
        })
        .finally(() => { if (mine === seq) loading.value = false; });
}
const reload = () => load();

onMounted(() => load());
watch(() => [route.name, route.params.id, route.params.section, JSON.stringify(route.query)], (now, before) => {
    if (route.name !== 'ad-manager.account') return;
    if (skipNext) {
        skipNext = false;
        return;
    }
    if (now[1] !== before[1]) notReady.value = null; // another account: start over
    load();
});
</script>
