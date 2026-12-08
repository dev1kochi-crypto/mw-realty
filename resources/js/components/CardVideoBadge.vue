<template>
    <span class="mw-card-video" :title="label" :aria-label="label" role="img">
        <svg viewBox="0 0 24 24" width="1em" height="1em" fill="currentColor" aria-hidden="true"><path d="M8 5.5v13a1 1 0 0 0 1.5.86l10.5-6.5a1 1 0 0 0 0-1.72L9.5 4.64A1 1 0 0 0 8 5.5z"/></svg>
    </span>
</template>

<script setup>
/** Listing-card badge (icon only): this property has a cinematic walkthrough (AI film) on its page. Sits just above the photo-count badge (bottom-right). */
defineProps({
    label: { type: String, default: 'Cinematic walkthrough video' },
});
</script>

<style scoped>
.mw-card-video{position:absolute;right:12px;bottom:46px;z-index:3;width:30px;height:30px;padding-left:2px;border-radius:50%;display:flex;align-items:center;justify-content:center;background:#c1263f;color:#fff;font-size:13px;box-shadow:0 4px 12px rgba(0,0,0,.25);pointer-events:none}
</style>
