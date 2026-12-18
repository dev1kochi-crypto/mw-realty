<template>
    <span class="ads-logo" :class="`ads-logo--${size}`" :style="{ background: look.bg }" :title="look.label" aria-hidden="true"><i :class="look.icon"></i></span>
</template>

<script setup>
/** A platform's mark (Meta, Google Ads, Microsoft Advertising) — LeadSnap's ads._logo. */
import { computed } from 'vue';
import { provider } from '../ads';

const props = defineProps({
    provider: { type: String, required: true },
    size: { type: String, default: 'md' }, // sm | md | lg
});
const look = computed(() => provider(props.provider));
</script>
