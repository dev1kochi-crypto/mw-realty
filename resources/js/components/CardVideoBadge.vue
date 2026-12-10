<template>
    <span class="mw-card-video" :title="label" :aria-label="label" role="img">
        <span class="mw-card-video__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="9" height="9"><path fill="#fff" d="M8 5.5v13a1 1 0 0 0 1.5.86l10.5-6.5a1 1 0 0 0 0-1.72L9.5 4.64A1 1 0 0 0 8 5.5z"/></svg></span>
    </span>
</template>

<script setup>
/** Listing-card badge: this property has a cinematic walkthrough (AI film) on its page. Sits just above the photo-count badge (bottom-right), icon only, in the same chip style. */
defineProps({
    label: { type: String, default: 'Cinematic walkthrough video' },
});
</script>

<!-- Not scoped: the hover rule targets the card around this component, and in a scoped block
     `:global(.card:hover) .mw-card-video` compiles to just `.card:hover` (hiding the whole card). -->
<style>
.mw-card-video{position:absolute;right:12px;bottom:44px;z-index:3;display:inline-flex;align-items:center;justify-content:center;padding:4px;border-radius:4px;background:rgba(0,0,0,.45);color:#fff;font-family:"Plus Jakarta Sans",sans-serif;font-size:12px;font-weight:600;line-height:1;pointer-events:none;transition:opacity .2s ease}
.mw-card-video__icon{width:18px;height:18px;padding-left:1px;border-radius:50%;display:grid;place-items:center;background:#c1263f}
.mw-card-video__icon svg{display:block}
.mw-projects__card:hover .mw-card-video,.mw-projects__card:focus-within .mw-card-video,
.mw-commercial-card:hover .mw-card-video,.mw-commercial-card:focus-within .mw-card-video{opacity:0}
</style>
