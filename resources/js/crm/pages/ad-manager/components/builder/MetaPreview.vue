<template>
    <section class="portal-card am-bsec">
        <div class="am-mc-row">
            <h3 class="am-mc-h3-plain">Ad preview</h3>
            <div class="am-mc-tabs" role="group" aria-label="Preview">
                <button type="button" :class="{ 'is-on': tab === 'ad' }" :aria-pressed="tab === 'ad'" @click="$emit('update:tab', 'ad')">Ad</button>
                <button v-if="isForm" type="button" :class="{ 'is-on': tab === 'form' }" :aria-pressed="tab === 'form'" @click="$emit('update:tab', 'form')">Destination</button>
            </div>
        </div>

        <div v-if="tab === 'form' && isForm" class="am-mc-formpv">
            <div class="am-mc-formpv-h"><span class="am-mc-av" aria-hidden="true"></span><strong>{{ pageName }}</strong></div>
            <div v-if="f.form_mode === 'existing'">
                <p class="am-b-help py-3">This ad uses <strong>{{ pickedForm ? pickedForm.name : 'an existing form' }}</strong>. Open it in Ads Manager to preview its screens.</p>
            </div>
            <div v-else>
                <div class="am-mc-formpv-s"><strong>{{ f.intro_headline || f.form_name || 'Sign up' }}</strong><p v-if="f.intro_text">{{ f.intro_text }}</p></div>
                <div class="am-mc-formpv-s"><strong>Contact information</strong><ul><li v-for="q in questions" :key="q">{{ q }}</li></ul></div>
                <div v-if="f.higher_intent === '1'" class="am-mc-formpv-s"><strong>Review your info</strong><p class="am-b-help">People check their answers and tap Submit.</p></div>
                <div class="am-mc-formpv-s"><strong>Privacy policy</strong><p class="am-b-help">By clicking Submit, you agree to send your info to {{ pageName }}, who agrees to use it according to their privacy policy.</p></div>
                <div class="am-mc-formpv-s">
                    <strong>{{ f.thanks_title || "Thanks, you're all set." }}</strong>
                    <p>{{ f.thanks_body || 'You can visit our website or exit the form now.' }}</p>
                    <span v-if="f.website" class="am-mc-cta">{{ f.thanks_button || 'View website' }}</span>
                </div>
            </div>
        </div>

        <div v-else class="am-mc-post">
            <div class="am-mc-post-h"><span class="am-mc-av" aria-hidden="true"></span><div><strong>{{ pageName }}</strong><small>Sponsored</small></div></div>
            <p>{{ f.primary_text || 'Your primary text' }}</p>
            <div class="am-mc-img"><img v-if="imageUrl" :src="imageUrl" alt=""><span v-else class="am-b-help">Image</span></div>
            <div class="am-mc-post-f">
                <div><small>{{ isForm ? 'Instant form' : hostOf(f.website, 'website.com') }}</small><strong>{{ f.headline || 'Headline' }}</strong><small v-if="f.description">{{ f.description }}</small></div>
                <span class="am-mc-cta">{{ CTAS[f.cta] || f.cta }}</span>
            </div>
        </div>
    </section>
</template>

<script setup>
/** Meta builder's live preview: the feed post, and the instant form screen by screen (the "Destination" tab). */
import { computed } from 'vue';
import { hostOf } from './builder';
import { CTAS } from './meta';

const props = defineProps({
    f: { type: Object, required: true },
    ctx: { type: Object, required: true },
    forms: { type: Array, default: () => [] },
    imageUrl: { type: String, default: '' },
    tab: { type: String, default: 'ad' },
});
defineEmits(['update:tab']);

const isForm = computed(() => props.f.destination === 'instant_form');
const pageName = computed(() => props.ctx.data.pages?.find((p) => p.id === props.f.page_id)?.name || 'Your Page');
const pickedForm = computed(() => props.forms.find((x) => x.id === props.f.form_id));
const questions = computed(() => {
    const names = { WORK_EMAIL: 'Work email', ...(props.ctx.catalog.questions || {}) };
    return ['Full name', 'Email', 'Phone number', ...props.f.questions.map((q) => names[q] || q)];
});
</script>
