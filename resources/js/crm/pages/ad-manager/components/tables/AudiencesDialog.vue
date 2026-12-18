<template>
    <CrmModal :open="open" :title="exclude ? 'Exclude audience segments' : 'Edit audience segments'" @close="$emit('close')">
        <form id="am-dlg-aud" class="am-form" @submit.prevent="save">
            <TargetPick v-model:scope="form.scope" v-model:target-id="form.target_id" v-model:campaign-ids="form.campaign_ids" pick-id="aud" :scopes="SCOPES"
                        :campaigns="data.campaignChoices" :ad-groups="data.adGroups" :campaign-id="data.campaignId ? String(data.campaignId) : null" multi-campaign :errors="errors" />
            <fieldset class="am-f">
                <legend class="am-legend">Your data segments</legend>
                <p v-if="!lists.length" class="text-muted small mb-0">This account has no data segments yet. Create remarketing or customer lists in Google Ads (Audience manager); they show up here.</p>
                <div v-else class="am-picklist">
                    <label v-for="l in lists" :key="l.id"><input v-model="form.lists" type="checkbox" class="form-check-input" :value="l.id"> {{ l.name }}</label>
                </div>
                <p v-if="errors.lists" class="am-err">{{ errors.lists }}</p>
                <p class="text-muted small mb-0">Interest and in-market segments are picked in Google Ads.</p>
            </fieldset>
            <p v-if="error && !Object.keys(errors).length" class="am-err" role="alert">{{ error }}</p>
        </form>
        <template #footer>
            <button type="button" class="btn btn-sm portal-btn-ghost" @click="$emit('close')">Cancel</button>
            <button v-if="lists.length" type="submit" form="am-dlg-aud" class="btn btn-sm btn-primary" :disabled="busy">Save</button>
        </template>
    </CrmModal>
</template>

<script setup>
/** LeadSnap's ads/_dialog_audiences: Audiences > Add / Exclude segments — the account's own data segments on campaigns or an ad group. */
import { computed, reactive, watch } from 'vue';
import CrmModal from '../../../../components/CrmModal.vue';
import TargetPick from './TargetPick.vue';
import { choices, useSubmit } from './tableUtils';

const props = defineProps({
    open: { type: Boolean, default: false },
    account: { type: Object, required: true },
    data: { type: Object, required: true },
    level: { type: String, required: true },
});
const emit = defineEmits(['close', 'done']);

const SCOPES = { campaign: 'Campaign', ad_group: 'Ad group' };
const exclude = computed(() => props.level === 'audience_exclusions');
const lists = computed(() => choices(props.data.userLists));
const { busy, errors, error, submit, reset } = useSubmit();
const form = reactive({ scope: 'campaign', target_id: '', campaign_ids: [], lists: [] });

watch(() => props.open, (o) => {
    if (!o) return;
    reset();
    Object.assign(form, { scope: 'campaign', target_id: '', campaign_ids: props.data.campaignId ? [String(props.data.campaignId)] : [], lists: [] });
}, { immediate: true });

async function save() {
    const body = { scope: form.scope, lists: form.lists, ...(form.scope === 'campaign' ? { campaign_ids: form.campaign_ids } : { target_id: form.target_id }) };
    if (await submit('post', `/ad-manager/accounts/${props.account.id}/${props.level}/add`, body)) emit('done');
}
</script>
