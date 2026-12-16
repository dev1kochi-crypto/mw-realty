<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import router from '../router';
import { useGuide } from '../composables/useGuide';
import { useChatbot } from '../composables/useChatbot';
import { useStaticText } from '../composables/useStaticText';

// The assistant on the page itself: it flies to a part of the page, lights it up and explains it
// (one step from the chat — "here's the calculator" — or a tour for someone new), and greets
// first-time visitors. The chat panel (ChatWidget) is the other half; both are the same assistant.

const { steps, index, active, rect, welcomeShown, startTour, next, back, stop } = useGuide();
const { isOpen, open } = useChatbot();
const { t } = useStaticText();
const botName = window.MW_CHATBOT_NAME || 'Noor';

const AVATAR = 56;
const GAP = 14;
const viewport = ref({ w: window.innerWidth, h: window.innerHeight });
const onResize = () => { viewport.value = { w: window.innerWidth, h: window.innerHeight }; };
const compact = computed(() => viewport.value.w < 640);

// Helper + speech bubble are placed together, always OUTSIDE the lit-up target (never over it):
// to its right, its left, below or above — the first side with room for both. While the page is
// still scrolling to the target (no rect yet) they keep their last spot; they start at the chat launcher.
const PAD = 8;          // spotlight padding around the target
const BUBBLE_W = 300;
const bubbleEl = ref(null);
const bubbleH = ref(140);
let bubbleObserver = null;
watch(bubbleEl, (el) => {
    bubbleObserver?.disconnect();
    if (!el || !('ResizeObserver' in window)) return;
    bubbleObserver = new ResizeObserver(() => { bubbleH.value = el.offsetHeight || 140; });
    bubbleObserver.observe(el);
});

const launcher = () => ({ left: viewport.value.w - AVATAR - 22, top: viewport.value.h - AVATAR - 22 });
const lastLayout = ref({ avatar: launcher(), bubble: { left: viewport.value.w - AVATAR - 32 - BUBBLE_W, top: viewport.value.h - 180 }, point: 'right' });
const layout = computed(() => {
    const r = rect.value;
    if (!r) return lastLayout.value;
    const { w, h } = viewport.value;
    const bw = Math.min(BUBBLE_W, w - 32);
    const bh = bubbleH.value;
    const T = { top: r.top - PAD, left: r.left - PAD, right: r.left + r.width + PAD, bottom: r.top + Math.min(r.height, h) + PAD };
    const minTop = 72;
    const clamp = (v, lo, hi) => Math.min(Math.max(v, lo), Math.max(lo, hi));
    const unitW = AVATAR + 10 + bw;           // helper + bubble side by side
    const unitH = Math.max(AVATAR, bh);
    // Vertical position for a side placement: centred on the visible part of the target.
    const visTop = Math.max(T.top, minTop);
    const visBottom = Math.min(T.bottom, h - 12);
    const sideTop = clamp((visTop + visBottom) / 2 - unitH / 2, minTop, h - unitH - 12);

    // Right of the target: target ← helper · bubble
    if (w - T.right - GAP >= unitW + 12) {
        const left = T.right + GAP;
        return { avatar: { left, top: sideTop + (unitH - AVATAR) / 2 }, bubble: { left: left + AVATAR + 10, top: sideTop }, point: 'left' };
    }
    // Left of the target: bubble · helper → target
    if (T.left - GAP >= unitW + 12) {
        const avatarLeft = T.left - GAP - AVATAR;
        return { avatar: { left: avatarLeft, top: sideTop + (unitH - AVATAR) / 2 }, bubble: { left: avatarLeft - 10 - bw, top: sideTop }, point: 'right' };
    }
    // Below / above the target: helper · bubble in a row, lined up with the target.
    const rowLeft = clamp(T.left, 12, w - unitW - 12);
    if (h - T.bottom - GAP >= unitH + 12) {
        const top = T.bottom + GAP;
        return { avatar: { left: rowLeft, top }, bubble: { left: rowLeft + AVATAR + 10, top }, point: 'up' };
    }
    if (T.top - GAP - minTop >= unitH) {
        const top = T.top - GAP - unitH;
        return { avatar: { left: rowLeft, top: top + unitH - AVATAR }, bubble: { left: rowLeft + AVATAR + 10, top }, point: 'down' };
    }
    // The target fills the screen: use the roomiest strip at the edge (covers as little as possible).
    const spaceBelow = h - T.bottom;
    const spaceAbove = T.top - minTop;
    const top = spaceBelow >= spaceAbove ? h - unitH - 12 : minTop;
    return { avatar: { left: rowLeft, top: top + (unitH - AVATAR) / 2 }, bubble: { left: rowLeft + AVATAR + 10, top }, point: spaceBelow >= spaceAbove ? 'up' : 'down' };
});
watch(layout, (l) => { lastLayout.value = l; });
const spot = computed(() => layout.value.avatar);

// Phones: a sheet across the screen, at the bottom — or at the top when the target is in the lower half.
const sheetOnTop = computed(() => {
    const r = rect.value;
    return !!r && r.top + Math.min(r.height, viewport.value.h) / 2 > viewport.value.h / 2;
});
const bubbleStyle = computed(() => {
    if (compact.value) return sheetOnTop.value ? { top: '72px', bottom: 'auto' } : {};
    const b = layout.value.bubble;
    return { top: `${b.top}px`, left: `${b.left}px` };
});

const spotlightStyle = computed(() => {
    const r = rect.value;
    if (!r) return null;
    const pad = 8;
    return { top: `${r.top - pad}px`, left: `${r.left - pad}px`, width: `${r.width + pad * 2}px`, height: `${Math.min(r.height, viewport.value.h) + pad * 2}px` };
});

const step = computed(() => steps.value[index.value] || null);
const isLast = computed(() => index.value >= steps.value.length - 1);

function askMe() {
    stop();
    open();
}

// --- First visit (phones): the helper comes out, waves and offers to show them around.
const WELCOME_KEY = 'mw-ai-welcomed';
const welcome = ref(false);
// Shared with the chat widget, so its page nudge doesn't pop up behind this card.
watch(welcome, (w) => { welcomeShown.value = w; });
let welcomeTimer = null;

function welcomed() {
    try { return window.localStorage.getItem(WELCOME_KEY) === '1'; } catch { return true; }
}
function markWelcomed() {
    try { window.localStorage.setItem(WELCOME_KEY, '1'); } catch { /* private mode */ }
}

function showMeAround() {
    welcome.value = false;
    markWelcomed();
    isOpen.value = false;
    startTour(t('assistant_guide.tour_intro', 'Let me show you around.'));
}
function welcomeAsk() {
    welcome.value = false;
    markWelcomed();
    open();
}
function welcomeLater() {
    welcome.value = false;
    markWelcomed();
}

// A step of the guide hides the chat panel so the page can be seen; Escape ends the guide.
watch(active, (a) => { if (a) { welcome.value = false; isOpen.value = false; } });
watch(isOpen, (o) => { if (o) { welcome.value = false; if (active.value) stop(); } });
const onKey = (e) => {
    if (e.key === 'Escape' && active.value) stop();
    if (active.value && e.key === 'ArrowRight') isLast.value ? stop() : next();
    if (active.value && e.key === 'ArrowLeft') back();
};
// Going to another page ends the guide there (a tour, or a pointer at a part of the old page). The
// chat's open_page points on the new page only after it has loaded, so that still works.
const stopOnNavigate = router.afterEach((to, from) => { if (active.value && to.path !== from.path) stop(); });

onMounted(() => {
    window.addEventListener('resize', onResize);
    document.addEventListener('keydown', onKey);
    // Opening the home page: on a computer the chat opens by itself, its welcome card showing what the
    // assistant can do; on a phone (where the open chat covers the page) this smaller hello appears instead.
    // Only when the site is opened (or reloaded) on the home page — never on other pages.
    router.isReady().then(() => {
        if (router.currentRoute.value.name !== 'home') return;
        welcomeTimer = window.setTimeout(() => {
            if (router.currentRoute.value.name !== 'home') return;
            if (isOpen.value || active.value) return;
            if (window.innerWidth >= 768) {
                markWelcomed();
                open();
            } else {
                welcome.value = true;
            }
        }, 2500);
    });
});
onBeforeUnmount(() => {
    window.removeEventListener('resize', onResize);
    document.removeEventListener('keydown', onKey);
    window.clearTimeout(welcomeTimer);
    bubbleObserver?.disconnect();
    stopOnNavigate();
    stop();
});
</script>

<template>
    <div class="mw-guide" :class="{ 'is-compact': compact }">
        <!-- First visit: the helper says hello. -->
        <transition name="mw-guide-pop">
            <div v-if="welcome && !active" class="mw-guide__welcome" role="dialog" :aria-label="t('assistant_guide.welcome_aria', 'Meet your assistant')">
                <div class="mw-guide__avatar mw-guide__avatar--wave" aria-hidden="true">
                    <svg viewBox="0 0 48 48" width="40" height="40" fill="none"><line x1="24" y1="6.5" x2="24" y2="12" stroke="#fff" stroke-width="2.4" stroke-linecap="round"/><circle class="mw-guide__antenna" cx="24" cy="5" r="3.2" fill="#fff"/><rect x="8.5" y="12" width="31" height="26" rx="10" fill="#fff"/><rect x="12.5" y="16.5" width="23" height="15" rx="7.5" fill="#244373"/><ellipse class="mw-guide__eye" cx="19" cy="23" rx="2.6" ry="3" fill="#7fe3ff"/><ellipse class="mw-guide__eye" cx="29" cy="23" rx="2.6" ry="3" fill="#7fe3ff"/><path d="M20.5 27.6c1 .9 2.2 1.3 3.5 1.3s2.5-.4 3.5-1.3" stroke="#7fe3ff" stroke-width="1.8" stroke-linecap="round"/></svg>
                </div>
                <div class="mw-guide__welcome-body">
                    <p class="mw-guide__welcome-title">{{ t('assistant_guide.welcome_title', 'Hi, I\'m {name}!').replace('{name}', botName) }}</p>
                    <p class="mw-guide__welcome-text">{{ t('assistant_guide.welcome_text', 'New here? I can show you around, take you to any page, or search and filter properties for you — just type or talk.') }}</p>
                    <div class="mw-guide__actions">
                        <button type="button" class="mw-guide__btn mw-guide__btn--solid" @click="showMeAround">{{ t('assistant_guide.show_around', 'Show me around') }}</button>
                        <button type="button" class="mw-guide__btn" @click="welcomeAsk">{{ t('assistant_guide.ask', 'Ask {name}').replace('{name}', botName) }}</button>
                        <button type="button" class="mw-guide__btn mw-guide__btn--link" @click="welcomeLater">{{ t('assistant_guide.later', 'Not now') }}</button>
                    </div>
                </div>
            </div>
        </transition>

        <template v-if="active && step">
            <!-- The part of the page being explained, lit up (clicks go through to it). -->
            <div v-if="spotlightStyle" class="mw-guide__spotlight" :style="spotlightStyle" aria-hidden="true"></div>

            <!-- The helper flies to it and points. -->
            <div class="mw-guide__avatar mw-guide__avatar--flying" :class="`is-pointing-${layout.point}`" :style="{ transform: `translate(${spot.left}px, ${spot.top}px)` }" aria-hidden="true">
                <svg viewBox="0 0 48 48" width="40" height="40" fill="none"><line x1="24" y1="6.5" x2="24" y2="12" stroke="#fff" stroke-width="2.4" stroke-linecap="round"/><circle class="mw-guide__antenna" cx="24" cy="5" r="3.2" fill="#fff"/><rect x="8.5" y="12" width="31" height="26" rx="10" fill="#fff"/><rect x="12.5" y="16.5" width="23" height="15" rx="7.5" fill="#244373"/><ellipse class="mw-guide__eye" cx="19" cy="23" rx="2.6" ry="3" fill="#7fe3ff"/><ellipse class="mw-guide__eye" cx="29" cy="23" rx="2.6" ry="3" fill="#7fe3ff"/><path d="M20.5 27.6c1 .9 2.2 1.3 3.5 1.3s2.5-.4 3.5-1.3" stroke="#7fe3ff" stroke-width="1.8" stroke-linecap="round"/></svg>
                <span class="mw-guide__pointer"></span>
            </div>

            <div ref="bubbleEl" class="mw-guide__bubble" :style="bubbleStyle" role="dialog" aria-live="polite" :aria-label="t('assistant_guide.region_aria', 'Website guide')">
                <button type="button" class="mw-guide__close" :aria-label="t('assistant_guide.close', 'Close guide')" @click="stop">&times;</button>
                <p class="mw-guide__text" dir="auto">{{ step.text }}</p>
                <div class="mw-guide__foot">
                    <span v-if="steps.length > 1" class="mw-guide__count">{{ index + 1 }} / {{ steps.length }}</span>
                    <div class="mw-guide__actions">
                        <button v-if="steps.length > 1 && index > 0" type="button" class="mw-guide__btn" @click="back">{{ t('assistant_guide.back', 'Back') }}</button>
                        <button v-if="steps.length > 1 && !isLast" type="button" class="mw-guide__btn mw-guide__btn--solid" @click="next">{{ t('assistant_guide.next', 'Next') }}</button>
                        <button v-else type="button" class="mw-guide__btn mw-guide__btn--solid" @click="stop">{{ t('assistant_guide.done', 'Got it') }}</button>
                        <button type="button" class="mw-guide__btn mw-guide__btn--link" @click="askMe">{{ t('assistant_guide.ask', 'Ask {name}').replace('{name}', botName) }}</button>
                    </div>
                </div>
            </div>
        </template>
    </div>
</template>

<style>
.mw-guide { font-family: "Plus Jakarta Sans", sans-serif; }

.mw-guide__spotlight {
    position: fixed;
    z-index: 3990;
    border-radius: 14px;
    pointer-events: none;
    box-shadow: 0 0 0 9999px rgba(16, 22, 44, 0.42);
    outline: 3px solid rgba(255, 255, 255, 0.9);
    transition: top 0.35s ease, left 0.35s ease, width 0.35s ease, height 0.35s ease;
    animation: mwGuideGlow 1.8s ease-in-out infinite;
}
@keyframes mwGuideGlow {
    0%, 100% { outline-color: rgba(255, 255, 255, 0.9); }
    50% { outline-color: rgba(185, 35, 60, 0.95); }
}

.mw-guide__avatar {
    width: 56px;
    height: 56px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #b9233c 0%, #244373 100%);
    box-shadow: 0 10px 26px rgba(31, 35, 64, 0.35);
    flex-shrink: 0;
}
.mw-guide__avatar--flying {
    position: fixed;
    top: 0;
    left: 0;
    z-index: 4001;
    pointer-events: none;
    transition: transform 0.75s cubic-bezier(0.34, 1.3, 0.5, 1);
}
.mw-guide__avatar--flying svg { animation: mwGuideBob 2.2s ease-in-out infinite; }
/* A little arm pointing at the target. */
.mw-guide__pointer {
    position: absolute;
    top: 50%;
    right: -12px;
    width: 0;
    height: 0;
    border-top: 7px solid transparent;
    border-bottom: 7px solid transparent;
    border-left: 12px solid #244373;
    transform: translateY(-50%);
    animation: mwGuidePoint 0.9s ease-in-out infinite;
}
.mw-guide__avatar--flying.is-pointing-left .mw-guide__pointer {
    right: auto;
    left: -12px;
    border-left: 0;
    border-right: 12px solid #b9233c;
    animation-name: mwGuidePointLeft;
}
.mw-guide__avatar--flying.is-pointing-up .mw-guide__pointer,
.mw-guide__avatar--flying.is-pointing-down .mw-guide__pointer {
    top: auto;
    right: auto;
    left: 50%;
    border-left: 7px solid transparent;
    border-right: 7px solid transparent;
    animation-name: mwGuidePointUp;
}
.mw-guide__avatar--flying.is-pointing-up .mw-guide__pointer { top: -12px; border-top: 0; border-bottom: 12px solid #b9233c; }
.mw-guide__avatar--flying.is-pointing-down .mw-guide__pointer { bottom: -12px; border-bottom: 0; border-top: 12px solid #244373; animation-name: mwGuidePointDown; }
@keyframes mwGuidePointUp {
    0%, 100% { transform: translate(-50%, 0); }
    50% { transform: translate(-50%, -4px); }
}
@keyframes mwGuidePointDown {
    0%, 100% { transform: translate(-50%, 0); }
    50% { transform: translate(-50%, 4px); }
}
.mw-guide__eye { transform-box: fill-box; transform-origin: center; animation: mwBotBlink 4.5s infinite; }
.mw-guide__antenna { transform-box: fill-box; transform-origin: center; animation: mwBotAntenna 1.6s ease-in-out infinite; }
@keyframes mwGuideBob {
    0%, 100% { transform: translateY(0) rotate(0); }
    50% { transform: translateY(-3px) rotate(-4deg); }
}
@keyframes mwGuidePoint {
    0%, 100% { transform: translate(0, -50%); }
    50% { transform: translate(4px, -50%); }
}
@keyframes mwGuidePointLeft {
    0%, 100% { transform: translate(0, -50%); }
    50% { transform: translate(-4px, -50%); }
}

.mw-guide__bubble {
    position: fixed;
    z-index: 4002;
    width: min(300px, calc(100vw - 32px));
    padding: 14px 14px 12px;
    border-radius: 14px;
    background: #fff;
    box-shadow: 0 16px 40px rgba(16, 22, 44, 0.28);
    animation: mwGuideIn 0.35s cubic-bezier(0.2, 0.9, 0.3, 1.3);
    transition: top 0.45s cubic-bezier(0.2, 0.8, 0.2, 1), left 0.45s cubic-bezier(0.2, 0.8, 0.2, 1);
}
.mw-guide.is-compact .mw-guide__bubble {
    left: 12px;
    right: 12px;
    bottom: 88px;
    width: auto;
}
.mw-guide__close {
    position: absolute;
    top: 6px;
    right: 8px;
    border: 0;
    background: none;
    font-size: 20px;
    line-height: 1;
    color: #9aa0ab;
    cursor: pointer;
}
.mw-guide__text {
    margin: 0 18px 10px 0;
    font-size: 13.5px;
    line-height: 1.5;
    color: #1f2340;
}
.mw-guide__foot { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.mw-guide__count { font-size: 11px; font-weight: 700; color: #9aa0ab; }
.mw-guide__actions { display: flex; flex-wrap: wrap; gap: 6px; margin-inline-start: auto; }
.mw-guide__btn {
    padding: 6px 12px;
    border: 1px solid #d9dfe8;
    border-radius: 999px;
    background: #fff;
    color: #244373;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
}
.mw-guide__btn:hover { border-color: #b9233c; color: #b9233c; }
.mw-guide__btn--solid { border-color: transparent; background: linear-gradient(90deg, #b9233c 0%, #244373 100%); color: #fff; }
.mw-guide__btn--solid:hover { color: #fff; filter: brightness(1.08); }
.mw-guide__btn--link { border-color: transparent; background: none; color: #6b7094; }

.mw-guide__welcome {
    position: fixed;
    right: 20px;
    bottom: 90px;
    z-index: 4002;
    display: flex;
    gap: 12px;
    width: min(360px, calc(100vw - 24px));
    padding: 16px;
    border-radius: 16px;
    background: #fff;
    box-shadow: 0 18px 48px rgba(16, 22, 44, 0.3);
}
/* Same gradient frame as the chat nudge card. */
.mw-guide__welcome::before,
.mw-guide__bubble::before {
    content: "";
    position: absolute;
    inset: 0;
    padding: 1.5px;
    border-radius: inherit;
    background: linear-gradient(135deg, #b9233c, #ffd36e 45%, #244373);
    -webkit-mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);
    -webkit-mask-composite: xor;
    mask-composite: exclude;
    pointer-events: none;
}
.mw-guide__avatar--wave svg { animation: mwGuideWave 1.4s ease-in-out 3; transform-origin: 50% 80%; }
@keyframes mwGuideWave {
    0%, 100% { transform: rotate(0); }
    20% { transform: rotate(-14deg); }
    40% { transform: rotate(12deg); }
    60% { transform: rotate(-8deg); }
    80% { transform: rotate(6deg); }
}
.mw-guide__welcome-title { margin: 0 0 4px; font-size: 15px; font-weight: 800; color: #1f2340; }
.mw-guide__welcome-text { margin: 0 0 12px; font-size: 13px; line-height: 1.5; color: #4b5070; }
.mw-guide__welcome .mw-guide__actions { margin-inline-start: 0; }
@media (max-width: 480px) {
    .mw-guide__welcome { right: 12px; bottom: 82px; }
}

@keyframes mwGuideIn {
    from { opacity: 0; transform: translateY(8px) scale(0.95); }
    to { opacity: 1; transform: none; }
}
.mw-guide-pop-enter-active { transition: opacity 0.3s ease, transform 0.4s cubic-bezier(0.2, 0.9, 0.3, 1.3); }
.mw-guide-pop-leave-active { transition: opacity 0.2s ease, transform 0.2s ease; }
.mw-guide-pop-enter-from, .mw-guide-pop-leave-to { opacity: 0; transform: translateY(16px) scale(0.9); }

@media (prefers-reduced-motion: reduce) {
    .mw-guide__spotlight, .mw-guide__avatar--flying svg, .mw-guide__pointer, .mw-guide__eye,
    .mw-guide__antenna, .mw-guide__avatar--wave svg, .mw-guide__bubble { animation: none; }
    .mw-guide__avatar--flying { transition: none; }
}
</style>
