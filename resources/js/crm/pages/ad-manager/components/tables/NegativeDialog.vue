<template>
    <CrmModal :open="open" title="Add negative keywords" @close="$emit('close')">
        <form id="am-dlg-neg" class="am-form" @submit.prevent="save">
            <p class="text-muted small mb-0">Your ads won't show for searches with these words.</p>
            <TargetPick v-model:scope="form.scope" v-model:target-id="form.target_id" pick-id="neg" :scopes="SCOPES" :campaigns="data.campaignChoices"
                        :ad-groups="data.adGroups" :negative-lists="data.negativeLists" :campaign-id="data.campaignId ? String(data.campaignId) : null" :errors="errors" />
            <MatchType v-model="form.match" :options="MATCHES" />
            <div class="am-f">
                <label class="form-label" for="neg-t">Negative keywords</label>
                <textarea id="neg-t" v-model="form.keywords" class="form-control form-control-sm" rows="6" required :placeholder="'free\njobs\ndiy'"></textarea>
                <p class="text-muted small mb-0">One per line, or separated by commas.</p>
                <p v-if="errors.keywords" class="text-danger small mb-0">{{ errors.keywords }}</p>
            </div>
            <p v-if="error && !Object.keys(errors).length" class="text-danger small mb-0" role="alert">{{ error }}</p>
        </form>
        <template #footer>
            <button type="button" class="btn btn-sm portal-btn-ghost" @click="$emit('close')">Cancel</button>
            <button type="submit" form="am-dlg-neg" class="btn btn-sm btn-primary" :disabled="busy">Save</button>
        </template>
    </CrmModal>
</template>

<script setup>
/** LeadSnap's ads/_dialog_negative: Keywords > Negative keywords > Add, to a campaign, an ad group or a negative keyword list. */
import { reactive, watch } from 'vue';
import CrmModal from '../../../../components/CrmModal.vue';
import MatchType from './MatchType.vue';
import TargetPick from './TargetPick.vue';
import { choices, useSubmit } from './tableUtils';

const props = defineProps({
    open: { type: Boolean, default: false },
    account: { type: Object, required: true },
    data: { type: Object, required: true },
});
const emit = defineEmits(['close', 'done']);

const SCOPES = { campaign: 'Campaign', ad_group: 'Ad group', list: 'Negative keyword list' };
const MATCHES = { broad: ['Broad', 'Searches with all the words, any order'], phrase: ['Phrase', 'Searches with the words in this order'], exact: ['Exact', 'Only this exact search'] };
const { busy, errors, error, submit, reset } = useSubmit();
const form = reactive({ scope: 'campaign', target_id: '', match: 'phrase', keywords: '' });

watch(() => props.open, (o) => {
    if (!o) return;
    reset();
    const list = choices(props.data.campaignChoices);
    const id = props.data.campaignId ? String(props.data.campaignId) : '';
    Object.assign(form, { scope: 'campaign', target_id: list.some((c) => c.id === id) ? id : list[0]?.id || '', match: 'phrase', keywords: '' });
}, { immediate: true });

async function save() {
    if (await submit('post', `/ad-manager/accounts/${props.account.id}/negative_keywords/add`, { ...form })) emit('done');
}
</script>
