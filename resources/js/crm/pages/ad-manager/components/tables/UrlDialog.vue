<template>
    <CrmModal :open="open" title="Add URL exclusion" @close="$emit('close')">
        <form id="am-dlg-url" class="am-form" @submit.prevent="save">
            <p class="text-muted small mb-0">URL exclusions can prevent your ad from showing to people who search for or browse the content specified below.</p>
            <TargetPick v-model:scope="form.scope" v-model:target-id="form.target_id" pick-id="url" :scopes="SCOPES" :campaigns="data.campaignChoices"
                        :ad-groups="data.adGroups" :campaign-id="data.campaignId ? String(data.campaignId) : null" :errors="errors" />
            <div class="am-f">
                <label class="form-label" for="url-v">URL</label>
                <div class="am-inline">
                    <select v-model="form.operator" class="form-select form-select-sm w-auto" aria-label="How to match">
                        <option value="contains">URL contains</option><option value="equals">URL equals</option>
                    </select>
                    <input id="url-v" v-model="form.value" class="form-control form-control-sm" maxlength="1000" required placeholder="example.com/careers">
                </div>
                <p v-if="errors.value" class="text-danger small mb-0">{{ errors.value }}</p>
            </div>
            <p v-if="error && !Object.keys(errors).length" class="text-danger small mb-0" role="alert">{{ error }}</p>
        </form>
        <template #footer>
            <button type="button" class="btn btn-sm portal-btn-ghost" @click="$emit('close')">Cancel</button>
            <button type="submit" form="am-dlg-url" class="btn btn-sm btn-primary" :disabled="busy">Save</button>
        </template>
    </CrmModal>
</template>

<script setup>
/** LeadSnap's ads/_dialog_url: Keywords > URL exclusions > Add, on one campaign or one ad group, as in Google Ads. */
import { reactive, watch } from 'vue';
import CrmModal from '../../../../components/CrmModal.vue';
import TargetPick from './TargetPick.vue';
import { choices, useSubmit } from './tableUtils';

const props = defineProps({
    open: { type: Boolean, default: false },
    account: { type: Object, required: true },
    data: { type: Object, required: true },
});
const emit = defineEmits(['close', 'done']);

const SCOPES = { campaign: 'Campaign', ad_group: 'Ad group' };
const { busy, errors, error, submit, reset } = useSubmit();
const form = reactive({ scope: 'campaign', target_id: '', operator: 'contains', value: '' });

watch(() => props.open, (o) => {
    if (!o) return;
    reset();
    const list = choices(props.data.campaignChoices);
    const id = props.data.campaignId ? String(props.data.campaignId) : '';
    Object.assign(form, { scope: 'campaign', target_id: list.some((c) => c.id === id) ? id : list[0]?.id || '', operator: 'contains', value: '' });
}, { immediate: true });

async function save() {
    if (await submit('post', `/ad-manager/accounts/${props.account.id}/url_exclusions/add`, { ...form })) emit('done');
}
</script>
