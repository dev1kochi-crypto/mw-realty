<template>
    <span class="am-acc-thumbs" aria-hidden="true">
        <template v-if="(thumbs || []).length"><img v-for="(u, i) in thumbs.slice(0, 2)" :key="i" :src="u" alt="" loading="lazy" referrerpolicy="no-referrer"></template>
        <span v-else class="am-acc-thumbs__none"></span>
    </span>
</template>

<script setup>
/** LeadSnap's ads._meta_thumbs: up to two stacked creative thumbnails. */
defineProps({ thumbs: { type: Array, default: () => [] } });
</script>
