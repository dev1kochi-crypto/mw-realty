<template>
    <CrmModal :open="open" title="New ad group" @close="$emit('close')">
        <p v-if="!campaigns.length" class="text-muted mb-0">Ad groups can be added to Search campaigns, and this account has none. Create a campaign first.</p>
        <form v-else id="am-dlg-ag" class="am-form" @submit.prevent="save">
            <div class="am-f">
                <label class="form-label" for="ag-c">Campaign</label>
                <select id="ag-c" v-model="form.campaign_id" class="form-select form-select-sm" required>
                    <option v-for="c in campaigns" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
                <p v-if="errors.campaign_id" class="text-danger small mb-0">{{ errors.campaign_id }}</p>
            </div>
            <div class="am-f">
                <label class="form-label" for="ag-n">Ad group name</label>
                <input id="ag-n" v-model="form.name" class="form-control form-control-sm" maxlength="255" required placeholder="e.g. Cloud backup">
                <p v-if="errors.name" class="text-danger small mb-0">{{ errors.name }}</p>
            </div>
            <div class="am-f">
                <label class="form-label" for="ag-b">Max. CPC bid <span class="text-muted small">(optional)</span></label>
                <div class="input-group input-group-sm am-w-12">
                    <span v-if="account.currency" class="input-group-text" aria-hidden="true">{{ account.currency }}</span>
                    <input id="ag-b" v-model="form.bid" class="form-control" type="number" min="0.01" step="0.01" placeholder="0.00" aria-describedby="ag-b-hint">
                </div>
                <p id="ag-b-hint" class="text-muted small mb-0">Used only when the campaign bids manually (Manual CPC).</p>
                <p v-if="errors.bid" class="text-danger small mb-0">{{ errors.bid }}</p>
            </div>
            <label class="am-switchrow">
                <input v-model="form.active" class="form-check-input" type="checkbox">
                <span><strong>Start it now</strong><small>Otherwise it is created paused, so nothing runs until you enable it.</small></span>
            </label>
            <p class="text-muted small mb-0">Next, add keywords on the Keywords tab. Ads are added in {{ account.short }}.</p>
            <p v-if="error && !Object.keys(errors).length" class="text-danger small mb-0" role="alert">{{ error }}</p>
        </form>
        <template #footer>
            <button type="button" class="btn btn-sm portal-btn-ghost" @click="$emit('close')">Cancel</button>
            <button v-if="campaigns.length" type="submit" form="am-dlg-ag" class="btn btn-sm btn-primary" :disabled="busy">Create ad group</button>
        </template>
    </CrmModal>
</template>

<script setup>
/** LeadSnap's ads/_dialog_ad_group: Ad groups > New ad group (Search campaigns), created paused unless "Start it now". */
import { computed, reactive, watch } from 'vue';
import CrmModal from '../../../../components/CrmModal.vue';
import { choices, useSubmit } from './tableUtils';

const props = defineProps({
    open: { type: Boolean, default: false },
    account: { type: Object, required: true },
    data: { type: Object, required: true },
});
const emit = defineEmits(['close', 'done']);

const { busy, errors, error, submit, reset } = useSubmit();
const campaigns = computed(() => choices(props.data.campaignChoices));
const form = reactive({ campaign_id: '', name: '', bid: '', active: false });

watch(() => props.open, (o) => {
    if (!o) return;
    reset();
    const id = props.data.campaignId ? String(props.data.campaignId) : '';
    Object.assign(form, { campaign_id: campaigns.value.some((c) => c.id === id) ? id : campaigns.value[0]?.id || '', name: '', bid: '', active: false });
}, { immediate: true });

async function save() {
    if (await submit('post', `/ad-manager/accounts/${props.account.id}/ad-groups`, { ...form, bid: form.bid === '' ? null : form.bid, active: form.active ? 1 : 0 })) emit('done');
}
</script>
