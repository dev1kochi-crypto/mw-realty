<template>
    <div class="am-ep">
        <PlanLockedCard v-if="locked" title="Ad accounts" heading="Unlock the Ads manager" icon="fas fa-rectangle-ad" feature="Ad accounts" plural :locked="locked"
                        description="Connect your Google Ads, Facebook & Instagram and Microsoft Advertising accounts and run them from the CRM." />
        <div v-else class="dl am-x">
            <div class="am-x-head">
                <div>
                    <div class="portal-section-title mb-0">Ad accounts</div>
                    <p class="am-x-head-sub">Connect as many Google, Facebook &amp; Instagram and Microsoft ad accounts as you run. Each one gets its own dashboard; you keep paying each platform directly.</p>
                </div>
                <RouterLink :to="{ name: 'ad-manager.dashboard' }" class="btn portal-btn-ghost"><i class="fas fa-chart-line me-1" aria-hidden="true"></i>Ads dashboard</RouterLink>
            </div>

            <div v-if="connecting.error" class="alert alert-danger" role="alert">{{ connecting.error }}</div>

            <div v-if="!data" class="text-center py-5">
                <span v-if="!loadError" class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></span>
                <div v-else class="text-muted">{{ loadError }} <button type="button" class="btn btn-link" @click="load">Try again</button></div>
            </div>
            <template v-else>
                <div v-if="data.failed_leads > 0" class="am-x-alert dl-anim" role="status">
                    <span class="am-x-alert-ic"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i></span>
                    <div>
                        <strong>{{ plural(data.failed_leads, 'ad lead') }} from the last 30 days {{ data.failed_leads === 1 ? 'was' : 'were' }} not added to Leads.</strong>
                        <div>Open the platform, then the account's settings, to see why and import {{ data.failed_leads === 1 ? 'it' : 'them' }} again.</div>
                    </div>
                </div>

                <!-- ============ One card per platform ============ -->
                <div class="row">
                    <div v-for="(p, i) in data.platforms" :key="p.key" class="col-md-6 col-xl-4">
                        <section class="am-x-pcard dl-anim" :class="`is-${p.key}`" :style="{ '--pc': provider(p.key).color, '--pbg': provider(p.key).bg, animationDelay: `${i * 70}ms` }">
                            <div class="am-x-pcard-band">
                                <span class="am-x-pcard-logo"><i :class="provider(p.key).icon" aria-hidden="true"></i></span>
                                <div class="min-w-0">
                                    <h3 class="am-x-pcard-name">{{ p.label }}</h3>
                                    <span class="am-x-pcard-short">{{ provider(p.key).short }}</span>
                                </div>
                                <span class="am-x-pill" :class="p.configured ? (attention(p) ? 'is-warn' : connectedCount(p) ? 'is-ok' : 'is-off') : 'is-bad'">
                                    {{ !p.configured ? 'Not set up' : attention(p) ? 'Needs attention' : connectedCount(p) ? 'Connected' : 'Not connected' }}
                                </span>
                            </div>

                            <div class="am-x-pcard-body">
                                <div class="am-x-pcard-stats">
                                    <div><span class="num"><CountUp :to="connectedCount(p)" /></span><small>Connected</small></div>
                                    <div><span class="num" :class="{ 'am-x-warn': attention(p) }"><CountUp :to="attention(p)" /></span><small>Need attention</small></div>
                                    <div><span class="num"><CountUp :to="reconnect(p)" /></span><small>To reconnect</small></div>
                                </div>

                                <ul v-if="p.accounts.length" class="am-x-acc">
                                    <li v-for="a in p.accounts.slice(0, 3)" :key="a.id">
                                        <span class="am-x-dot" :class="a.state === 'connected' ? 'is-ok' : 'is-warn'" aria-hidden="true"></span>
                                        <RouterLink v-if="a.state === 'connected'" :to="{ name: 'ad-manager.account', params: { id: a.id } }" class="text-truncate">{{ a.name || a.external_account_id }}</RouterLink>
                                        <span v-else class="text-truncate">{{ a.name || 'Account not chosen yet' }}</span>
                                        <small>{{ a.state === 'connected' ? a.currency : a.state_label }}</small>
                                    </li>
                                    <li v-if="p.accounts.length > 3" class="am-x-acc-more">+ {{ p.accounts.length - 3 }} more</li>
                                </ul>
                                <p v-else class="am-x-pcard-empty">
                                    <i class="far fa-circle-dot me-1" aria-hidden="true"></i>
                                    {{ p.configured ? 'No account connected yet. Sign in with ' + provider(p.key).short.replace(' Ads', '') + ' to add one.' : 'This platform is not set up on this server yet.' }}
                                </p>
                            </div>

                            <div class="am-x-pcard-foot">
                                <button v-if="p.configured" type="button" class="btn am-x-btn" :disabled="connecting.busy" @click="connect(p.key)">
                                    <i class="fas fa-plus me-1" aria-hidden="true"></i>Connect account
                                </button>
                                <RouterLink :to="{ name: 'ad-manager.platform', params: { provider: p.key } }" class="dl-link ms-auto">
                                    {{ p.accounts.length ? 'Manage accounts' : 'View accounts' }} <i class="fas fa-arrow-right"></i>
                                </RouterLink>
                            </div>
                        </section>
                    </div>
                </div>

                <!-- ============ Pages vs ad accounts ============ -->
                <div class="dl-panel am-x-note mt-3 dl-anim">
                    <span class="am-x-note-ic"><i class="fab fa-facebook-f" aria-hidden="true"></i></span>
                    <div>
                        <h6 class="dl-title serif">Facebook Pages are connected in Integrations</h6>
                        <p class="dl-sub mb-0">
                            Pages for lead forms are connected in <RouterLink :to="{ name: 'integrations.facebook' }">Integrations › Facebook</RouterLink>.
                            Here you connect ad accounts: their campaigns, numbers and the leads of their lead forms.
                        </p>
                    </div>
                </div>
            </template>
            <MsSignInDialog />
        </div>
    </div>
</template>

<script setup>
/**
 * CRM › Ads › Ad accounts (LeadSnap's ads.blade.php) with the CRM Dashboard's cards (styles/dashboard.css
 * .dl-*): one card per platform with how many of its ad accounts are connected, which need attention,
 * the first few accounts, Connect and Manage (GET /ad-manager/accounts).
 */
import { onMounted, ref } from 'vue';
import http, { errorMessage } from '../../api/http';
import PlanLockedCard from '../../components/PlanLockedCard.vue';
import CountUp from '../../components/CountUp.vue';
import { planLocked } from '../../utils/planLocked';
import { provider } from './ads';
import { useAdsConnect } from './useAdsConnect';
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
