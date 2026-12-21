<template>
    <div class="am-ep">
        <PlanLockedCard v-if="locked" title="Ad accounts" heading="Unlock the Ads manager" icon="fas fa-rectangle-ad" feature="Ad accounts" plural :locked="locked"
                        description="Connect your Google Ads, Facebook and Microsoft Advertising accounts and run them from the CRM." />
        <div v-else class="dl am-x am-xp" :class="`is-${key}`" :style="{ '--pc': look.color, '--pbg': look.bg, '--pfg': look.fg }">
            <RouterLink :to="{ name: 'ad-manager.accounts' }" class="am-xp-back"><i class="fas fa-arrow-left" aria-hidden="true"></i> All platforms</RouterLink>

            <!-- Platform band, in the platform's own colours -->
            <header class="am-xp-band dl-anim">
                <span class="am-xp-band-logo"><BrandMark :provider="key" /></span>
                <div class="am-xp-band-text">
                    <h1 class="am-xp-band-name">{{ data?.label || look.label }}</h1>
                    <div v-if="data && data.accounts.length" class="am-xp-band-stats">
                        <span><strong>{{ counts.ok }}</strong> connected</span>
                        <span v-if="counts.attention"><strong>{{ counts.attention }}</strong> need attention</span>
                    </div>
                    <p v-else class="am-xp-band-sub">Each account is separate: its own sign-in, campaigns, numbers and lead settings.</p>
                </div>
                <div class="am-xp-band-acts">
                    <RouterLink v-if="from" :to="{ name: 'ad-manager.choose', params: { provider: key }, query: { from: from.id } }" class="am-xp-btn is-glass"
                                title="Pick more ad accounts this sign-in can reach, without signing in again"><i class="fas fa-layer-group" aria-hidden="true"></i> Add from this sign-in</RouterLink>
                    <button v-if="data?.configured" type="button" class="am-xp-btn is-white" :disabled="connecting.busy" @click="connect(key)">
                        <i class="fas fa-plus" aria-hidden="true"></i> Connect account
                    </button>
                </div>
            </header>

            <div v-if="data?.limit" class="dl-panel am-x-note mt-3">
                <span class="am-x-note-ic"><i class="fas fa-layer-group" aria-hidden="true"></i></span>
                <p class="dl-sub mb-0">
                    {{ limitLine(data.limit, data.short) }}.
                    <template v-if="data.limit.can_spend && data.limit.left === 0"> When you connect one more, you're asked before any credits are used<template v-if="data.limit.balance !== null"> (you have {{ data.limit.balance.toLocaleString() }})</template>.</template>
                    <template v-if="data.limit.extra"> {{ data.limit.extra }} bought with credits — they stay yours if you swap accounts.</template>
                </p>
            </div>

            <div v-if="connecting.error" class="am-x-alert mt-3" role="alert"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> {{ connecting.error }}</div>

            <div v-if="!data" class="text-center py-5">
                <span v-if="!loadError" class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></span>
                <div v-else class="am-muted">{{ loadError }} <button type="button" class="btn btn-link" @click="load">Try again</button></div>
            </div>

            <section v-else-if="!data.accounts.length" class="dl-panel am-xp-empty dl-anim">
                <span class="am-xp-empty-ic"><BrandMark :provider="key" /></span>
                <h3 class="dl-title serif">No {{ data.label }} account connected yet</h3>
                <p class="dl-sub">Sign in to {{ data.label }}, then pick which of its ad accounts to bring into the CRM. You can connect more later.</p>
                <button v-if="data.configured" type="button" class="am-xp-btn is-brand" :disabled="connecting.busy" @click="connect(key)"><i class="fas fa-plug" aria-hidden="true"></i> Connect account</button>
                <span v-else class="am-x-pill is-off">Not set up on this server yet</span>
            </section>

            <div v-else class="am-xp-list" :class="{ 'am-dim': busy }">
                <article v-for="(c, i) in data.accounts" :key="c.id" class="am-xp-acc dl-anim" :style="{ animationDelay: `${i * 60}ms` }">
                    <div class="am-xp-acc-main">
                        <span class="am-xp-avatar">{{ initials(c.name) }}</span>
                        <div class="am-xp-acc-id">
                            <RouterLink v-if="c.state === 'connected'" :to="{ name: 'ad-manager.account', params: { id: c.id } }" class="am-xp-acc-name">{{ c.name }}</RouterLink>
                            <span v-else class="am-xp-acc-name">{{ c.name || 'Sign-in without an ad account' }}</span>
                            <div class="am-xp-meta">
                                <span v-if="c.external_account_id"><i class="fas fa-hashtag" aria-hidden="true"></i> {{ c.external_account_id }}</span>
                                <span v-if="c.currency"><i class="fas fa-coins" aria-hidden="true"></i> {{ c.currency }}</span>
                                <span><i class="fas fa-rotate" aria-hidden="true"></i> Synced {{ c.last_synced_at ? ago(c.last_synced_at) : 'not yet' }}</span>
                                <span v-if="c.connected_by"><i class="fas fa-user" aria-hidden="true"></i> {{ c.connected_by }}</span>
                            </div>
                        </div>
                        <span class="am-x-pill" :class="statusTone(c)">{{ c.state === 'connected' && c.last_error ? 'Sync problem' : c.state_label }}</span>
                        <div class="am-xp-acc-acts">
                            <RouterLink v-if="c.state === 'connected'" :to="{ name: 'ad-manager.account', params: { id: c.id } }" class="am-xp-btn is-brand">
                                <i class="fas fa-chart-line" aria-hidden="true"></i> Open dashboard
                            </RouterLink>
                            <RouterLink v-if="c.state === 'choose'" :to="{ name: 'ad-manager.choose', params: { provider: key }, query: { from: c.id } }" class="am-xp-btn is-brand">
                                <i class="fas fa-list-check" aria-hidden="true"></i> Choose ad account
                            </RouterLink>
                            <button v-if="data.configured" type="button" class="am-xp-btn is-soft" :disabled="connecting.busy" title="Sign in again" @click="connect(key, { account: c.id })">
                                <i class="fas fa-arrows-rotate" aria-hidden="true"></i> Reconnect
                            </button>
                            <button type="button" class="am-xp-btn is-danger" title="Disconnect" @click="disconnect(c)">
                                <i class="fas fa-link-slash" aria-hidden="true"></i><span class="visually-hidden">Disconnect</span>
                            </button>
                        </div>
                    </div>

                    <div v-if="(c.state === 'connected' && c.last_error) || c.sync_error || expiresSoon(c)" class="am-xp-issues">
                        <p v-if="c.state === 'connected' && c.last_error" role="alert"><i class="fas fa-circle-exclamation" aria-hidden="true"></i> {{ limit(c.last_error, 160) }}</p>
                        <p v-if="c.sync_error" role="alert"><i class="fas fa-circle-exclamation" aria-hidden="true"></i> Lead sync: {{ limit(c.sync_error, 160) }}</p>
                        <p v-if="expiresSoon(c)" class="is-warn"><i class="fas fa-clock" aria-hidden="true"></i> Facebook asks you to sign in again before {{ formatDate(c.expires_at) }}.</p>
                    </div>

                    <!-- Lead delivery: who gets the leads, Pages (Meta); webhooks live in the account's Settings -->
                    <div class="am-xp-leads">
                        <div v-if="data.has_agents" class="am-xp-agent" :class="{ 'is-saving': saving === c.id }">
                            <span class="am-xp-agent-label"><i class="fas fa-user-tie" aria-hidden="true"></i> New ad leads go to</span>
                            <RemoteSelect endpoint="/ad-manager/agent-options" button-class="am-xp-pick" placeholder="The agency's lead assignment rules"
                                          :model-value="c.agent_id ?? null" :initial="c.agent_id ? { id: c.agent_id, name: c.agent } : null"
                                          @update:model-value="saveAgent(c, $event)" />
                        </div>
                        <span v-else-if="c.agent" class="am-xp-tag"><i class="fas fa-user-tie" aria-hidden="true"></i> Ad leads go to {{ c.agent }}</span>
                        <span v-if="c.leads_synced_at" class="am-xp-tag"><i class="fas fa-inbox" aria-hidden="true"></i> Leads checked {{ ago(c.leads_synced_at) }}</span>
                        <span v-if="c.failed_leads > 0" class="am-xp-tag is-warn">
                            <i class="fas fa-triangle-exclamation" aria-hidden="true"></i> {{ plural(c.failed_leads, 'ad lead') }} not added to Leads
                            <RouterLink v-if="c.state === 'connected'" :to="{ name: 'ad-manager.account', params: { id: c.id, section: 'settings' } }">See why</RouterLink>
                        </span>

                        <RouterLink v-if="c.state === 'connected'" :to="{ name: 'ad-manager.import', params: { id: c.id } }" class="am-xp-btn is-soft am-xp-import"
                                    :title="key === 'microsoft' ? 'Microsoft has no API for past leads: upload the CSV you export from Microsoft Advertising' : 'Pick leads from the last 7, 30 or 90 days and add them to Leads'">
                            <i class="fas fa-download" aria-hidden="true"></i> {{ key === 'microsoft' ? 'Import past leads (CSV)' : 'Import past leads' }}
                        </RouterLink>

                        <details v-if="key === 'meta'" class="am-xp-detail">
                            <summary><i class="fas fa-flag" aria-hidden="true"></i> Facebook Pages of this sign-in ({{ c.pages.length }})</summary>
                            <ul v-if="c.pages.length" class="am-list">
                                <li v-for="pg in c.pages" :key="pg.id"><span>{{ pg.name }}</span><span class="am-muted am-small">{{ pg.id }}</span></li>
                            </ul>
                            <p v-else class="am-muted am-small mb-1">This sign-in manages no Facebook Pages, so there are no lead forms to read. Reconnect and allow your Pages.</p>
                            <p class="am-muted am-small mb-0">Pages that send lead-form leads into the CRM are connected in <RouterLink :to="{ name: 'integrations.facebook' }">Integrations › Facebook</RouterLink>.</p>
                        </details>
                    </div>
                </article>
            </div>

            <div v-if="key === 'meta'" class="dl-panel am-x-note mt-3">
                <span class="am-x-note-ic"><i class="fas fa-circle-info" aria-hidden="true"></i></span>
                <p class="dl-sub mb-0">Facebook Pages for lead forms are connected in <RouterLink :to="{ name: 'integrations.facebook' }">Integrations › Facebook</RouterLink>.</p>
            </div>
            <MsSignInDialog />
        </div>
    </div>
</template>

<script setup>
/**
 * CRM › Ads › one platform (LeadSnap's ads_platform.blade.php): its connected ad accounts with state,
 * last sync, who gets their leads, Open / Choose / Reconnect / Disconnect, and the lead delivery details
 * (Meta: the sign-in's Pages; lead form webhooks are in each account's Settings). The sign-in comes back here
 * with ?ok= or ?error=.
 */
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import http, { errorMessage } from '../../api/http';
import PlanLockedCard from '../../components/PlanLockedCard.vue';
import { planLocked } from '../../utils/planLocked';
import { useToast } from '../../composables/useToast';
import { useConfirm } from '../../composables/useConfirm';
import { formatDate, limitLine, provider, report } from './ads';
import { useAdsConnect } from './useAdsConnect';
import BrandMark from './components/BrandMark.vue';
import RemoteSelect from '../../components/RemoteSelect.vue';
import MsSignInDialog from './components/MsSignInDialog.vue';
import { ago, plural, useFlashQuery } from './components/entry/entry';

const route = useRoute();
const toast = useToast();
const { confirm } = useConfirm();
const { connect, state: connecting } = useAdsConnect();
useFlashQuery();

const key = computed(() => String(route.params.provider));
const look = computed(() => provider(key.value));
const data = ref(null);
const loadError = ref('');
const locked = ref(null);
const busy = ref(false);
const saving = ref(null);

/** A working sign-in to add more accounts from. */
const from = computed(() => data.value?.accounts.find((c) => c.state === 'connected') || null);

const limit = (s, n) => (s && s.length > n ? `${s.slice(0, n - 1)}…` : s);
const statusTone = (c) => (c.state === 'connected' && !c.last_error ? 'is-ok' : c.state === 'choose' ? 'is-warn' : 'is-bad');
const expiresSoon = (c) => key.value === 'meta' && c.state === 'connected' && c.expires_at && new Date(c.expires_at).getTime() < Date.now() + 10 * 86400000;
const counts = computed(() => {
    const list = data.value?.accounts || [];
    const ok = list.filter((c) => c.state === 'connected' && !c.last_error).length;
    return { ok, attention: list.length - ok };
});
const initials = (name) => String(name || '?').trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase() || '?';

function load() {
    loadError.value = '';
    busy.value = true;
    return http.get(`/ad-manager/platform/${key.value}`)
        .then((res) => { data.value = res.data; })
        .catch((e) => {
            locked.value = planLocked(e);
            loadError.value = errorMessage(e);
        })
        .finally(() => { busy.value = false; });
}

function saveAgent(c, value) {
    saving.value = c.id;
    if ((value ?? null) === (c.agent_id ?? null)) return;
    report(http.put(`/ad-manager/accounts/${c.id}`, { agent_id: value == null || value === '' ? null : Number(value) }), toast)
        .then((res) => {
            const i = data.value.accounts.findIndex((x) => x.id === c.id);
            if (i >= 0 && res.account) data.value.accounts[i] = { ...data.value.accounts[i], ...res.account };
        })
        .catch(() => { /* toast shown; the select keeps the saved value on the next load */ load(); })
        .finally(() => { saving.value = null; });
}

async function disconnect(c) {
    const name = c.name || data.value.label;
    const ok = await confirm({
        title: `Disconnect ${name}?`,
        message: `The CRM stops showing it and stops receiving its leads. Nothing changes on ${data.value.label}; leads already in the CRM stay.`,
        confirmText: 'Disconnect',
        tone: 'danger',
    });
    if (!ok) return;
    busy.value = true;
    report(http.delete(`/ad-manager/accounts/${c.id}`), toast)
        .then(() => load())
        .catch(() => { busy.value = false; });
}

onMounted(load);
watch(key, () => { data.value = null; load(); });
// A sign-in that ended while this page was open comes back here with ?ok= / ?error=: show its accounts.
watch(() => route.query.ok || route.query.error, (now) => { if (now) load(); });
</script>
