<script setup>
// Top of the property page ("Mosaic Clean"): one big photo + four small ones, then the badges, title,
// location and key facts on the left and the price card on the right. Photos open in the Fancybox
// lightbox loaded by the site. The previous design is kept in PropertyDetailsOld.vue.
import { computed } from 'vue';
import { useStaticText } from '../../composables/useStaticText';
import CompareToggle from '../compare/CompareToggle.vue';

const props = defineProps({
    property: { type: Object, required: true },
    priceLabel: { type: String, default: '' },
    priceCurrency: { type: String, default: '' },
    priceAmount: { type: String, default: '' },
    priceFull: { type: String, default: '' },
    // { title, down?, downLabel?, amount?, amountFull?, per? } — instalment plans carry the parts; others just a title.
    planSummary: { type: Object, default: null },
    saved: { type: Boolean, default: false },
    saving: { type: Boolean, default: false },
    insightLabel: { type: String, default: '' },
    openHouse: { type: String, default: '' },
});
const emit = defineEmits(['save', 'brochure', 'market', 'availability', 'contact']);
const { t } = useStaticText();

const photos = computed(() => props.property.images || []);
const mosaic = computed(() => photos.value.slice(0, 5));

// Whole set in the lightbox, starting at photo `index`.
function openPhotos(index = 0) {
    const list = photos.value;
    if (!list.length) return;
    const items = list.map((src, i) => ({ src, caption: `${props.property.name} — photo ${i + 1}` }));
    if (window.Fancybox?.show) window.Fancybox.show(items, { startIndex: index });
    else window.open(list[index], '_blank');
}

const facts = computed(() => {
    const p = props.property;
    return [
        p.beds && { key: 'beds', icon: '/frontend/assets/images/icons/bed.svg', value: p.beds, label: t('property_details.meta_bedrooms_suffix', 'Bedrooms') },
        p.baths && { key: 'baths', icon: '/frontend/assets/images/icons/bathroom.svg', value: p.baths, label: t('property_details.meta_bathrooms_suffix', 'Bathrooms') },
        p.area && { key: 'area', icon: '/frontend/assets/images/icons/area.svg', value: p.area, label: t('property_details.pills.size', 'Size') },
        p.type && { key: 'type', icon: '/frontend/assets/images/icons/filter.svg', value: p.type, label: t('property_details.pills.type', 'Type') },
    ].filter(Boolean);
});

const statusLabel = computed(() => (props.property.listing_type === 'rent'
    ? t('property_details.for_rent', props.property.listing_type_label)
    : t('property_details.for_sale', props.property.listing_type_label)));
</script>

<template>
    <section class="mw-pdt">
        <div class="container-ctn">
            <div class="mw-pdt__mosaic" :class="`is-n${mosaic.length}`" v-ai-guide="{ key: 'property-gallery', order: 8, label: t('assistant_guide.targets.property_gallery', 'Photos of the property — tap any photo to see them all.') }">
                <button v-for="(src, i) in mosaic" :key="i" type="button" class="mw-pdt__tile" @click="openPhotos(i)">
                    <img :src="src" :alt="`${property.name} — photo ${i + 1}`" :loading="i ? 'lazy' : 'eager'">
                </button>
                <div v-if="!mosaic.length" class="mw-pdt__tile mw-pdt__tile--empty"></div>
                <div class="mw-pdt__media">
                    <button v-if="photos.length" type="button" class="mw-pdt__chip mw-pdt__chip--strong" @click="openPhotos(0)">▦ {{ t('property_details.show_all_photos', 'Show all photos') }} ({{ photos.length }})</button>
                </div>
            </div>

            <div class="mw-pdt__info">
                <div class="mw-pdt__info-main">
                    <div class="mw-pdt__badges">
                        <span class="mw-pdt__badge">{{ statusLabel }}</span>
                        <span v-if="property.premium" class="mw-pdt__badge mw-pdt__badge--premium">{{ t('property_details.premium', 'Premium') }}</span>
                        <span v-if="property.upgraded" class="mw-pdt__badge mw-pdt__badge--upgraded">{{ t('property_details.upgraded', 'Upgraded') }}</span>
                        <a v-if="insightLabel" href="#market" class="mw-pdt__badge mw-pdt__badge--good" @click.prevent="emit('market')">{{ insightLabel }}</a>
                        <a v-if="openHouse" href="#availability" class="mw-pdt__badge mw-pdt__badge--live" @click.prevent="emit('availability')"><i></i>{{ openHouse }}</a>
                    </div>
                    <h1 class="mw-pdt__title">{{ property.name }}</h1>
                    <p class="mw-pdt__loc"><img src="/frontend/assets/images/icons/location.svg" alt="" width="16" height="16">{{ property.location }}</p>
                    <ul class="mw-pdt__facts">
                        <li v-for="f in facts" :key="f.key"><img :src="f.icon" alt="" width="20" height="20"><strong>{{ f.value }}</strong><span>{{ f.label }}</span></li>
                    </ul>
                </div>
                <aside class="mw-pdt__card" v-ai-guide="{ key: 'property-price', order: 10, label: t('assistant_guide.targets.property_price', 'The price, with the key facts. Change the currency at the top if you like.') }">
                    <span class="mw-pdt__price-label">{{ priceLabel }}</span>
                    <strong class="mw-pdt__price" :title="priceFull || null"><small v-if="priceCurrency">{{ priceCurrency }}</small>{{ priceAmount }}</strong>
                    <div v-if="planSummary" class="mw-pdt__plan">
                        <span class="mw-pdt__plan-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M16 3v4M8 3v4M3 10h18"/><path d="M8.5 15l2.2 2.2 4.8-4.8"/></svg>
                        </span>
                        <span class="mw-pdt__plan-body">
                            <span class="mw-pdt__plan-title">{{ planSummary.title }}</span>
                            <span v-if="planSummary.down" class="mw-pdt__plan-line">
                                <b class="mw-pdt__plan-down">{{ planSummary.down }}</b> {{ planSummary.downLabel }}
                                <i class="mw-pdt__plan-dot" aria-hidden="true"></i>
                                <b class="mw-pdt__plan-amt" :title="planSummary.amountFull">{{ planSummary.amount }}</b> {{ planSummary.per }}
                            </span>
                        </span>
                    </div>
                    <div class="mw-pdt__actions">
                        <button type="button" class="mw-property__save mw-pdt__pill" :class="{ 'is-saved': saved }" :aria-pressed="saved ? 'true' : 'false'"
                            :aria-label="saved ? t('property_details.saved_aria', 'Remove from saved properties') : t('property_details.save_aria', 'Save property')"
                            :disabled="saving" @click="emit('save')">
                            <img :src="saved ? '/frontend/assets/images/icons/heart-filled.svg' : '/frontend/assets/images/icons/heart.svg'" alt="" width="18" height="18">
                            {{ saved ? t('property_details.saved', 'Saved') : t('property_details.save', 'Save') }}
                        </button>
                        <CompareToggle class="mw-pdt__pill" :property="property" large standalone v-ai-guide="{ key: 'property-compare', order: 14, label: t('assistant_guide.targets.property_compare', 'Add it to Compare to see it side by side with other properties.') }" />
                    </div>
                    <button type="button" class="mw-pdt__cta" @click="emit('contact')">{{ t('property_details.contact_agent', 'Contact agent') }}</button>
                    <button v-if="property.brochure_available" type="button" class="mw-pdt__ghost" @click="emit('brochure')">↓ {{ t('property_details.download_brochure', 'Download brochure') }}</button>
                </aside>
            </div>
        </div>
    </section>
</template>

<style>
.mw-pdt{margin-top:clamp(64px,4.85vw,74px);padding-top:clamp(16px,1.6vw,24px);background:#fff;font-family:"Plus Jakarta Sans",sans-serif;color:#141415}
.mw-pdt img{max-width:100%}
.mw-pdt__badges{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px}
.mw-pdt__badge{display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:999px;background:#b9233c;color:#fff!important;font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;text-decoration:none;line-height:1.4}
.mw-pdt__badge--premium{background:linear-gradient(135deg,#c9a24a,#9a7424)}
.mw-pdt__badge--upgraded{background:#244373}
.mw-pdt__badge--good{background:#e8f6ee;color:#1f7a45!important}
.mw-pdt__badge--live{background:#fff4e5;color:#a55a00!important}
.mw-pdt__badge--live i{width:7px;height:7px;border-radius:50%;background:#f08c00;animation:mwPdtPulse 1.6s infinite}
@keyframes mwPdtPulse{50%{opacity:.3}}
.mw-pdt__title{margin:0 0 8px;font-size:clamp(26px,2.6vw,42px);font-weight:700;line-height:1.15;color:#244373}
.mw-pdt__loc{display:flex;align-items:center;gap:6px;margin:0 0 18px;font-size:15px;color:#55606d}
.mw-pdt__facts{display:flex;flex-wrap:wrap;gap:10px;margin:0;padding:0;list-style:none}
.mw-pdt__facts li{display:flex;align-items:center;gap:8px;padding:10px 14px;border:1px solid #e1e8ed;border-radius:12px;font-size:14px;background:#fff}
.mw-pdt__facts li strong{font-weight:700;color:#141415}
.mw-pdt__facts li span{color:#6b7785}

/* photos */
.mw-pdt__mosaic{position:relative;display:grid;grid-template-columns:2fr 1fr 1fr;grid-template-rows:1fr 1fr;gap:8px;height:clamp(320px,36vw,540px);border-radius:18px;overflow:hidden}
.mw-pdt__tile{position:relative;padding:0;border:0;background:#eef2f5;overflow:hidden;cursor:zoom-in}
.mw-pdt__tile img{width:100%;height:100%;object-fit:cover;transition:transform .5s}
.mw-pdt__tile:hover img{transform:scale(1.05)}
.mw-pdt__tile:first-child{grid-row:span 2}
.mw-pdt__mosaic.is-n1{grid-template-columns:1fr}
.mw-pdt__mosaic.is-n2,.mw-pdt__mosaic.is-n3{grid-template-columns:2fr 1fr}
.mw-pdt__mosaic.is-n2 .mw-pdt__tile:nth-child(2){grid-row:span 2}
.mw-pdt__mosaic.is-n4 .mw-pdt__tile:nth-child(4){grid-column:span 2}
/* bottom-left: the price card covers the bottom-right of the photos */
.mw-pdt__media{position:absolute;left:16px;bottom:16px;display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-start;max-width:55%;z-index:2}
.mw-pdt__chip{display:inline-flex;align-items:center;gap:6px;height:36px;padding:0 14px;border:0;border-radius:999px;background:rgba(255,255,255,.94);color:#141415!important;font:700 13px "Plus Jakarta Sans",sans-serif;text-decoration:none;cursor:pointer;box-shadow:0 4px 14px rgba(0,0,0,.12);opacity:1!important}
.mw-pdt__chip--strong{background:#141415;color:#fff!important}
.mw-pdt__chip svg{flex:none;opacity:1!important}
.mw-pdt__chip--ai{background:linear-gradient(135deg,#c1263f,#244373);color:#fff!important}
.mw-pdt__tours{position:absolute;right:16px;top:16px;display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end;max-width:60%;z-index:2}

/* details + price card */
.mw-pdt__info{display:grid;grid-template-columns:minmax(0,1fr) 380px;gap:clamp(24px,3vw,48px);align-items:start;padding:clamp(24px,2.4vw,36px) 0 8px}
/* the price card rises about half its height into the photos */
.mw-pdt__card{position:relative;z-index:3;margin-top:clamp(-190px,-11vw,-120px);padding:24px;border:1px solid #e1e8ed;border-radius:18px;background:#fff;box-shadow:0 24px 50px rgba(20,30,50,.18)}
.mw-pdt__price-label{display:block;font-size:12px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#6b7785}
.mw-pdt__price{display:flex;align-items:baseline;gap:8px;font-size:clamp(28px,2.4vw,38px);font-weight:800;line-height:1.2;color:#141415}
.mw-pdt__price small{font-size:.5em;font-weight:700;color:#244373}
/* Payment plan: a highlighted green box — light sweep, icon bob, the figures pop in. */
.mw-pdt__plan{position:relative;overflow:hidden;display:flex;align-items:center;gap:12px;margin:12px 0 0;padding:10px 14px;border-radius:12px;background:linear-gradient(120deg,#e9f8ef 0%,#f3fbf6 55%,#e6f4ff 100%);border:1px solid #cdebd9;color:#14532d;animation:mwPlanIn .7s cubic-bezier(.2,.9,.3,1.1) .2s both}
.mw-pdt__plan::after{content:"";position:absolute;top:0;bottom:0;left:-60%;width:45%;background:linear-gradient(100deg,transparent,rgba(255,255,255,.85),transparent);transform:skewX(-20deg);animation:mwPlanSweep 4.5s ease-in-out 1.2s infinite;pointer-events:none}
.mw-pdt__plan-icon{flex-shrink:0;width:36px;height:36px;border-radius:10px;display:inline-flex;align-items:center;justify-content:center;color:#fff;background:linear-gradient(135deg,#1f9d55,#0f766e);box-shadow:0 6px 14px rgba(31,157,85,.3);animation:mwPlanBob 3s ease-in-out infinite}
.mw-pdt__plan-body{display:flex;flex-direction:column;gap:2px;min-width:0}
.mw-pdt__plan-title{font-size:11.5px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#1f7a45}
.mw-pdt__plan-line{display:flex;flex-wrap:wrap;align-items:baseline;gap:4px;font-size:14px;font-weight:600;color:#3f4b57}
.mw-pdt__plan-down,.mw-pdt__plan-amt{display:inline-block;font-size:17px;font-weight:800;animation:mwPlanPop .6s cubic-bezier(.3,1.6,.5,1) both}
.mw-pdt__plan-down{color:#15803d;animation-delay:.6s}
.mw-pdt__plan-amt{background:linear-gradient(90deg,#244373,#b9233c,#244373);background-size:200% 100%;-webkit-background-clip:text;background-clip:text;color:transparent;animation:mwPlanPop .6s cubic-bezier(.3,1.6,.5,1) .8s both,mwPlanFlow 4s linear 1.4s infinite}
.mw-pdt__plan-dot{width:4px;height:4px;margin:0 4px;border-radius:50%;background:#9ccfb1;align-self:center}
@keyframes mwPlanIn{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}
@keyframes mwPlanSweep{0%{left:-60%}35%,100%{left:130%}}
@keyframes mwPlanBob{0%,100%{transform:translateY(0)}50%{transform:translateY(-3px)}}
@keyframes mwPlanPop{from{opacity:0;transform:scale(.6)}to{opacity:1;transform:none}}
@keyframes mwPlanFlow{to{background-position:200% 0}}
@media (prefers-reduced-motion:reduce){.mw-pdt__plan,.mw-pdt__plan::after,.mw-pdt__plan-icon,.mw-pdt__plan-down,.mw-pdt__plan-amt{animation:none}}
.mw-pdt__actions{display:flex;gap:10px;margin-top:16px}
/* Save and Compare: identical white buttons, side by side */
.mw-pdt__actions>.mw-pdt__pill{flex:1 1 0;display:inline-flex!important;align-items:center;justify-content:center;gap:8px;height:44px!important;margin:0!important;padding:0 12px!important;border:1px solid #d6dee7!important;border-radius:12px!important;background:#fff!important;color:#244373!important;box-shadow:none!important;font:700 14px/1 "Plus Jakarta Sans",sans-serif!important;opacity:1!important;cursor:pointer;transition:border-color .2s}
.mw-pdt__actions>.mw-pdt__pill:hover{border-color:#244373!important}
.mw-pdt__actions>.mw-pdt__pill.is-saved{color:#b9233c!important}
.mw-pdt__actions>.mw-pdt__pill.is-on{color:#1f7a45!important;border-color:#1f9d55!important}
.mw-pdt__actions>.mw-pdt__pill .mw-cmp__lbl{font:inherit!important}
.mw-pdt__cta{width:100%;height:46px;margin-top:12px;padding:0 20px;border:0;border-radius:12px;background:#244373;color:#fff!important;font:700 15px "Plus Jakarta Sans",sans-serif;cursor:pointer;opacity:1!important;transition:background .2s}
.mw-pdt__cta:hover{background:#1a3358}
.mw-pdt__ghost{width:100%;height:44px;margin-top:10px;padding:0 18px;border:1px solid #c9d3dc;border-radius:12px;background:#fff;color:#244373!important;font:700 14px "Plus Jakarta Sans",sans-serif;cursor:pointer;opacity:1!important}

@media (max-width:991px){
  .mw-pdt__info{grid-template-columns:1fr}
  .mw-pdt__card{margin-top:0}
  .mw-pdt__media{max-width:none;right:16px}
  .mw-pdt__mosaic{grid-template-columns:1fr 1fr!important;grid-template-rows:2fr 1fr;height:clamp(300px,70vw,460px)}
  .mw-pdt__mosaic .mw-pdt__tile:first-child{grid-column:span 2;grid-row:auto}
  .mw-pdt__mosaic .mw-pdt__tile:nth-child(n+4){display:none}
}
</style>
