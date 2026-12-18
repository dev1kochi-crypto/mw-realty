<template>
    <fieldset class="am-f">
        <legend class="am-legend">Match type</legend>
        <div class="am-choice">
            <label v-for="(o, k) in options" :key="k" class="am-choice__item" :class="{ 'is-on': modelValue === k }">
                <input type="radio" class="form-check-input" :name="name" :value="k" :checked="modelValue === k" @change="$emit('update:modelValue', k)">
                <span><strong>{{ o[0] }}</strong><small>{{ o[1] }}</small></span>
            </label>
        </div>
    </fieldset>
</template>

<script setup>
/** Broad / Phrase / Exact as choice cards (LeadSnap's ad-choice). options: key => [label, hint]. */
defineProps({
    modelValue: { type: String, default: 'phrase' },
    options: { type: Object, required: true },
    name: { type: String, default: 'match' },
});
defineEmits(['update:modelValue']);
</script>
