import { ref } from 'vue';

// The on-page assistant: an animated helper that moves across the page to a part of it (a "guide
// target"), lights it up and explains it in a speech bubble — one step ("here's the mortgage
// calculator") or a tour of the whole page for someone new. Rendered by AssistantGuide.vue;
// module-level so the chat (useChatbot) can point at things too.
//
// Targets are marked in the page templates with v-ai-guide="{ key, label, order }" — the label is
// already in the page language. A property page's own section tabs count as targets too.

/** v-ai-guide: marks an element the assistant can point at and include in the page tour. */
export const vAiGuide = {
    mounted: setGuideData,
    updated: setGuideData,
};
function setGuideData(el, { value, oldValue }) {
    if (!value?.key) {
        if (oldValue?.key) ['aiGuide', 'aiLabel', 'aiOrder'].forEach((name) => delete el.dataset[name]);
        return;
    }
    el.dataset.aiGuide = value.key;
    el.dataset.aiLabel = value.label || '';
    el.dataset.aiOrder = String(value.order ?? 50);
}

const visible = (el) => !!el && el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden';

/** Every target on the current page: { key, label, el, order } (`order` < 80 = page content, 80+ = header). */
export function guideTargets() {
    const marked = [...document.querySelectorAll('[data-ai-guide]')]
        .filter(visible)
        .map((el) => ({ key: el.dataset.aiGuide, label: el.dataset.aiLabel, el, order: Number(el.dataset.aiOrder) || 50 }));
    // Property page: each section tab ("Mortgage & Investment", "Location & Nearby" …) is a place to go.
    const tabs = [...document.querySelectorAll('[data-property-tab]')]
        .map((tab) => ({ tab, el: document.getElementById(tab.dataset.propertyTab) }))
        .filter(({ el }) => visible(el))
        .map(({ tab, el }, i) => ({ key: `section-${tab.dataset.propertyTab}`, label: tab.textContent.trim(), el, order: 60 + i, tab }));
    const seen = new Set();
    return [...marked, ...tabs].filter((t) => (seen.has(t.key) ? false : seen.add(t.key)));
}

/** Page order: as the parts appear on the page, top to bottom (header first). */
const byPagePosition = (a, b) => (a.el === b.el ? 0 : (a.el.compareDocumentPosition(b.el) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1));

/** The targets as the chat sends them (`page.sections`), so the AI can say "it's here" and point. */
export function guideSections() {
    return guideTargets().map(({ key, label }) => ({ key, label }));
}

// --- Guide state, read by AssistantGuide.vue.
const steps = ref([]);   // [{ key, label, text, el }]
const index = ref(0);
const active = ref(false);
const rect = ref(null);  // where the current target is on screen
// The first-visit hello on phones (AssistantGuide) is on screen — the chat's page nudge stays away meanwhile.
const welcomeShown = ref(false);

let tracking = null;

/** Height the site header covers at the top of the screen (0 when it scrolls away with the page). */
function headerOffset() {
    const header = document.querySelector('.mw-header');
    if (!header) return 0;
    const { position } = getComputedStyle(header);
    return position === 'fixed' || position === 'sticky' ? Math.max(0, header.getBoundingClientRect().bottom) : 0;
}

// Only the part of the target that is on screen is lit up: a long list or section taller than the
// screen is shown from its top, never centred with its top cut off above the screen.
function measure() {
    const el = steps.value[index.value]?.el;
    if (!el || !el.isConnected) { rect.value = null; return; }
    const r = el.getBoundingClientRect();
    const top = Math.max(r.top, headerOffset());
    const bottom = Math.min(r.bottom, window.innerHeight);
    rect.value = bottom > top
        ? { top, left: r.left, width: r.width, height: bottom - top }
        : { top: r.top, left: r.left, width: r.width, height: r.height };
}

/** Where the page should be scrolled for the target: centred below the header when it fits, else its top just under the header. */
function targetScrollY(el) {
    const r = el.getBoundingClientRect();
    const offset = headerOffset() + 16;
    const room = window.innerHeight - offset;
    const top = r.height <= room - 24 ? offset + (room - r.height) / 2 : offset;
    const max = document.documentElement.scrollHeight - window.innerHeight;
    return Math.round(Math.min(Math.max(0, window.scrollY + r.top - top), Math.max(0, max)));
}

let settling = null;

/**
 * Brings the target on screen. The page can change height while it scrolls (images and sections
 * loading on the way), which leaves a long scroll short of the target or past it — so once the
 * scroll stops, the position is checked again and corrected (a few times at most).
 */
function scrollToTarget(el, i, corrections = 3) {
    window.clearTimeout(settling);
    window.scrollTo({ top: targetScrollY(el), behavior: 'smooth' });
    let last = -1;
    let still = 0;
    const check = () => {
        if (!active.value || index.value !== i || !el.isConnected) return;
        const y = Math.round(window.scrollY);
        still = y === last ? still + 1 : 0;
        last = y;
        if (still < 2) { settling = window.setTimeout(check, 120); return; }
        if (corrections > 0 && Math.abs(targetScrollY(el) - y) > 24) scrollToTarget(el, i, corrections - 1);
    };
    settling = window.setTimeout(check, 200);
}

function track() {
    measure();
    tracking = window.requestAnimationFrame(track);
}

function show(i) {
    index.value = i;
    const step = steps.value[i];
    if (!step) return stop();
    rect.value = null;
    // A property section goes through its tab (keeps the sticky-header offset right).
    if (step.tab) step.tab.click();
    else scrollToTarget(step.el, i);
    window.cancelAnimationFrame(tracking);
    // Let the scroll settle before the helper flies over, then follow the element while it moves.
    window.setTimeout(() => { if (active.value && index.value === i) track(); }, 450);
}

/** Points at one part of the page, with `text` (or the part's own label) in the bubble. */
function pointAt(key, text) {
    const target = guideTargets().find((t) => t.key === key);
    if (!target) return false;
    steps.value = [{ ...target, text: text || target.label }];
    active.value = true;
    show(0);
    return true;
}

const HEADER_ORDER = 80; // v-ai-guide order 80+ = site header (menu, login, language, currency)
const isHomePage = () => /^\/(?:[a-z]{2}(?:-[a-z]{2})?\/?)?$/i.test(window.location.pathname);

/**
 * The header's menu button (its label in data-guide-menu): on small windows it stands in for the header's
 * own targets, which are hidden there, so a tour of a page with nothing else to show still shows something.
 */
function menuButtonTarget() {
    const el = [...document.querySelectorAll('[data-guide-menu]')].find(visible);
    return el ? [{ key: 'menu-button', label: el.dataset.guideMenu, el, order: HEADER_ORDER }] : [];
}

/**
 * A tour of this page: every target in order, each explained by its label. The header (menu, login,
 * language, currency) is toured only on the home page — elsewhere the tour is about this page's content.
 */
function startTour(intro) {
    // A box marked as a property card on hover (AssistantSpot) but holding other targets is a whole section, not a card.
    const found = guideTargets();
    const marked = found.filter((t) => !t.el.dataset.aiProperty || !found.some((o) => o.el !== t.el && t.el.contains(o.el)));
    const all = marked.length ? marked : menuButtonTarget();
    const content = all.filter((t) => t.order < HEADER_ORDER);
    const targets = (isHomePage() || !content.length ? all : content).sort(byPagePosition);
    if (!targets.length) return false;
    steps.value = targets.map((t, i) => ({ ...t, text: i === 0 && intro ? `${intro} ${t.label}` : t.label }));
    active.value = true;
    show(0);
    return true;
}

function next() { show(index.value + 1); }
function back() { if (index.value > 0) show(index.value - 1); }

function stop() {
    active.value = false;
    steps.value = [];
    rect.value = null;
    window.cancelAnimationFrame(tracking);
    window.clearTimeout(settling);
}

/** Runs `fn` once the page after a navigation has drawn (lazy page chunks, data loading). */
function afterPageSettles(fn, tries = 12) {
    window.setTimeout(() => {
        if (guideTargets().length || tries <= 0) fn();
        else afterPageSettles(fn, tries - 1);
    }, 350);
}

export function useGuide() {
    return { steps, index, active, rect, welcomeShown, pointAt, startTour, next, back, stop, afterPageSettles };
}
