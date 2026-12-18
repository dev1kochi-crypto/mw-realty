<template>
    <div class="am-ep">
        <PlanLockedCard v-if="locked" title="Ad accounts" heading="Unlock the Ads manager" icon="fas fa-rectangle-ad" feature="Ad accounts" plural :locked="locked"
                        description="Connect your Google Ads, Facebook & Instagram and Microsoft Advertising accounts and run them from the CRM." />
        <template v-else>
            <div class="am-phead">
                <h1 class="am-h1"><ProviderLogo :provider="key" /> {{ data?.label || provider(key).label }}</h1>
                <div class="am-acts">
                    <RouterLink :to="{ name: 'ad-manager.accounts' }" class="btn portal-btn-ghost">All platforms</RouterLink>
                    <RouterLink v-if="from" :to="{ name: 'ad-manager.choose', params: { provider: key }, query: { from: from.id } }" class="btn portal-btn-ghost"
                                title="Pick more ad accounts this sign-in can reach, without signing in again">Add accounts from this sign-in</RouterLink>
                    <button v-if="data?.configured" type="button" class="btn btn-primary" :disabled="connecting.busy" @click="connect(key)">Connect account</button>
                </div>
            </div>
            <p class="am-muted am-lead">Every connected account is separate: its own sign-in, campaigns, numbers and lead settings. Sign in with another login to add accounts it manages.</p>

            <p v-if="connecting.error" class="am-err" role="alert">{{ connecting.error }}</p>

            <div v-if="!data" class="text-center py-5">
                <span v-if="!loadError" class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></span>
                <div v-else class="am-muted">{{ loadError }} <button type="button" class="btn btn-link" @click="load">Try again</button></div>
            </div>

            <section v-else-if="!data.accounts.length" class="am-box am-box--big mt-3">
                <h3>No {{ data.label }} account connected yet</h3>
                <p class="am-muted">Sign in to {{ data.label }}, then pick which of its ad accounts to bring into the CRM. You can connect more later.</p>
                <button v-if="data.configured" type="button" class="btn btn-primary" :disabled="connecting.busy" @click="connect(key)">Connect account</button>
                <span v-else class="am-chip is-no">Not set up on this server yet</span>
            </section>

            <div v-else class="am-box am-box--tbl am-tbl mt-3" :class="{ 'am-dim': busy }">
                <table>
                    <thead>
                        <tr><th>Account</th><th>Account ID</th><th>Currency</th><th>Status</th><th>Last synced</th><th><span class="visually-hidden">Actions</span></th></tr>
                    </thead>
                    <tbody>
                        <template v-for="c in data.accounts" :key="c.id">
                            <tr>
                                <td>
                                    <RouterLink v-if="c.state === 'connected'" :to="{ name: 'ad-manager.account', params: { id: c.id } }"><strong>{{ c.name }}</strong></RouterLink>
                                    <strong v-else>{{ c.name || 'Sign-in without an ad account' }}</strong>
                                    <div v-if="c.agent" class="am-muted am-small">Ad leads go to {{ c.agent }}</div>
                                    <div v-if="c.connected_by" class="am-muted am-small">Connected by {{ c.connected_by }}</div>
                                </td>
                                <td>{{ c.external_account_id || '—' }}</td>
                                <td>{{ c.currency || '—' }}</td>
                                <td>
                                    <span class="am-chip" :class="c.state === 'connected' && !c.last_error ? 'is-ok' : 'is-no'">{{ c.state === 'connected' && c.last_error ? 'Sync problem' : c.state_label }}</span>
                                    <div v-if="c.state === 'connected' && c.last_error" class="am-muted am-small" role="alert">{{ limit(c.last_error, 120) }}</div>
                                    <div v-if="expiresSoon(c)" class="am-muted am-small">Facebook asks you to sign in again before {{ formatDate(c.expires_at) }}.</div>
                                </td>
                                <td class="text-nowrap">{{ c.last_synced_at ? ago(c.last_synced_at) : 'Not yet' }}</td>
                                <td>
                                    <div class="am-row-acts">
                                        <RouterLink v-if="c.state === 'connected'" :to="{ name: 'ad-manager.account', params: { id: c.id } }" class="btn btn-sm btn-primary">Open dashboard</RouterLink>
                                        <RouterLink v-if="c.state === 'choose'" :to="{ name: 'ad-manager.choose', params: { provider: key }, query: { from: c.id } }" class="btn btn-sm btn-primary">Choose ad account</RouterLink>
                                        <button v-if="data.configured" type="button" class="btn btn-sm portal-btn-ghost" :disabled="connecting.busy" @click="connect(key, { account: c.id })">Reconnect</button>
                                        <button type="button" class="btn btn-sm portal-btn-ghost" @click="disconnect(c)">Disconnect</button>
                                    </div>
                                </td>
                            </tr>
                            <!-- Lead delivery: who gets the leads, Pages (Meta) or the lead form webhook (Google / Microsoft) -->
                            <tr class="am-sub">
                                <td colspan="6">
                                    <div class="am-sub__in">
                                        <div v-if="data.agents.length" class="am-sub__agent">
                                            <label :for="`am-agent-${c.id}`" class="fw-semibold">New ad leads go to</label>
                                            <select :id="`am-agent-${c.id}`" class="form-select form-select-sm" :value="c.agent_id ?? ''" :disabled="saving === c.id" @change="saveAgent(c, $event.target.value)">
                                                <option value="">The agency's lead assignment rules</option>
                                                <option v-for="a in data.agents" :key="a.id" :value="a.id">{{ a.name }}</option>
                                            </select>
                                        </div>
                                        <span v-if="c.leads_synced_at" class="am-muted am-small">Leads checked {{ ago(c.leads_synced_at) }}</span>
                                        <span v-if="c.failed_leads > 0" class="am-warn">
                                            {{ plural(c.failed_leads, 'ad lead') }} not added to Leads
                                            <RouterLink v-if="c.state === 'connected'" :to="{ name: 'ad-manager.account', params: { id: c.id, section: 'settings' } }" class="ms-1">See why</RouterLink>
                                        </span>
                                        <span v-if="c.sync_error" class="am-muted am-small" role="alert">Lead sync: {{ limit(c.sync_error, 160) }}</span>

                                        <details v-if="key === 'meta'" class="am-detail">
                                            <summary>Facebook Pages of this sign-in ({{ c.pages.length }})</summary>
                                            <ul v-if="c.pages.length" class="am-list">
                                                <li v-for="pg in c.pages" :key="pg.id"><span>{{ pg.name }}</span><span class="am-muted am-small">{{ pg.id }}</span></li>
                                            </ul>
                                            <p v-else class="am-muted am-small mb-1">This sign-in manages no Facebook Pages, so there are no lead forms to read. Reconnect and allow your Pages.</p>
                                            <p class="am-muted am-small mb-0">Pages that send lead-form leads into the CRM are connected in <RouterLink :to="{ name: 'integrations.facebook' }">Integrations › Facebook</RouterLink>.</p>
                                        </details>
                                        <details v-else-if="c.webhook_url" class="am-detail">
                                            <summary>Lead form webhook</summary>
                                            <p v-if="key === 'google'" class="am-muted am-small mt-2 mb-0">
                                                Lead forms made in the CRM send their leads here by themselves. For other forms, open the <strong>lead form asset</strong> in Google Ads →
                                                <strong>Lead delivery options</strong> → webhook integration, and paste this account's URL and key. <strong>Send test data</strong> shows up in the account's settings (it is not added to Leads).
                                            </p>
                                            <p v-else class="am-muted am-small mt-2 mb-0">
                                                Microsoft Advertising sends each lead form submission to the CRM. In Microsoft Advertising, open the <strong>lead form</strong> asset → lead delivery → <strong>webhook</strong>, and paste this URL.
                                            </p>
                                            <div class="am-hook">
                                                <label>Webhook URL
                                                    <span class="input-group input-group-sm">
                                                        <input class="form-control" readonly :value="c.webhook_url" @focus="$event.target.select()">
                                                        <button type="button" class="btn portal-btn-ghost" @click="copyText(c.webhook_url, 'Webhook URL')">Copy</button>
                                                    </span>
                                                </label>
                                                <label v-if="key === 'google'">Key
                                                    <span class="input-group input-group-sm">
                                                        <input class="form-control" readonly :value="hookKey(c)" @focus="$event.target.select()">
                                                        <button type="button" class="btn portal-btn-ghost" @click="copyText(hookKey(c), 'Key')">Copy</button>
                                                    </span>
                                                </label>
                                            </div>
                                        </details>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <p class="am-muted am-lead mt-3">Facebook Pages for lead forms are connected in <RouterLink :to="{ name: 'integrations.facebook' }">Integrations › Facebook</RouterLink>.</p>
            <MsSignInDialog />
        </template>
    </div>
</template>

<script setup>
/**
 * CRM › Ads › one platform (LeadSnap's ads_platform.blade.php): its connected ad accounts with state,
 * last sync, who gets their leads, Open / Choose / Reconnect / Disconnect, and the lead delivery details
 * (Meta: the sign-in's Pages; Google / Microsoft: the lead form webhook). The sign-in comes back here
 * with ?ok= or ?error=.
 */
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import http, { errorMessage } from '../../api/http';
import PlanLockedCard from '../../components/PlanLockedCard.vue';
import { planLocked } from '../../utils/planLocked';
import { useToast } from '../../composables/useToast';
import { useConfirm } from '../../composables/useConfirm';
import { formatDate, provider, report } from './ads';
import { useAdsConnect } from './useAdsConnect';
import ProviderLogo from './components/ProviderLogo.vue';
import MsSignInDialog from './components/MsSignInDialog.vue';
import { ago, copyText, plural, useFlashQuery } from './components/entry/entry';

const route = useRoute();
const toast = useToast();
const { confirm } = useConfirm();
const { connect, state: connecting } = useAdsConnect();
useFlashQuery();

const key = computed(() => String(route.params.provider));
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
const hookKey = (c) => String(c.webhook_url || '').split('/').pop();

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
    report(http.put(`/ad-manager/accounts/${c.id}`, { agent_id: value === '' ? null : Number(value) }), toast)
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
