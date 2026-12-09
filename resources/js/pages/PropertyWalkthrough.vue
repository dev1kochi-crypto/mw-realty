<script setup>
/**
 * Cinematic walkthrough (AI film from the listing photos) on its own page — the property page's
 * gallery button opens this in a new tab. Bare layout (no site header/footer, see App.vue).
 */
import { computed, onMounted, watch } from 'vue';
import { useRoute } from 'vue-router';
import WalkthroughPlayer from '../components/WalkthroughPlayer.vue';
import { usePropertyDetail } from '../composables/usePropertyDetail';
import { useLanguages } from '../composables/useLanguages';
import { useStaticText } from '../composables/useStaticText';

const route = useRoute();
const { property, notFound, loading, fetchProperty } = usePropertyDetail();
const { selectedLanguage } = useLanguages();
const { t } = useStaticText();

const walkthrough = computed(() => (property.value?.walkthrough?.clips?.length ? property.value.walkthrough : null));
const detailsHref = computed(() => `/property-details/${route.params.slug}`);

function load() { fetchProperty(route.params.slug, selectedLanguage.value?.code); }
function trackWalkthrough() {
    window.axios.post('/chatbot/assist', { action: 'walkthrough_played', url: window.location.href }).catch(() => {});
}

onMounted(load);
watch(() => selectedLanguage.value?.code, load);
watch(() => property.value?.name, (name) => {
    if (name) document.title = `${t('property_details.walkthrough_title', 'Cinematic walkthrough')} — ${name} | MW Realty`;
});
</script>

<template>
    <main class="mw-wt-page">
        <div class="mw-wt-page__box">
            <div class="mw-wt-page__head">
                <div class="mw-wt-page__title">
                    <span class="mw-wt-page__badge">{{ t('property_details.walkthrough_badge', 'AI film') }}</span>
                    <strong>{{ t('property_details.walkthrough_title', 'Cinematic walkthrough') }}</strong>
                    <span v-if="property" class="mw-wt-page__name">{{ property.name }}</span>
                </div>
                <a :href="detailsHref" class="mw-wt-page__back">{{ t('property_details.walkthrough_back', 'View property') }}</a>
            </div>

            <WalkthroughPlayer v-if="walkthrough" :clips="walkthrough.clips" :poster="walkthrough.poster" autoplay
                               :label="t('property_details.walkthrough_play', 'Start the walkthrough')" @started="trackWalkthrough">
                <template #error>{{ t('property_details.walkthrough_error', 'The video could not be loaded. Please try again later.') }}</template>
            </WalkthroughPlayer>
            <div v-else class="mw-wt-page__empty">
                <template v-if="loading">{{ t('property_details.walkthrough_loading', 'Loading the walkthrough…') }}</template>
                <template v-else-if="notFound || property">{{ t('property_details.walkthrough_missing', 'This property has no walkthrough yet.') }}</template>
            </div>

            <p class="mw-wt-page__text">{{ t('property_details.walkthrough_text', 'Walk through the property from room to room, as if you were there.') }}</p>
        </div>
    </main>
</template>

<style scoped>
.mw-wt-page{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:#0b1020;font-family:"Plus Jakarta Sans",sans-serif}
.mw-wt-page__box{width:min(1100px,100%);display:flex;flex-direction:column;gap:14px}
.mw-wt-page__head{display:flex;align-items:center;justify-content:space-between;gap:12px;color:#fff}
.mw-wt-page__title{display:flex;align-items:center;gap:10px;min-width:0;flex-wrap:wrap}
.mw-wt-page__title strong{font-size:18px;font-weight:700;color:#fff}
.mw-wt-page__badge{display:inline-flex;align-items:center;padding:3px 10px;border-radius:999px;background:linear-gradient(135deg,#b9233c,#e2556b);color:#fff;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}
.mw-wt-page__name{font-size:14px;color:rgba(255,255,255,.65);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:420px}
.mw-wt-page__back{flex:none;padding:8px 16px;border-radius:999px;background:rgba(255,255,255,.12);color:#fff;font-size:14px;font-weight:600;text-decoration:none;transition:background .2s}
.mw-wt-page__back:hover{background:#c1263f;color:#fff}
.mw-wt-page__box :deep(.wt-player){border-radius:16px;overflow:hidden;box-shadow:0 30px 80px rgba(0,0,0,.5)}
.mw-wt-page__empty{aspect-ratio:16/9;display:grid;place-items:center;border-radius:16px;background:#141b30;color:rgba(255,255,255,.7);font-size:15px}
.mw-wt-page__text{margin:0;color:rgba(255,255,255,.65);font-size:14px;text-align:center}
@media (max-width:640px){.mw-wt-page{padding:14px}.mw-wt-page__name{max-width:200px}}
</style>
