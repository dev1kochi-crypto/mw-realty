<template>
    <div>
        <!-- Meta: the ad account as set up in Meta -->
        <section v-if="data.accountInfo" class="portal-card am-card mt-3">
            <div class="am-card__head"><div><h3 class="am-card__title">Ad account</h3><p class="am-card__sub">As set up in Meta</p></div></div>
            <dl class="am-acc-dl">
                <dt>Account name</dt><dd>{{ info.name }}</dd>
                <dt>Account ID</dt><dd>{{ info.id }}</dd>
                <dt>Status</dt><dd><span class="am-acc-dot" :class="{ 'is-on': info.active }" aria-hidden="true"></span> {{ info.status }}</dd>
                <dt>Currency</dt><dd>{{ info.currency }}</dd>
                <dt>Time zone</dt><dd>{{ info.time_zone }}</dd>
                <template v-if="info.business"><dt>Business portfolio</dt><dd>{{ info.business }}</dd></template>
                <template v-if="info.min_daily_budget !== null && info.min_daily_budget !== undefined"><dt>Minimum daily budget</dt><dd>{{ fmt(info.min_daily_budget, 'money', info.currency) }}</dd></template>
                <template v-if="info.created"><dt>Created</dt><dd>{{ info.created }}</dd></template>
            </dl>
            <p class="small text-muted mb-0">The account name, currency and time zone are changed in Meta's ad account settings.</p>
        </section>

        <div class="am-grid2">
            <!-- Lead destination -->
            <section class="portal-card am-card">
                <h3 class="am-card__title mb-1">Lead destination</h3>
                <template v-if="data.has_agents">
                    <p class="small text-muted">Leads from this account's lead-form ads are added to Leads and given to this agent.</p>
                    <form class="am-acc-inline flex-wrap" @submit.prevent="saveAgent">
                        <label class="small fw-semibold w-100" for="am-acc-agent">New ad leads go to</label>
                        <RemoteSelect id="am-acc-agent" v-model="agentId" endpoint="/ad-manager/agent-options" class="am-acc-agent" button-class="form-select-sm"
                                      placeholder="No set agent (your lead assignment rules decide)"
                                      :initial="account.agent_id ? { id: account.agent_id, name: account.agent } : null" />
                        <button type="submit" class="btn btn-sm btn-primary" :disabled="saving">Save</button>
                    </form>
                </template>
                <p v-else class="small text-muted mb-0">Leads from this account's lead-form ads are added to your Leads.</p>
            </section>

            <!-- Connection -->
            <section class="portal-card am-card">
                <h3 class="am-card__title mb-2">Connection</h3>
                <p class="mb-2">
                    <span class="am-acc-chip" :class="account.state === 'connected' && !account.last_error ? 'is-ok' : 'is-no'">{{ account.state_label }}</span>
                    <span class="small text-muted ms-2">{{ account.last_synced_at ? `Last synced ${timeAgo(account.last_synced_at)}` : 'Not synced yet' }}</span>
                </p>
                <p v-if="account.last_error" class="alert alert-danger small py-2" role="alert">Last sync failed: {{ account.last_error }}</p>
                <div class="d-flex flex-wrap gap-2">
                    <button v-if="configured" type="button" class="btn btn-sm portal-btn-ghost" :disabled="connecting.busy" @click="connect(account.provider, { account: account.id })">
                        <i class="fas fa-plug me-1" aria-hidden="true"></i>Reconnect
                    </button>
                    <button type="button" class="btn btn-sm portal-btn-ghost text-danger" :disabled="busy" @click="disconnect">
                        <i class="fas fa-link-slash me-1" aria-hidden="true"></i>Disconnect
                    </button>
                </div>
                <p v-if="connecting.error" class="small text-danger mt-2 mb-0" role="alert">{{ connecting.error }}</p>
            </section>
        </div>

        <!-- Meta: Facebook Pages (lead forms) are connected in Integrations -->
        <section v-if="account.provider === 'meta'" class="portal-card am-card mt-3">
            <div class="am-card__head">
                <div><h3 class="am-card__title">Facebook Pages</h3><p class="am-card__sub">The Pages whose lead forms send leads to the CRM</p></div>
                <RouterLink :to="{ name: 'integrations.facebook' }" class="btn btn-sm portal-btn-ghost"><i class="fab fa-facebook me-1" aria-hidden="true"></i>Integrations › Facebook</RouterLink>
            </div>
            <p class="small text-muted">Pages are connected in <RouterLink :to="{ name: 'integrations.facebook' }">Integrations › Facebook</RouterLink>, not here. This screen connects the ad account only.</p>
            <ul v-if="(data.pages || []).length" class="am-acc-list">
                <li v-for="pg in data.pages" :key="pg.id"><span>{{ pg.page_name }}</span><span class="small text-muted">{{ pg.page_id }}</span></li>
            </ul>
            <p v-else class="small text-muted mb-0">No Facebook Pages connected yet.</p>
        </section>

        <!-- Leads from lead-form ads -->
        <section class="portal-card am-card mt-3">
            <div class="am-acc-bar">
                <h3 class="am-card__title m-0">Leads from lead-form ads</h3>
                <RouterLink :to="{ name: 'ad-manager.import', params: { id: account.id } }" class="btn btn-sm btn-primary">
                    <i class="fas fa-download me-1" aria-hidden="true"></i>{{ account.provider === 'microsoft' ? 'Import leads from a file' : 'Import existing leads' }}
                </RouterLink>
            </div>

            <template v-if="['meta', 'google'].includes(account.provider)">
                <p class="small text-muted">
                    New leads come into Leads by themselves as people submit your forms. Leads from before you connected are brought in with <strong>Import existing leads</strong>, where you pick which ones.
                    The same person from the same ad is skipped as a duplicate; from a different ad they become a new lead.
                </p>

                <h4 class="am-acc-h4">Instant delivery</h4>
                <p v-if="data.leadDeliveryError" class="alert alert-danger small py-2" role="alert">Could not check: {{ data.leadDeliveryError }}</p>
                <p v-else-if="!delivery.length" class="small text-muted">
                    <template v-if="account.provider === 'meta'">This sign-in manages no Facebook Pages, so there are no lead forms to read. Reconnect and allow your Pages, and connect them in
                        <RouterLink :to="{ name: 'integrations.facebook' }">Integrations › Facebook</RouterLink>.</template>
                    <template v-else>No lead forms in this account yet. Lead forms made with New campaign in the CRM send their leads here from the start.</template>
                </p>
                <template v-else>
                    <p class="small mb-2">
                        <span class="am-acc-chip" :class="on === delivery.length ? 'is-ok' : 'is-no'">{{ on }} of {{ delivery.length }} {{ what[delivery.length === 1 ? 0 : 1] }} on</span>
                        <span v-if="account.provider === 'meta'" class="text-muted ms-1">{{ metaHook ? 'Leads arrive within seconds from subscribed Pages; every Page is also checked every 10 minutes.' : 'Instant delivery needs the Meta app webhook (below); until then Pages are checked every 10 minutes.' }}</span>
                        <span v-else class="text-muted ms-1">Forms that are on send each lead to the CRM the moment it is submitted.</span>
                    </p>
                    <ul class="am-acc-list">
                        <li v-for="x in delivery" :key="x.id">
                            <span>{{ x.name }}<span v-if="x.business" class="small text-muted"> · {{ x.business }}</span></span>
                            <span v-if="isOn(x)" class="am-acc-chip is-ok">On</span>
                            <span v-else-if="x.error" class="am-acc-chip is-no" :title="x.error">{{ cut(x.error, 60) }}</span>
                            <span v-else class="am-acc-chip is-no">Off</span>
                        </li>
                    </ul>
                    <button v-if="on < delivery.length" type="button" class="btn btn-sm btn-primary mt-2" :disabled="busy" @click="turnOn">Turn on for all {{ what[1] }}</button>
                </template>

                <template v-if="account.provider === 'meta'">
                    <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                        <button type="button" class="btn btn-sm portal-btn-ghost" :disabled="busy" @click="syncLeads"><i class="fas fa-rotate me-1" aria-hidden="true"></i>Check for new leads now</button>
                        <span v-if="account.leads_synced_at" class="small text-muted">Last checked {{ timeAgo(account.leads_synced_at) }}.</span>
                    </div>
                    <p v-if="account.sync_error" class="alert alert-danger small py-2 mt-2" role="alert">Last check failed: {{ account.sync_error }}</p>
                    <details class="am-acc-detail mt-3">
                        <summary>Meta app webhook (set once, by whoever manages the Meta app)</summary>
                        <p class="small text-muted mt-2">In the Meta app dashboard → Webhooks → <strong>Page</strong>, subscribe to <strong>leadgen</strong> with this callback URL and the verify token from the server's META_WEBHOOK_VERIFY_TOKEN setting. It is the same webhook Integrations › Facebook uses.</p>
                        <div class="am-acc-hook">
                            <CopyField label="Callback URL" :value="data.metaWebhook?.url || ''" />
                            <div><label class="small fw-semibold d-block">Verify token</label><input class="form-control form-control-sm" readonly :value="metaHook ? 'Set on the server' : 'Not set yet'"></div>
                        </div>
                    </details>
                </template>
                <details v-else class="am-acc-detail mt-3">
                    <summary>Set a lead form up by hand</summary>
                    <p class="small text-muted mt-2">If Google refuses the change for a form, open its <strong>lead form asset</strong> in Google Ads → <strong>Lead delivery options</strong> → webhook integration, and paste this account's URL and key. <strong>Send test data</strong> shows up below (it is not added to Leads).</p>
                    <div class="am-acc-hook">
                        <CopyField label="Webhook URL" :value="account.webhook_url || ''" />
                        <CopyField label="Key" :value="hookKey" />
                    </div>
                </details>
            </template>
            <template v-else>
                <p class="small text-muted">Microsoft Advertising sends each lead form submission to the CRM. In Microsoft Advertising, open the <strong>lead form</strong> asset → lead delivery → <strong>webhook</strong>, and paste this URL:</p>
                <div class="am-acc-hook"><CopyField label="Webhook URL" :value="account.webhook_url || ''" /></div>
                <p class="small text-muted mt-2">Send a test lead if the form offers it: it shows up below. Keep the URL secret, because anyone with it can send leads.</p>
            </template>

            <ul v-if="adLeads.length" class="am-acc-list mt-3">
                <li v-for="al in adLeads" :key="al.id">
                    <span class="min-w-0">{{ who(al) }}<span class="small text-muted"> · {{ timeAgo(al.submitted_at) }}{{ al.info?.campaign ? ` · ${al.info.campaign}` : '' }}</span></span>
                    <RouterLink v-if="al.lead_id" :to="{ name: 'leads.show', params: { id: al.lead_id } }" class="am-acc-chip is-ok">Added to Leads</RouterLink>
                    <span v-else-if="al.is_test" class="am-acc-chip">Test received</span>
                    <RouterLink v-else-if="al.duplicate_of" :to="{ name: 'leads.show', params: { id: al.duplicate_of } }" class="am-acc-chip is-warn" :title="al.error">Duplicate of an existing lead</RouterLink>
                    <span v-else class="am-acc-chip is-no" :title="al.error">Not added: {{ cut(al.error, 70) }}</span>
                </li>
            </ul>
            <p v-else class="small text-muted mt-3 mb-0">No lead-form leads from this account yet.</p>
        </section>
    </div>
</template>

<script setup>
/**
 * LeadSnap's ads._settings: the ad account as Meta has it, where its lead-form leads go (an agent of the
 * agency), the connection (reconnect, disconnect), how leads reach the CRM (instant delivery, webhooks,
 * "check now") and the latest ad leads. Emits `reload` after a change.
 */
import RemoteSelect from '../../../../components/RemoteSelect.vue';
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import http from '../../../../api/http';
import { useToast } from '../../../../composables/useToast';
import { useConfirm } from '../../../../composables/useConfirm';
import { timeAgo } from '../../../../utils/format';
import { catalog, fmt, report } from '../../ads';
import { useAdsConnect } from '../../useAdsConnect';
import CopyField from './CopyField.vue';

const props = defineProps({
    account: { type: Object, required: true },
    data: { type: Object, required: true },
});
const emit = defineEmits(['reload']);
const router = useRouter();
const toast = useToast();
const { confirm } = useConfirm();
const { connect, state: connecting } = useAdsConnect();

const info = computed(() => props.data.accountInfo || {});
const adLeads = computed(() => props.data.adLeads || []);
const delivery = computed(() => props.data.leadDelivery || []);
const isOn = (x) => !!(x.subscribed ?? x.connected ?? false);
const on = computed(() => delivery.value.filter(isOn).length);
const what = computed(() => (props.account.provider === 'meta' ? ['Page', 'Pages'] : ['lead form', 'lead forms']));
const metaHook = computed(() => !!props.data.metaWebhook?.token_set);
const hookKey = computed(() => String(props.account.webhook_url || '').split('/').pop());
const configured = computed(() => (catalog.data?.providers || []).find((p) => p.key === props.account.provider)?.configured !== false);
const cut = (s, n) => { const t = String(s ?? ''); return t.length > n ? `${t.slice(0, n - 1)}…` : t; };
const who = (al) => al.person?.name || al.person?.email || al.person?.phone || `Lead ${al.external_id}`;

const agentId = ref(props.account.agent_id ?? null);
watch(() => props.account.agent_id, (v) => { agentId.value = v ?? null; });

const busy = ref(false);
const saving = ref(false);
const base = computed(() => `/ad-manager/accounts/${props.account.id}`);
function run(promise) {
    busy.value = true;
    return report(promise, toast).then((d) => { emit('reload'); return d; }).catch(() => null).finally(() => { busy.value = false; });
}

function saveAgent() {
    saving.value = true;
    report(http.put(base.value, { agent_id: agentId.value }), toast).then(() => emit('reload')).catch(() => {}).finally(() => { saving.value = false; });
}
const turnOn = () => run(http.post(`${base.value}/lead-delivery`));
const syncLeads = () => run(http.post(`${base.value}/sync-leads`));

async function disconnect() {
    const ok = await confirm({
        title: `Disconnect ${props.account.display}?`,
        message: `The CRM stops showing it and stops receiving its leads. Nothing changes on ${props.account.label}.`,
        confirmText: 'Disconnect',
        tone: 'danger',
    });
    if (!ok) return;
    busy.value = true;
    report(http.delete(base.value), toast)
        .then(() => router.push({ name: 'ad-manager.platform', params: { provider: props.account.provider } }))
        .catch(() => {})
        .finally(() => { busy.value = false; });
}
</script>
