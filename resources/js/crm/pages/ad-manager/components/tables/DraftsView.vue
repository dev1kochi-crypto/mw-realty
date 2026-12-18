<template>
    <div>
        <div class="am-tools">
            <p class="text-muted mb-0">Drafts are new campaigns saved in the CRM. Nothing is sent to {{ account.short }} until you publish one.</p>
            <div class="am-tools__sp">
                <RouterLink class="btn btn-sm btn-primary" :to="{ name: 'ad-manager.new', query: { account: account.id } }"><i class="fas fa-plus" aria-hidden="true"></i> New campaign</RouterLink>
            </div>
        </div>

        <section v-if="!drafts.length" class="portal-card am-card-big am-mt">
            <p class="text-muted mb-0">No drafts. On the New campaign form, click <strong>Save as draft</strong> to finish it later.</p>
        </section>
        <div v-else class="portal-card am-tbl am-mt">
            <table>
                <thead>
                    <tr><th>Draft</th><th>Goal</th><th class="am-n">Daily budget{{ account.currency ? ` (${account.currency})` : '' }}</th><th>Saved</th><th><span class="visually-hidden">Actions</span></th></tr>
                </thead>
                <tbody>
                    <tr v-for="d in drafts" :key="d.id">
                        <td><strong>{{ d.name }}</strong></td>
                        <td>{{ d.data?.goal === 'traffic' ? 'Website visits' : 'Leads' }}</td>
                        <td class="am-n">{{ isNumber(d.data?.budget) ? fmt(d.data.budget, 'money') : '—' }}</td>
                        <td :title="formatDateTime(d.updated_at)">{{ ago(d.updated_at) }}</td>
                        <td>
                            <div class="am-row-acts">
                                <RouterLink class="btn btn-sm btn-primary" :to="{ name: 'ad-manager.new', query: { account: account.id, draft: d.id } }">Continue</RouterLink>
                                <button type="button" class="btn btn-sm portal-btn-ghost" :disabled="busy === d.id" @click="remove(d)">Delete</button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <template v-if="account.provider === 'google'">
            <h3 class="am-h3">Drafts in Google Ads</h3>
            <p v-if="data.platformDraftsError" class="text-muted small" role="alert">Could not read them: {{ data.platformDraftsError }}</p>
            <p v-else-if="!platformDrafts.length" class="text-muted small">None. Drafts made in Google Ads (to test changes on a copy of a campaign) show up here.</p>
            <template v-else>
                <div class="portal-card am-tbl am-mt-sm">
                    <table>
                        <thead><tr><th>Draft</th><th>Based on campaign</th><th>Status</th></tr></thead>
                        <tbody>
                            <tr v-for="(pd, i) in platformDrafts" :key="i"><td><strong>{{ pd.name }}</strong></td><td>{{ pd.campaign || '—' }}</td><td><span class="am-tag">{{ pd.status }}</span></td></tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-muted small">Google Ads drafts are applied or edited in <a v-if="account.manage_url" :href="account.manage_url" target="_blank" rel="noopener">Google Ads</a><template v-else>Google Ads</template>.</p>
            </template>
        </template>
    </div>
</template>

<script setup>
/** LeadSnap's ads/_drafts: Campaigns > Drafts — campaigns saved in the CRM and not yet published, plus drafts made in Google Ads. */
import { computed, ref } from 'vue';
import http from '../../../../api/http';
import { useConfirm } from '../../../../composables/useConfirm';
import { useToast } from '../../../../composables/useToast';
import { fmt, formatDateTime, report } from '../../ads';
import { ago } from './tableUtils';

const props = defineProps({
    account: { type: Object, required: true },
    data: { type: Object, required: true },
});
const emit = defineEmits(['reload']);

const toast = useToast();
const { confirm } = useConfirm();
const busy = ref(null);
const drafts = computed(() => props.data.drafts || []);
const platformDrafts = computed(() => props.data.platformDrafts || []);
const isNumber = (v) => v !== null && v !== undefined && v !== '' && !Number.isNaN(Number(v));

async function remove(d) {
    if (!(await confirm({ title: `Delete draft "${d.name}"?`, message: 'The saved campaign is removed from the CRM.', confirmText: 'Delete' }))) return;
    busy.value = d.id;
    report(http.delete(`/ad-manager/accounts/${props.account.id}/drafts/${d.id}`), toast).then(() => emit('reload')).catch(() => {}).finally(() => { busy.value = null; });
}
</script>
