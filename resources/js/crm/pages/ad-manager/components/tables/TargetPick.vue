<template>
    <div class="am-target">
        <div class="am-f">
            <label class="form-label" :for="`${pickId}-scope`">Add to</label>
            <select :id="`${pickId}-scope`" class="form-select form-select-sm" :value="scope" @change="setScope($event.target.value)">
                <option v-for="(t, k) in scopes" :key="k" :value="k">{{ t }}</option>
            </select>
        </div>

        <template v-if="scope === 'campaign'">
            <CampaignPick v-if="multiCampaign" :model-value="campaignIds" :campaigns="campaigns" label="Select campaigns" :error="errors.campaign_ids"
                          @update:model-value="$emit('update:campaignIds', $event)" />
            <div v-else class="am-f">
                <label class="form-label" :for="`${pickId}-c`">Select a campaign</label>
                <select :id="`${pickId}-c`" class="form-select form-select-sm" :value="targetId" @change="$emit('update:targetId', $event.target.value)">
                    <option v-for="c in campaignList" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
            </div>
        </template>

        <div v-else-if="scope === 'ad_group'" class="am-f">
            <label class="form-label" :for="`${pickId}-g`">Select an ad group</label>
            <p v-if="!groups.length" class="text-muted small mb-0">No ad groups{{ campaignId ? ' in this campaign' : '' }}.</p>
            <select v-else :id="`${pickId}-g`" class="form-select form-select-sm" :value="targetId" @change="$emit('update:targetId', $event.target.value)">
                <optgroup v-for="g in groups" :key="g.campaign" :label="g.campaign">
                    <option v-for="a in g.groups" :key="a.id" :value="a.id">{{ a.name }}</option>
                </optgroup>
            </select>
        </div>

        <div v-else-if="scope === 'list'" class="am-f">
            <label class="form-label" :for="`${pickId}-l`">Select a negative keyword list</label>
            <p v-if="!lists.length" class="text-muted small mb-0">This account has no negative keyword lists. Create one in Google Ads (Shared library); it shows up here.</p>
            <select v-else :id="`${pickId}-l`" class="form-select form-select-sm" :value="targetId" @change="$emit('update:targetId', $event.target.value)">
                <option v-for="l in lists" :key="l.id" :value="l.id">{{ l.name }}</option>
            </select>
        </div>
        <p v-if="errors.target_id" class="text-danger small mb-0">{{ errors.target_id }}</p>
    </div>
</template>

<script setup>
/**
 * LeadSnap's ads/_target_pick, as in Google Ads: choose the level (Campaign / Ad group / Negative keyword list), then which one.
 * With multiCampaign the campaign level takes several campaigns (campaign_ids); otherwise one (target_id).
 */
import { computed } from 'vue';
import CampaignPick from './CampaignPick.vue';
import { choices, groupedAdGroups } from './tableUtils';

const props = defineProps({
    pickId: { type: String, required: true },
    scopes: { type: Object, required: true },   // key => label
    scope: { type: String, required: true },
    targetId: { type: String, default: '' },
    campaignIds: { type: Array, default: () => [] },
    campaigns: { type: Object, default: () => ({}) },
    adGroups: { type: Object, default: () => ({}) },
    negativeLists: { type: Object, default: () => ({}) },
    campaignId: { type: String, default: null },
    multiCampaign: { type: Boolean, default: false },
    errors: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['update:scope', 'update:targetId', 'update:campaignIds']);

const campaignList = computed(() => choices(props.campaigns));
const groups = computed(() => groupedAdGroups(props.adGroups));
const lists = computed(() => choices(props.negativeLists));

/** The first choice of a level (the campaign shown, when there is one). */
function firstOf(scope) {
    if (scope === 'campaign') return campaignList.value.find((c) => c.id === props.campaignId)?.id || campaignList.value[0]?.id || '';
    if (scope === 'ad_group') return groups.value[0]?.groups[0]?.id || '';
    if (scope === 'list') return lists.value[0]?.id || '';
    return '';
}

function setScope(scope) {
    emit('update:scope', scope);
    emit('update:targetId', firstOf(scope));
}

defineExpose({ firstOf });
</script>
