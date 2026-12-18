<template>
    <div class="am-b-count">
        <textarea v-if="rows" v-bind="$attrs" :value="modelValue" :maxlength="max" :rows="rows" class="form-control" :class="{ 'is-invalid': invalid }"
                  @input="$emit('update:modelValue', $event.target.value)"></textarea>
        <input v-else v-bind="$attrs" :value="modelValue" :maxlength="max" class="form-control" :class="{ 'is-invalid': invalid }"
               @input="$emit('update:modelValue', $event.target.value)">
        <span class="am-b-count__n" aria-hidden="true">{{ String(modelValue || '').length }}/{{ max }}</span>
    </div>
</template>

<script setup>
/** A text box with LeadSnap's character counter (data-count): "12/30" under its right edge. */
defineOptions({ inheritAttrs: false });
defineProps({
    modelValue: { type: [String, Number, null], default: '' },
    max: { type: Number, required: true },
    rows: { type: Number, default: 0 }, // > 0: a textarea
    invalid: { type: Boolean, default: false },
});
defineEmits(['update:modelValue']);
</script>
