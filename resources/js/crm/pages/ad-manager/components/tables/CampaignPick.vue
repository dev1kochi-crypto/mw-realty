<template>
    <fieldset class="am-f">
        <legend class="am-legend">{{ label }}</legend>
        <p v-if="!list.length" class="text-muted small mb-0">This account has no campaigns yet.</p>
        <div v-else class="am-picklist">
            <label v-if="list.length > 1" class="am-picklist__all">
                <input class="form-check-input" type="checkbox" :checked="allOn" :indeterminate.prop="modelValue.length > 0 && !allOn" @change="setAll($event.target.checked)"> All campaigns
            </label>
            <label v-for="c in list" :key="c.id">
                <input class="form-check-input" type="checkbox" :value="c.id" :checked="modelValue.includes(c.id)" @change="toggle(c.id, $event.target.checked)"> {{ c.name }}
            </label>
        </div>
        <p v-if="error" class="text-danger small mb-0 mt-1">{{ error }}</p>
    </fieldset>
</template>

<script setup>
/** LeadSnap's ads/_campaign_pick: campaign checkboxes (campaign_ids[]) with "All campaigns". */
import { computed } from 'vue';
import { choices } from './tableUtils';

const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    campaigns: { type: Object, default: () => ({}) },   // id => name
    label: { type: String, default: 'Campaigns' },
    error: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue']);

const list = computed(() => choices(props.campaigns));
const allOn = computed(() => list.value.length > 0 && list.value.every((c) => props.modelValue.includes(c.id)));
const setAll = (on) => emit('update:modelValue', on ? list.value.map((c) => c.id) : []);
const toggle = (id, on) => emit('update:modelValue', on ? [...new Set([...props.modelValue, id])] : props.modelValue.filter((x) => x !== id));
</script>
