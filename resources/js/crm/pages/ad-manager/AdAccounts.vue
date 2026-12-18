<template>
    <div class="am-ep">
        <PlanLockedCard v-if="locked" title="Ad accounts" heading="Unlock the Ads manager" icon="fas fa-rectangle-ad" feature="Ad accounts" plural :locked="locked"
                        description="Connect your Google Ads, Facebook & Instagram and Microsoft Advertising accounts and run them from the CRM." />
        <template v-else>
            <div class="am-top">
                <div>
                    <h1 class="am-h1">Ad accounts</h1>
                    <p class="am-muted am-lead">Connect as many Google, Facebook &amp; Instagram and Microsoft ad accounts as you run. Each one gets its own dashboard; you keep paying each platform directly.</p>
                </div>
            </div>

            <p v-if="connecting.error" class="am-err" role="alert">{{ connecting.error }}</p>

            <div v-if="!data" class="text-center py-5">
                <span v-if="!loadError" class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></span>
                <div v-else class="am-muted">{{ loadError }} <button type="button" class="btn btn-link" @click="load">Try again</button></div>
            </div>
            <template v-else>
                <div v-if="data.failed_leads > 0" class="am-box am-warnbox" role="status">
                    {{ plural(data.failed_leads, 'ad lead') }} from the last 30 days {{ data.failed_leads === 1 ? 'was' : 'were' }} not added to Leads.
                    Open the platform, then the account's settings, to see why and import {{ data.failed_leads === 1 ? 'it' : 'them' }} again.
                </div>

                <div class="am-cards">
                    <section v-for="p in data.platforms" :key="p.key" class="am-box am-box--big am-acard">
                        <div class="am-acard__hd"><ProviderLogo :provider="p.key" /><div><h3>{{ p.label }}</h3></div></div>
                        <div class="am-count">{{ connectedCount(p) }}<small>{{ connectedCount(p) === 1 ? 'account connected' : 'accounts connected' }}</small></div>
                        <div v-if="attention(p)" class="am-warn" role="status">
                            {{ attention(p) }} {{ attention(p) === 1 ? 'needs' : 'need' }} attention<template v-if="reconnect(p)"> ({{ reconnect(p) }} {{ reconnect(p) === 1 ? 'needs' : 'need' }} reconnecting)</template>
                        </div>
                        <div class="am-acard__acts">
                            <button v-if="p.configured" type="button" class="btn btn-primary" :disabled="connecting.busy" @click="connect(p.key)">Connect account</button>
                            <span v-else class="am-chip is-no">Not set up on this server yet</span>
                            <RouterLink :to="{ name: 'ad-manager.platform', params: { provider: p.key } }" class="btn portal-btn-ghost">View accounts</RouterLink>
                        </div>
                    </section>
                </div>

                <p class="am-muted am-lead mt-3">
                    Facebook Pages for lead forms are connected in <RouterLink :to="{ name: 'integrations.facebook' }">Integrations › Facebook</RouterLink>.
                    Here you connect ad accounts: their campaigns, numbers and the leads of their lead forms.
                </p>
            </template>
            <MsSignInDialog />
        </template>
    </div>
</template>

<script setup>
/**
 * CRM › Ads › Ad accounts (LeadSnap's ads.blade.php): one card per platform with how many of its ad
 * accounts are connected, which need attention, Connect and View accounts (GET /ad-manager/accounts).
 */
import { onMounted, ref } from 'vue';
import http, { errorMessage } from '../../api/http';
import PlanLockedCard from '../../components/PlanLockedCard.vue';
import { planLocked } from '../../utils/planLocked';
import { provider } from './ads';
import { useAdsConnect } from './useAdsConnect';
import ProviderLogo from './components/ProviderLogo.vue';
import MsSignInDialog from './components/MsSignInDialog.vue';
import { plural, useFlashQuery } from './components/entry/entry';

const { connect, state: connecting } = useAdsConnect();
useFlashQuery();

const data = ref(null);
const loadError = ref('');
const locked = ref(null);

const connectedCount = (p) => p.accounts.filter((a) => a.external_account_id).length;
const attention = (p) => p.accounts.filter((a) => a.state !== 'connected').length;
const reconnect = (p) => p.accounts.filter((a) => a.state === 'needs_reconnect').length;

function load() {
    loadError.value = '';
    return http.get('/ad-manager/accounts')
        .then((res) => { data.value = res.data; })
        .catch((e) => {
            locked.value = planLocked(e);
            loadError.value = errorMessage(e);
        });
}

onMounted(load);
</script>
