<template>
    <CrmModal :open="open" title="Edit ad schedule" @close="$emit('close')">
        <form id="am-dlg-sched" class="am-form" @submit.prevent="save">
            <p class="text-muted small mb-0">Once a campaign has a schedule, its ads show only at the times listed. Times are in the account's time zone.</p>
            <fieldset class="am-f">
                <legend class="am-legend">Days</legend>
                <div class="am-days">
                    <label v-for="(d, k) in days" :key="k"><input v-model="form.days" type="checkbox" :value="k"><span>{{ d.slice(0, 3) }}</span></label>
                </div>
                <div class="am-inline small">
                    <button type="button" class="am-linkbtn" @click="form.days = keys.slice(0, 5)">Mon – Fri</button>
                    <button type="button" class="am-linkbtn" @click="form.days = keys.slice(5)">Weekends</button>
                    <button type="button" class="am-linkbtn" @click="form.days = [...keys]">All days</button>
                </div>
                <p v-if="errors.days" class="am-err">{{ errors.days }}</p>
            </fieldset>
            <div class="am-f">
                <span class="am-legend">Hours</span>
                <div class="am-inline">
                    <label class="visually-hidden" for="sch-s">From</label>
                    <select id="sch-s" v-model.number="form.start" class="form-select form-select-sm w-auto">
                        <option v-for="h in 24" :key="h" :value="h - 1">{{ pad(h - 1) }}:00</option>
                    </select>
                    <span class="text-muted">to</span>
                    <label class="visually-hidden" for="sch-e">To</label>
                    <select id="sch-e" v-model.number="form.end" class="form-select form-select-sm w-auto">
                        <option v-for="h in 24" :key="h" :value="h">{{ h === 24 ? 'Midnight' : `${pad(h)}:00` }}</option>
                    </select>
                </div>
                <p v-if="errors.end || errors.start" class="am-err">{{ errors.end || errors.start }}</p>
            </div>
            <CampaignPick v-model="form.campaign_ids" :campaigns="data.campaignChoices" :error="errors.campaign_ids" />
            <p v-if="error && !Object.keys(errors).length" class="am-err" role="alert">{{ error }}</p>
        </form>
        <template #footer>
            <button type="button" class="btn btn-sm portal-btn-ghost" @click="$emit('close')">Cancel</button>
            <button type="submit" form="am-dlg-sched" class="btn btn-sm btn-primary" :disabled="busy">Save schedule</button>
        </template>
    </CrmModal>
</template>

<script setup>
/** LeadSnap's ads/_dialog_schedule: Ad schedule > Edit — the days and hours the chosen campaigns run. */
import { computed, reactive, watch } from 'vue';
import CrmModal from '../../../../components/CrmModal.vue';
import { catalog } from '../../ads';
import CampaignPick from './CampaignPick.vue';
import { useSubmit } from './tableUtils';

const props = defineProps({
    open: { type: Boolean, default: false },
    account: { type: Object, required: true },
    data: { type: Object, required: true },
});
const emit = defineEmits(['close', 'done']);

const days = computed(() => catalog.data?.days || {});
const keys = computed(() => Object.keys(days.value));   // Monday … Sunday
const pad = (h) => String(h).padStart(2, '0');
const { busy, errors, error, submit, reset } = useSubmit();
const form = reactive({ days: [], start: 9, end: 18, campaign_ids: [] });

watch(() => props.open, (o) => {
    if (!o) return;
    reset();
    Object.assign(form, { days: keys.value.slice(0, 5), start: 9, end: 18, campaign_ids: props.data.campaignId ? [String(props.data.campaignId)] : [] });
}, { immediate: true });

async function save() {
    if (form.end <= form.start) { errors.value = { end: 'The end time must be after the start time.' }; return; }
    if (await submit('post', `/ad-manager/accounts/${props.account.id}/ad_schedule/add`, { ...form })) emit('done');
}
</script>
