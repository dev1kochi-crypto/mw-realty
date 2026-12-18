<template>
    <CrmModal :open="open" title="Add keywords" @close="$emit('close')">
        <p v-if="!groups.length" class="text-muted mb-0">No Search ad group to add keywords to{{ data.campaignId ? ' in this campaign' : '' }}. Create one on the Ad groups tab first.</p>
        <form v-else id="am-dlg-kw" class="am-form" @submit.prevent="save">
            <div class="am-f">
                <label class="form-label" for="kw-ag">Ad group</label>
                <select id="kw-ag" v-model="form.ad_group_id" class="form-select form-select-sm" required>
                    <optgroup v-for="g in groups" :key="g.campaign" :label="g.campaign">
                        <option v-for="a in g.groups" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </optgroup>
                </select>
                <p v-if="errors.ad_group_id" class="text-danger small mb-0">{{ errors.ad_group_id }}</p>
            </div>
            <MatchType v-model="form.match" :options="MATCHES" />
            <div class="am-f">
                <label class="form-label" for="kw-t">Keywords</label>
                <textarea id="kw-t" v-model="form.keywords" class="form-control form-control-sm" rows="7" required aria-describedby="kw-hint"
                          :placeholder="'it support dubai\nmanaged it services\ncloud backup'"></textarea>
                <p id="kw-hint" class="text-muted small mb-0">One per line, or separated by commas. Up to 100 at a time.</p>
                <p v-if="errors.keywords" class="text-danger small mb-0">{{ errors.keywords }}</p>
            </div>
            <p v-if="error && !Object.keys(errors).length" class="text-danger small mb-0" role="alert">{{ error }}</p>
        </form>
        <template #footer>
            <button type="button" class="btn btn-sm portal-btn-ghost" @click="$emit('close')">Cancel</button>
            <button v-if="groups.length" type="submit" form="am-dlg-kw" class="btn btn-sm btn-primary" :disabled="busy">Add keywords</button>
        </template>
    </CrmModal>
</template>

<script setup>
/** LeadSnap's ads/_dialog_keywords: Keywords > Add keywords to one ad group, with a match type. */
import { computed, reactive, watch } from 'vue';
import CrmModal from '../../../../components/CrmModal.vue';
import MatchType from './MatchType.vue';
import { groupedAdGroups, useSubmit } from './tableUtils';

const props = defineProps({
    open: { type: Boolean, default: false },
    account: { type: Object, required: true },
    data: { type: Object, required: true },
});
const emit = defineEmits(['close', 'done']);

const MATCHES = { broad: ['Broad', 'Searches related to your keyword'], phrase: ['Phrase', 'Searches that include its meaning'], exact: ['Exact', 'Searches with the same meaning'] };
const { busy, errors, error, submit, reset } = useSubmit();
const groups = computed(() => groupedAdGroups(props.data.adGroups));
const form = reactive({ ad_group_id: '', match: 'phrase', keywords: '' });

watch(() => props.open, (o) => {
    if (!o) return;
    reset();
    Object.assign(form, { ad_group_id: groups.value[0]?.groups[0]?.id || '', match: 'phrase', keywords: '' });
}, { immediate: true });

async function save() {
    if (await submit('post', `/ad-manager/accounts/${props.account.id}/keywords`, { ...form })) emit('done');
}
</script>
