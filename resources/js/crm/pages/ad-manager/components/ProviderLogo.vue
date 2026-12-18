<template>
    <span class="ads-logo" :class="`ads-logo--${size}`" :title="look.label" aria-hidden="true"><BrandMark :provider="props.provider" /></span>
</template>

<script setup>
/** A platform's mark (Meta, Google Ads, Microsoft Advertising) — LeadSnap's ads._logo. */
import { computed } from 'vue';
import { provider } from '../ads';
import BrandMark from './BrandMark.vue';

const props = defineProps({
    provider: { type: String, required: true },
    size: { type: String, default: 'md' }, // sm | md | lg
});
const look = computed(() => provider(props.provider));
</script>
