<template>
    <div class="am-ep">
        <PlanLockedCard v-if="locked" title="Choose ad accounts" heading="Unlock the Ads manager" icon="fas fa-rectangle-ad" feature="Ad accounts" plural :locked="locked"
                        description="Connect your Google Ads, Facebook and Microsoft Advertising accounts and run them from the CRM." />
        <template v-else>
            <div class="am-phead">
                <h1 class="am-h1"><ProviderLogo :provider="key" /> Choose {{ data?.label || provider(key).label }} accounts</h1>
                <RouterLink :to="{ name: 'ad-manager.platform', params: { provider: key } }" class="btn portal-btn-ghost">Cancel</RouterLink>
            </div>
            <p v-if="data" class="am-muted am-lead">
                This sign-in can reach {{ plural(data.accounts.length, 'ad account') }}. Tick the ones to connect; each gets its own dashboard and lead settings.
            </p>

            <div v-if="!data" class="mt-3">
                <div v-if="!loadError" class="text-center py-5"><span class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></span></div>
                <section v-else class="am-box am-box--big">
                    <p class="am-err mt-0" role="alert">{{ loadError }}</p>
                    <div class="am-acts mt-3">
                        <button v-if="expired" type="button" class="btn btn-primary" :disabled="connecting.busy" @click="connect(key)">Sign in again</button>
                        <button v-else type="button" class="btn portal-btn-ghost" @click="load">Try again</button>
                        <RouterLink :to="{ name: 'ad-manager.platform', params: { provider: key } }" class="btn portal-btn-ghost">Back to {{ provider(key).short }}</RouterLink>
                    </div>
                    <p v-if="connecting.error" class="am-err">{{ connecting.error }}</p>
                </section>
            </div>

            <form v-else class="am-box am-box--big mt-3" @submit.prevent="submit">
                <label v-if="open.length > 1" class="am-selall am-muted am-small">
                    <input class="form-check-input" type="checkbox" :checked="picked.length === open.length" :indeterminate.prop="picked.length > 0 && picked.length < open.length"
                           @change="picked = $event.target.checked ? open.map((a) => a.id) : []"> Select all
                </label>
                <fieldset class="am-choose">
                    <legend class="visually-hidden">Ad accounts</legend>
                    <label v-for="a in data.accounts" :key="a.id" :class="{ 'is-taken': taken(a) }">
                        <input v-model="picked" class="form-check-input" type="checkbox" :value="a.id" :disabled="taken(a)">
                        <span>
                            <strong>{{ a.name }}</strong>
                            <span class="am-muted"> {{ a.id }}<template v-if="a.currency"> · {{ a.currency }}</template><template v-if="a.login"> · via manager {{ a.login }}</template></span>
                            <template v-if="taken(a)"> <span class="am-chip is-ok am-small">Already connected</span>
                                <RouterLink :to="{ name: 'ad-manager.account', params: { id: data.connected[a.id] } }" class="am-small">Open</RouterLink></template>
                        </span>
                    </label>
                </fieldset>
                <p v-if="data.limit" class="am-muted am-small"><i class="fas fa-layer-group me-1" aria-hidden="true"></i>{{ limitLine(data.limit, data.short) }}.</p>
                <div v-if="extra > 0" class="am-x-alert mb-3" role="status">
                    <span class="am-x-alert-ic"><i class="fas fa-coins" aria-hidden="true"></i></span>
                    <div v-if="!data.limit.can_spend">
                        <strong>Your plan's {{ data.short }} accounts are all in use.</strong>
                        <div>{{ data.limit.agency ? 'Ask your agency to add more.' : 'Upgrade your plan, or untick ' + plural(extra, 'account') + '.' }}</div>
                    </div>
                    <div v-else>
                        <strong>{{ plural(extra, 'account') }} more than your plan includes: {{ cost.toLocaleString() }} credits</strong>
                        <div>
                            {{ extra }} × {{ data.limit.credits_per_account }} credits, paid once — the {{ extra === 1 ? 'slot stays' : 'slots stay' }} yours if you swap accounts later. You have {{ (data.limit.balance ?? 0).toLocaleString() }} credits.
                            <template v-if="short"> <RouterLink v-if="data.limit.can_buy" :to="{ name: 'credits.index' }">Top up</RouterLink><template v-else-if="data.limit.agency"> Ask your agency to top up.</template></template>
                        </div>
                    </div>
                </div>
                <p v-if="!open.length" class="am-muted mb-0">All of them are already connected.</p>
                <button v-else type="submit" class="btn btn-primary" :disabled="saving || !picked.length || (extra > 0 && (!data.limit.can_spend || short))">
                    <span v-if="saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>{{ extra > 0 && data.limit.can_spend ? `Use ${cost.toLocaleString()} credits and connect` : 'Connect selected' }}
                </button>
            </form>
            <MsSignInDialog />
        </template>
    </div>
</template>

<script setup>
/**
 * CRM › Ads › choose ad accounts (LeadSnap's ads_choose.blade.php): after a sign-in that reaches several
 * ad accounts (?selection= from the sign-in callback), or "Add accounts from this sign-in" (?from=ID),
 * tick the ones to connect. Accounts already connected are shown but cannot be ticked.
 */
import { offerLeadForms } from './offerLeadForms';
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import http, { errorMessage } from '../../api/http';
import PlanLockedCard from '../../components/PlanLockedCard.vue';
import { planLocked } from '../../utils/planLocked';
import { useToast } from '../../composables/useToast';
import { limitLine, provider, report } from './ads';
import { useConfirm } from '../../composables/useConfirm';
import { useAdsConnect } from './useAdsConnect';
import ProviderLogo from './components/ProviderLogo.vue';
import MsSignInDialog from './components/MsSignInDialog.vue';
import { plural } from './components/entry/entry';

const route = useRoute();
const router = useRouter();
const toast = useToast();
const { confirm } = useConfirm();
const { connect, state: connecting } = useAdsConnect();

const key = computed(() => String(route.params.provider));
const data = ref(null);
const loadError = ref('');
const expired = ref(false);
const locked = ref(null);
const picked = ref([]);
const saving = ref(false);

/** The sign-in to choose from: the one that just finished, or an account's. */
const source = () => ({ selection: route.query.selection || undefined, from: route.query.from || undefined });

const taken = (a) => Object.prototype.hasOwnProperty.call(data.value?.connected || {}, a.id);
const open = computed(() => (data.value?.accounts || []).filter((a) => !taken(a)));
/** Ticked accounts past the plan's (and already bought) ones on this platform: each is bought with credits. */
const extra = computed(() => (data.value?.limit ? Math.max(0, picked.value.length - data.value.limit.left) : 0));
const cost = computed(() => extra.value * (data.value?.limit?.credits_per_account || 0));
const short = computed(() => extra.value > 0 && cost.value > (data.value?.limit?.balance ?? 0));   // not enough credits

function load() {
    loadError.value = '';
    expired.value = false;
    return http.get(`/ad-manager/platform/${key.value}/choose`, { params: source() })
        .then((res) => {
            // An empty list comes back from PHP as [] rather than {}.
            data.value = { ...res.data, connected: Array.isArray(res.data.connected) ? {} : res.data.connected };
            picked.value = open.value.length === 1 ? [open.value[0].id] : [];
        })
        .catch((e) => {
            locked.value = planLocked(e);
            expired.value = e.response?.status === 410;
            loadError.value = errorMessage(e);
        });
}

async function submit() {
    if (!picked.value.length) {
        toast.error('Tick at least one ad account.');
        return;
    }
    const buy = extra.value > 0;
    if (buy && !(await confirm({
        title: `Use ${cost.value.toLocaleString()} credits?`,
        message: `${plural(extra.value, `${data.value.short} account`)} more than your plan includes. ${cost.value.toLocaleString()} credits are taken from your balance now, once; the ${extra.value === 1 ? 'slot stays' : 'slots stay'} yours.`,
        confirmText: 'Use credits and connect',
    }))) return;
    saving.value = true;
    const body = { accounts: picked.value, buy, ...source() };
    if (data.value.from) body.from = data.value.from;
    report(http.post(`/ad-manager/platform/${key.value}/choose`, body), toast)
        .then((res) => {
            if (res.open) router.push({ name: 'ad-manager.account', params: { id: res.open } });
            else router.push({ name: 'ad-manager.platform', params: { provider: key.value } });
            // Google: ask, account by account, whether to connect its existing lead forms to the CRM
            if (key.value === 'google') offerLeadForms((res.accounts || []).map((a) => a.id));
        })
        .catch(() => { /* toast shown */ })
        .finally(() => { saving.value = false; });
}

onMounted(load);
// Another sign-in ended while this page was open: show its accounts.
watch(() => [route.query.selection, route.query.from], load);
</script>
