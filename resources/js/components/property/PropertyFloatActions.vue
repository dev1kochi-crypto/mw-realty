<template>
    <Teleport to="body">
        <!-- One frosted dock on the screen's side, halfway down — 360° video on top, Compare below. -->
        <nav class="mw-dock" :aria-label="t('property_details.quick_actions', 'Quick actions')">
            <!-- 360°: the listing's tours — AI walkthrough, video tour, 360° virtual tour (only those it has).
                 One tour → opens it; several → a menu slides out beside the button (hover or click). -->
            <div v-if="tours.length" ref="tourEl" class="mw-dock__tours" :class="{ 'is-open': toursOpen }"
                 @mouseenter="hoverOpen(true)" @mouseleave="hoverOpen(false)">
                <component :is="tours.length === 1 ? 'a' : 'button'" class="mw-dock__btn mw-dock__btn--video"
                    v-bind="tours.length === 1 ? { href: tours[0].href, target: '_blank', rel: 'noopener' } : { type: 'button', 'aria-haspopup': 'menu', 'aria-expanded': toursOpen ? 'true' : 'false' }"
                    :title="tours.length === 1 ? tours[0].label : t('property_details.tours', 'Tours')"
                    :aria-label="tours.length === 1 ? tours[0].label : t('property_details.tours', 'Tours')" v-ai-guide="guide"
                    @click="tours.length > 1 && (toursOpen = !toursOpen)">
                    <span class="mw-dock__ic" aria-hidden="true">
                        <!-- "360°" with a curved arrow sweeping round underneath it. -->
                        <svg class="mw-dock__360" viewBox="0 0 24 24">
                            <text class="mw-dock__360-num" x="11.6" y="11.2" text-anchor="middle">360</text>
                            <circle class="mw-dock__line mw-dock__360-deg" cx="20.6" cy="5" r="1.35" stroke-width="1.1"/>
                            <path class="mw-dock__line mw-dock__360-back" d="M21.2 11.6c.5 2.6-1.1 4.9-3.9 6.2" stroke-width="2.2" stroke-linecap="round"/>
                            <path class="mw-dock__line mw-dock__360-arc" d="M2.8 11.6C2.3 15.8 7.2 18.9 13.6 19" stroke-width="2.4" stroke-linecap="round"/>
                            <path class="mw-dock__360-head" d="M13 15.9l4.2 3.1-4.2 3.1z"/>
                        </svg>
                    </span>
                    <span class="mw-dock__cap">360°<template v-if="tours.length > 1"> · {{ tours.length }}</template></span>
                </component>
                <div v-if="tours.length > 1" class="mw-dock__menu" role="menu" :aria-label="t('property_details.tours', 'Tours')">
                    <a v-for="(tour, i) in tours" :key="tour.key" :href="tour.href" target="_blank" rel="noopener" role="menuitem"
                       class="mw-dock__tour" :class="`mw-dock__tour--${tour.key}`" :style="{ '--i': i }" @click="toursOpen = false">
                        <span class="mw-dock__tour-ic" aria-hidden="true">
                            <svg v-if="tour.key === 'ai'" viewBox="0 0 24 24"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3z"/></svg>
                            <svg v-else-if="tour.key === 'video'" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                            <svg v-else viewBox="0 0 24 24" class="mw-dock__tour-globe"><ellipse cx="12" cy="12" rx="9" ry="4"/><path d="M12 3a9 9 0 0 1 0 18M12 3a9 9 0 0 0 0 18"/></svg>
                        </span>
                        <span class="mw-dock__tour-txt"><strong>{{ tour.label }}</strong><small>{{ tour.note }}</small></span>
                    </a>
                </div>
            </div>

            <button ref="cmpBtn" type="button" class="mw-dock__btn mw-dock__btn--compare"
                :class="{ 'is-on': inCompare, 'is-sending': sending, 'is-shake': shake }"
                :title="inCompare ? t('compare.added', 'Comparing') : t('compare.add', 'Compare')"
                :aria-label="inCompare ? t('compare.added', 'Comparing') : t('compare.add', 'Compare')"
                :aria-pressed="String(inCompare)" @click="onCompare">
                <span class="mw-dock__ic" aria-hidden="true">
                    <!-- Two opposite half-arrows that slide past each other. -->
                    <svg v-if="!inCompare" viewBox="0 0 24 24" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
                        <path class="mw-dock__line mw-dock__arrow-a" d="M3 9h18l-5.5-5.5"/>
                        <path class="mw-dock__line mw-dock__arrow-b" d="M21 15H3l5.5 5.5"/>
                    </svg>
                    <svg v-else class="mw-dock__tick" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l5 5L20 7"/></svg>
                </span>
                <span :key="count" class="mw-dock__cap mw-dock__count">{{ count }}/{{ COMPARE_MAX }}</span>
            </button>
        </nav>
    </Teleport>
</template>

<script setup>
/**
 * Property page › "360° video" + "Compare" in one frosted dock on the left edge of the screen
 * (right edge in Arabic), halfway down, always visible. The video opens the cinematic walkthrough page
 * in a new tab; its icon is "360°" with an arrow sweeping round under it. Compare adds / removes the
 * listing and shows the count; on add, the button bounces and sparks, and a little card of the listing
 * flies into its slot in the compare tray. When the list is full the button shakes.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { COMPARE_MAX, useCompare } from '../../composables/useCompare';
import { useStaticText } from '../../composables/useStaticText';

const props = defineProps({
    property: { type: Object, required: true },
    hasVideo: { type: Boolean, default: false },
    videoHref: { type: String, default: '#' },
    // [{ key: 'video' | '360', href }] — the listing's own video tour and 360° virtual tour links.
    tourLinks: { type: Array, default: () => [] },
});

const { t } = useStaticText();
const { items, has, toggle } = useCompare();

const cmpBtn = ref(null);
const sending = ref(false);
const shake = ref(false);

const count = computed(() => items.value.length);
const inCompare = computed(() => !!props.property?.slug && has(props.property.slug));
// The tours this listing has, in this order: AI walkthrough, video tour, 360° virtual tour.
const tours = computed(() => {
    const list = [];
    if (props.hasVideo) list.push({ key: 'ai', href: props.videoHref, label: t('property_details.ai_walkthrough', 'AI walkthrough'), note: t('property_details.ai_walkthrough_note', 'A short film made from the photos') });
    const video = props.tourLinks.find((l) => l.key === 'video');
    if (video) list.push({ key: 'video', href: video.href, label: t('property_details.video_tour', 'Video tour'), note: t('property_details.video_tour_note', 'Watch the agent\'s video') });
    const vr = props.tourLinks.find((l) => l.key === '360');
    if (vr) list.push({ key: '360', href: vr.href, label: t('property_details.virtual_tour_360', '360° virtual tour'), note: t('property_details.virtual_tour_note', 'Walk around inside') });
    return list;
});
const toursOpen = ref(false);
const tourEl = ref(null);
let hoverTimer = null;
// Mouse: opens on hover, closes shortly after leaving (so moving onto the menu keeps it open).
function hoverOpen(on) {
    if (!window.matchMedia?.('(hover: hover)').matches) return;
    clearTimeout(hoverTimer);
    hoverTimer = setTimeout(() => { toursOpen.value = on; }, on ? 0 : 220);
}
function onDocDown(e) { if (toursOpen.value && !tourEl.value?.contains(e.target)) toursOpen.value = false; }
function onKey(e) { if (e.key === 'Escape') toursOpen.value = false; }
onMounted(() => { document.addEventListener('pointerdown', onDocDown); document.addEventListener('keydown', onKey); });
onBeforeUnmount(() => { document.removeEventListener('pointerdown', onDocDown); document.removeEventListener('keydown', onKey); clearTimeout(hoverTimer); });
const guide = computed(() => ({ key: 'property-walkthrough', order: 9, label: t('assistant_guide.targets.property_walkthrough', 'Take a cinematic walk through this home — a short film made from its photos.') }));

const SPARK_COLORS = ['#c1263f', '#1fa85a', '#f5b400', '#2b5286'];
const reducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

function pulse(flag, ms) {
    flag.value = false;
    requestAnimationFrame(() => {
        flag.value = true;
        setTimeout(() => { flag.value = false; }, ms);
    });
}

async function onCompare() {
    const adding = !inCompare.value;
    const ok = toggle(props.property);
    if (!ok) { pulse(shake, 500); return; } // list full
    if (!adding) return;

    pulse(sending, 750);
    if (reducedMotion()) return;
    const origin = iconCentre();
    sparks(origin);
    await nextTick();
    flyToTray(origin);
}

function iconCentre() {
    const r = cmpBtn.value?.querySelector('.mw-dock__ic')?.getBoundingClientRect();
    return r ? { x: r.left + r.width / 2, y: r.top + r.height / 2 } : null;
}

/** A ring of coloured sparks bursting out of the compare icon. */
function sparks(origin) {
    if (!origin) return;
    for (let i = 0; i < 10; i++) {
        const s = document.createElement('span');
        s.className = 'mw-dock-spark';
        s.style.background = SPARK_COLORS[i % SPARK_COLORS.length];
        s.style.left = `${origin.x - 3.5}px`;
        s.style.top = `${origin.y - 3.5}px`;
        document.body.appendChild(s);
        const a = (i / 10) * Math.PI * 2;
        const r = 34 + Math.random() * 14;
        s.animate([
            { transform: 'translate(0,0) scale(1)', opacity: 1 },
            { transform: `translate(${Math.cos(a) * r}px, ${Math.sin(a) * r}px) scale(.3)`, opacity: 0 },
        ], { duration: 650, easing: 'ease-out' }).onfinish = () => s.remove();
    }
}

/** A small card of the listing flies in an arc from the button into its slot in the compare tray. */
function flyToTray(origin) {
    if (!origin) return;
    const slots = document.querySelectorAll('.mw-compare-tray__item:not(.mw-compare-tray__item--empty)');
    const slot = slots[slots.length - 1];
    const to = slot ? slot.getBoundingClientRect() : { left: window.innerWidth / 2 - 24, top: window.innerHeight - 70, width: 48, height: 48 };

    const image = props.property.image || props.property.images?.[0];
    const card = document.createElement('div');
    card.className = 'mw-dock-fly';
    if (image) card.style.backgroundImage = `url("${String(image).replace(/"/g, '%22')}")`;
    document.body.appendChild(card);

    const half = 28;
    const x0 = origin.x - half;
    const y0 = origin.y - half;
    const x1 = to.left + 24 - half;
    const y1 = to.top + to.height / 2 - half;

    if (slot) slot.style.opacity = '0'; // revealed when the card lands

    card.animate([
        { transform: `translate(${x0}px, ${y0}px) scale(.4)`, opacity: 0, borderRadius: '50%' },
        { transform: `translate(${x0 + 24}px, ${y0 - 30}px) scale(1.12) rotate(-8deg)`, opacity: 1, borderRadius: '50%', offset: 0.18 },
        { transform: `translate(${x0 + (x1 - x0) * 0.45}px, ${Math.min(y0, y1) - 120}px) scale(1) rotate(10deg)`, opacity: 1, borderRadius: '30%', offset: 0.55 },
        { transform: `translate(${x1}px, ${y1}px) scale(.72)`, opacity: 1, borderRadius: '10px' },
    ], { duration: 950, easing: 'cubic-bezier(.45,.05,.35,1)', fill: 'forwards' }).onfinish = () => {
        card.remove();
        if (!slot) return;
        slot.style.opacity = '';
        slot.animate([
            { transform: 'scale(.85)', boxShadow: '0 0 0 0 rgba(31,168,90,.55)' },
            { transform: 'scale(1.06)', boxShadow: '0 0 0 8px rgba(31,168,90,0)', offset: 0.6 },
            { transform: 'scale(1)', boxShadow: '0 0 0 0 rgba(31,168,90,0)' },
        ], { duration: 550, easing: 'ease-out' });
    };
}
</script>

<style>
/* ---------- Two separate bubbles (no card behind them) ---------- */
.mw-dock{--navy:#203f68;--video-bg:linear-gradient(140deg,#ef5470,#a3172f);--cmp-bg:linear-gradient(140deg,#3566a6,#132a4a);--ok-bg:linear-gradient(140deg,#34c97a,#138346);--ok:#1fa85a;position:fixed;left:14px;top:50%;z-index:3800;display:flex;flex-direction:column;gap:20px;font-family:"Plus Jakarta Sans",sans-serif;transform:translateY(-50%);animation:mw-dock-in .55s cubic-bezier(.3,1.4,.5,1) .2s both}

.mw-dock__btn{position:relative;display:flex;flex-direction:column;align-items:center;padding:0;border:0;background:transparent;color:var(--navy);font-family:inherit;text-decoration:none;cursor:pointer;-webkit-tap-highlight-color:transparent}
.mw-dock__btn:hover,.mw-dock__btn:focus-visible{color:var(--navy);outline:none}
.mw-dock__btn:focus-visible .mw-dock__ic{box-shadow:0 0 0 3px #fff,0 0 0 5px var(--navy),0 10px 24px rgba(10,20,35,.3)}

.mw-dock__ic{display:grid;place-items:center;width:50px;height:50px;border-radius:50%;color:#fff;box-shadow:0 0 0 3px rgba(255,255,255,.92),0 10px 24px rgba(10,20,35,.3);transition:transform .25s cubic-bezier(.3,1.5,.5,1)}
.mw-dock__btn:hover .mw-dock__ic{transform:scale(1.08)}
.mw-dock__ic svg{display:block;width:20px;height:20px}
/* Icons always pure white (site styles must not recolour them). */
.mw-dock__ic svg path{fill:#fff !important}
.mw-dock__ic svg .mw-dock__line,.mw-dock__ic svg.mw-dock__tick path{fill:none !important;stroke:#fff !important}
.mw-dock__ic svg text{fill:#fff !important}
/* Caption chip overlapping the bubble's bottom edge — readable on any photo. */
.mw-dock__cap{position:relative;z-index:1;margin-top:-9px;padding:2px 7px;border-radius:999px;background:#fff;color:var(--navy);font-size:10px;font-weight:800;line-height:1.4;letter-spacing:.02em;box-shadow:0 3px 8px rgba(10,20,35,.22)}

/* 360° video: "360°" with an arrow that sweeps round underneath, again and again. */
.mw-dock__btn--video .mw-dock__ic{background:var(--video-bg)}
.mw-dock__btn--video .mw-dock__ic svg{width:30px;height:30px;overflow:visible}
.mw-dock__btn--video .mw-dock__cap{color:#c1263f}
.mw-dock__360-num{font:800 9.6px/1 "Plus Jakarta Sans",sans-serif;letter-spacing:-.4px;transform-box:fill-box;transform-origin:center;animation:mw-dock-360-turn 2.8s ease-in-out infinite}
.mw-dock__360-arc{stroke-dasharray:15;animation:mw-dock-360-arc 2.8s ease-in-out infinite}
.mw-dock__360-head{transform-box:fill-box;transform-origin:left center;animation:mw-dock-360-head 2.8s ease-in-out infinite}
.mw-dock__360-back{stroke-dasharray:8;animation:mw-dock-360-back 2.8s ease-in-out infinite}
.mw-dock__360-deg{animation:mw-dock-360-deg 2.8s ease-in-out infinite}
@keyframes mw-dock-360-arc{0%{stroke-dashoffset:15}40%,85%{stroke-dashoffset:0}100%{stroke-dashoffset:-15}}
@keyframes mw-dock-360-head{0%,30%{opacity:0;transform:translateX(-3px) scale(.5)}42%,85%{opacity:1;transform:none}100%{opacity:0;transform:translateX(3px)}}
@keyframes mw-dock-360-back{0%,45%{stroke-dashoffset:8;opacity:0}62%,85%{stroke-dashoffset:0;opacity:1}100%{stroke-dashoffset:0;opacity:0}}
@keyframes mw-dock-360-turn{0%,100%{transform:scaleX(1)}50%{transform:scaleX(.86)}}
@keyframes mw-dock-360-deg{0%,100%{transform:translateY(0)}50%{transform:translateY(-1px)}}

/* Tours menu: slides out to the right of the 360° button, one row per tour. */
.mw-dock__tours{position:relative;display:flex;justify-content:center}
.mw-dock__menu{position:absolute;left:calc(100% + 14px);top:50%;display:flex;flex-direction:column;gap:8px;padding:10px;border-radius:18px;background:rgba(255,255,255,.96);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);box-shadow:0 18px 44px rgba(10,20,35,.28);opacity:0;visibility:hidden;transform:translate(-10px,-50%) scale(.96);transform-origin:left center;transition:opacity .22s ease,transform .28s cubic-bezier(.3,1.4,.5,1),visibility .22s}
.mw-dock__menu::before{content:"";position:absolute;left:-6px;top:50%;width:12px;height:12px;margin-top:-6px;background:inherit;transform:rotate(45deg);border-radius:2px}
.mw-dock__menu::after{content:"";position:absolute;right:100%;top:0;bottom:0;width:16px}
.mw-dock__tours.is-open .mw-dock__menu{opacity:1;visibility:visible;transform:translate(0,-50%) scale(1)}
.mw-dock__tour{position:relative;display:flex;align-items:center;gap:12px;min-width:230px;padding:9px 14px 9px 9px;border-radius:12px;color:#141415!important;text-decoration:none;opacity:0;transform:translateX(-8px);transition:background .2s,opacity .25s ease calc(var(--i) * 60ms + 60ms),transform .3s ease calc(var(--i) * 60ms + 60ms)}
.mw-dock__tours.is-open .mw-dock__tour{opacity:1;transform:none}
.mw-dock__tour:hover{background:#f2f5f9}
.mw-dock__tour-ic{display:grid;place-items:center;width:38px;height:38px;flex:none;border-radius:50%;background:linear-gradient(140deg,#3566a6,#132a4a);box-shadow:0 6px 14px rgba(10,20,35,.2)}
.mw-dock__tour--ai .mw-dock__tour-ic{background:linear-gradient(140deg,#c1263f,#244373)}
.mw-dock__tour--video .mw-dock__tour-ic{background:linear-gradient(140deg,#ef5470,#a3172f)}
.mw-dock__tour-ic svg{width:18px;height:18px}
.mw-dock__tour-ic svg path{fill:#fff!important}
.mw-dock__tour-ic svg.mw-dock__tour-globe *{fill:none!important;stroke:#fff!important;stroke-width:2;stroke-linecap:round}
.mw-dock__tour-txt{display:flex;flex-direction:column;line-height:1.25}
.mw-dock__tour-txt strong{font-size:14px;font-weight:700;color:#141415}
.mw-dock__tour-txt small{font-size:12px;color:#6b7785}
[dir="rtl"] .mw-dock__menu{left:auto;right:calc(100% + 14px);transform-origin:right center}
[dir="rtl"] .mw-dock__menu::before{left:auto;right:-6px}

/* Compare: arrows swap; green with a tick once added. */
.mw-dock__btn--compare .mw-dock__ic{background:var(--cmp-bg)}
.mw-dock__arrow-a{animation:mw-dock-swap-a 2s ease-in-out infinite}
.mw-dock__arrow-b{animation:mw-dock-swap-b 2s ease-in-out infinite}
.mw-dock__btn--compare.is-on .mw-dock__ic{background:var(--ok-bg)}
.mw-dock__btn--compare.is-on .mw-dock__count{color:var(--ok)}
.mw-dock__tick path{stroke-dasharray:24;animation:mw-dock-draw .45s ease-out both}
.mw-dock__count{animation:mw-dock-pop .45s cubic-bezier(.3,1.8,.5,1) both}

/* Click → bounce; list full → shake. */
.mw-dock__btn.is-sending .mw-dock__ic{animation:mw-dock-send .7s cubic-bezier(.3,1.5,.5,1)}
.mw-dock__btn.is-shake .mw-dock__ic{animation:mw-dock-shake .5s ease-in-out}

/* Sparks + flying listing card (live on <body>). */
.mw-dock-spark{position:fixed;z-index:4001;width:7px;height:7px;border-radius:50%;pointer-events:none}
.mw-dock-fly{position:fixed;left:0;top:0;z-index:4000;width:56px;height:56px;border:3px solid #fff;border-radius:50%;background:linear-gradient(140deg,#3566a6,#132a4a) center/cover no-repeat;box-shadow:0 14px 30px rgba(16,28,45,.35),0 0 0 4px rgba(31,168,90,.35);pointer-events:none;will-change:transform}

@keyframes mw-dock-in{from{opacity:0;transform:translate(-30px,-50%) scale(.85)}to{opacity:1;transform:translateY(-50%)}}
@keyframes mw-dock-swap-a{0%,100%{transform:translateX(-2px)}50%{transform:translateX(2px)}}
@keyframes mw-dock-swap-b{0%,100%{transform:translateX(2px)}50%{transform:translateX(-2px)}}
@keyframes mw-dock-draw{from{stroke-dashoffset:24}to{stroke-dashoffset:0}}
@keyframes mw-dock-pop{from{transform:scale(.4)}to{transform:scale(1)}}
@keyframes mw-dock-send{0%{transform:scale(1)}25%{transform:scale(.78)}55%{transform:scale(1.2)}100%{transform:scale(1)}}
@keyframes mw-dock-shake{0%,100%{transform:translateX(0)}20%{transform:translateX(-5px)}40%{transform:translateX(5px)}60%{transform:translateX(-3px)}80%{transform:translateX(2px)}}

/* Arabic: on the right edge. */
[dir="rtl"] .mw-dock{left:auto;right:14px;animation-name:mw-dock-in-rtl}
@keyframes mw-dock-in-rtl{from{opacity:0;transform:translate(30px,-50%) scale(.85)}to{opacity:1;transform:translateY(-50%)}}

@media (max-width:767px){
    .mw-dock{left:10px;gap:16px}
    [dir="rtl"] .mw-dock{right:10px}
    .mw-dock__ic{width:42px;height:42px}
    .mw-dock__btn--video .mw-dock__ic svg{width:26px;height:26px}
    .mw-dock__ic svg{width:17px;height:17px}
    .mw-dock__cap{font-size:9.5px;margin-top:-8px}
}
@media (prefers-reduced-motion:reduce){
    .mw-dock,.mw-dock *{animation:none !important;transition:none !important}
}
</style>
