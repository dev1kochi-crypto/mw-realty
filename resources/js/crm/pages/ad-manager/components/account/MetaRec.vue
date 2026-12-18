<template>
    <div class="am-acc-rec">
        <div class="am-acc-rec__head">
            <strong>{{ item.title }}</strong>
            <span v-if="item.points" class="am-acc-chip">+{{ item.points }} {{ item.points === 1 ? 'point' : 'points' }}</span>
        </div>
        <p v-if="item.body" class="small my-1">{{ item.body }}</p>
        <div class="am-acc-rec__foot">
            <span class="small text-muted">{{ outcome }}</span>
            <a v-if="item.url" :href="item.url" target="_blank" rel="noopener" class="btn btn-sm portal-btn-ghost">Get started</a>
        </div>
    </div>
</template>

<script setup>
/** LeadSnap's ads._meta_rec: one Meta performance recommendation. */
import { computed } from 'vue';

const props = defineProps({ item: { type: Object, required: true } });
const outcome = computed(() => {
    const i = props.item;
    const parts = [];
    if (i.lift) parts.push(`Potential outcome: ${i.lift}`);
    if (i.objects) parts.push(`${i.objects} ${String(i.level || 'item').toLowerCase()}${i.objects === 1 ? '' : 's'}`);
    return parts.join(' · ');
});
</script>
