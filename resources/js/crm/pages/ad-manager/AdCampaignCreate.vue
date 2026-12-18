<template>
    <div class="am-new">
        <div v-if="loading" class="text-center py-5"><span class="spinner-border text-primary"></span></div>

        <div v-else-if="noAccounts" class="portal-card am-bsec am-new-empty">
            <i class="fas fa-rectangle-ad am-new-empty__icon"></i>
            <h3>Connect an ad account first</h3>
            <p class="am-b-help">New campaigns are made on a connected Meta, Google Ads or Microsoft Advertising account.</p>
            <div><RouterLink class="btn btn-primary" :to="{ name: 'ad-manager.accounts' }">Go to Ad accounts</RouterLink></div>
        </div>

        <div v-else-if="loadError" class="portal-card am-bsec">
            <p class="mb-0">{{ loadError }} <button type="button" class="btn btn-link p-0" @click="load">Try again</button></p>
        </div>

        <template v-else-if="data">
            <div class="am-new-head">
                <h1 class="am-new-title"><ProviderLogo :provider="data.c.provider" size="sm" /> {{ data.flow === 'meta' ? 'Create' : 'New campaign' }}</h1>
                <div class="am-new-switch">
                    <label class="visually-hidden" for="am-new-acc">Ad account</label>
                    <select id="am-new-acc" class="form-select" :value="data.c.id" @change="switchAccount(Number($event.target.value))">
                        <optgroup v-for="g in groups" :key="g.provider" :label="g.label">
                            <option v-for="a in g.accounts" :key="a.id" :value="a.id">{{ a.display }}</option>
                        </optgroup>
                    </select>
                </div>
            </div>
            <p v-if="data.flow === 'quick'" class="am-b-help am-new-sub">
                Creates the campaign with its ad, all <strong>paused</strong>, so nothing is spent until you click Enable on the Campaigns page.
                · <RouterLink :to="campaignsRoute">Back to campaigns</RouterLink>
            </p>
            <p v-else class="am-b-help am-new-sub">
                {{ data.c.short }} · {{ data.c.display }}<template v-if="data.c.currency"> · amounts in {{ data.c.currency }}</template>
                · <RouterLink :to="campaignsRoute">Cancel</RouterLink>
            </p>

            <ul v-if="problems.length" class="portal-card am-bsec am-new-err" role="alert">
                <li v-for="(m, i) in problems" :key="i">{{ m }}</li>
            </ul>

            <component :is="builder" :key="loadKey" :data="data" :catalog="catalog.data" :errors="errors" :failure="failure" :busy="busy"
                       @submit="submit" @switch="switchAccount" />
        </template>
    </div>
</template>

<script setup>
/**
 * Ads › New campaign (LeadSnap's /ads/campaigns/new): the account's builder — Google Ads' step builder, Meta's
 * Campaign › Ad set › Ad flow, or the quick form for Microsoft Advertising — with Save as draft and Publish.
 * ?account= picks the ad account, ?draft= continues a saved draft.
 */
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import http, { errorMessage } from '../../api/http';
import { useToast } from '../../composables/useToast';
import { catalog, loadCatalog, provider } from './ads';
import ProviderLogo from './components/ProviderLogo.vue';
import { toFormData } from './components/builder/builder';
import GoogleBuilder from './components/builder/GoogleBuilder.vue';
import MetaBuilder from './components/builder/MetaBuilder.vue';
import QuickBuilder from './components/builder/QuickBuilder.vue';

const route = useRoute();
const router = useRouter();
const toast = useToast();

const data = ref(null);
const loading = ref(true);
const loadError = ref('');
const noAccounts = ref(false);
const loadKey = ref(0);
const busy = ref(false);
const errors = ref(null);
const failure = ref('');

const builder = computed(() => ({ google: GoogleBuilder, meta: MetaBuilder }[data.value?.flow] || QuickBuilder));
const campaignsRoute = computed(() => ({ name: 'ad-manager.account', params: { id: data.value.c.id, section: 'campaigns' } }));
const groups = computed(() => {
    const out = {};
    (data.value?.ready || []).forEach((a) => {
        out[a.provider] ??= { provider: a.provider, label: a.short || provider(a.provider).short, accounts: [] };
        out[a.provider].accounts.push(a);
    });
    return Object.values(out);
});
// every message to fix, like LeadSnap's error card at the top
const problems = computed(() => [...(failure.value ? [failure.value] : []), ...Object.values(errors.value || {}).flat()]);

async function load() {
    loading.value = true;
    loadError.value = '';
    noAccounts.value = false;
    errors.value = null;
    failure.value = '';
    try {
        const params = {};
        if (route.query.account) params.account = route.query.account;
        if (route.query.draft) params.draft = route.query.draft;
        const [, res] = await Promise.all([loadCatalog(), http.get('/ad-manager/campaigns/new', { params })]);
        data.value = res.data;
        loadKey.value++;
    } catch (e) {
        if (e.response?.status === 404 && e.response?.data?.success === false) noAccounts.value = true;
        else loadError.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}
watch(() => [route.query.account, route.query.draft], load, { immediate: true });

function switchAccount(id) {
    if (id && id !== data.value?.c.id) router.push({ name: 'ad-manager.new', query: { account: id } });
}

async function submit({ fields, files, draft }) {
    busy.value = true;
    errors.value = null;
    failure.value = '';
    const extra = { ...(draft ? { save_draft: 1 } : {}), ...(data.value.draft ? { draft_id: data.value.draft.id } : {}) };
    try {
        const res = await http.post('/ad-manager/campaigns', toFormData({ ...fields, ...extra }, files), { headers: { 'Content-Type': 'multipart/form-data' } });
        const out = res.data || {};
        if (out.message) toast.success(out.message);
        if (out.error) toast.error(out.error);
        const id = out.account || data.value.c.id;
        if (draft) {
            // Google / Microsoft: the Drafts view; Meta: the "In draft" rows of Ads Manager's Campaigns (Drafts chip)
            const query = data.value.c.provider === 'meta' ? { show: 'drafts' } : { view: 'drafts' };
            router.push({ name: 'ad-manager.account', params: { id, section: 'campaigns' }, query });
        } else if (out.campaign_id) {
            router.push({ name: 'ad-manager.campaign', params: { id, campaign: out.campaign_id } });
        } else {
            router.push({ name: 'ad-manager.account', params: { id, section: 'campaigns' } });
        }
    } catch (e) {
        const body = e.response?.data || {};
        if (e.response?.status === 422 && body.errors) {
            errors.value = body.errors;
            toast.error(errorMessage(e));
        } else {
            failure.value = body.message || errorMessage(e);
            toast.error(failure.value);
        }
        window.scrollTo({ top: 0, behavior: 'smooth' });
    } finally {
        busy.value = false;
    }
}
</script>
