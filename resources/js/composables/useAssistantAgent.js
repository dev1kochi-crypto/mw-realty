import { computed, ref, watch } from 'vue';
import { useChatbot } from './useChatbot';
import { usePageContext } from './usePageContext';
import { usePropertyDetail } from './usePropertyDetail';
import { useStaticText } from './useStaticText';
import { useLanguages } from './useLanguages';
import { signalText } from '../components/insights/assessment';
import { useGuide } from './useGuide';

// The assistant as a guide on every page: one-tap actions that fit the page (chips), a short nudge
// beside the floating bot, and on a property page a "why this one" card from the listing's market
// verdict and buyer demand (GET /chatbot/highlights/{slug}). Module-level, like useChatbot, so it
// survives SPA navigation.

const { isOpen, open, sendMessage, pushLocal, trackAssist, currentLanguage, messages } = useChatbot();
const { route, pageType, spotlight } = usePageContext();
const { property } = usePropertyDetail();
const { t } = useStaticText();
const { selectedLanguage } = useLanguages();

// --- Property highlights, per slug + chat language (the server caches them too).
const highlightsCache = new Map();

function fetchHighlights(slug) {
    const key = `${slug}:${currentLanguage.value?.code || 'en'}`;
    if (!highlightsCache.has(key)) {
        highlightsCache.set(key, window.axios.get(`/chatbot/highlights/${encodeURIComponent(slug)}`, {
            params: { language: currentLanguage.value?.code, lang: selectedLanguage.value?.code },
        }).then(({ data }) => data).catch(() => { highlightsCache.delete(key); return null; }));
    }
    return highlightsCache.get(key);
}

/** One inviting line for the nudge: the AI teaser, else the strongest positive fact, else a plain offer. */
function teaserFor(card) {
    if (card?.teaser) return card.teaser;
    const positive = card?.signals?.find((s) => s.tone === 'positive');
    const ask = t('chat_widget.agent.highlights_ask', 'Want the key highlights?');
    if (positive) return `${signalText(t, positive)} — ${ask}`;
    if (card?.stats?.demand_level === 'high') return `${t('chat_widget.agent.high_demand', 'High buyer demand in this area')} — ${ask}`;
    return t('chat_widget.agent.nudge.property', 'Interested in this one? I can show you why it stands out.');
}

// --- Nudge: a speech bubble beside the closed bot, once per page per visit, after a short pause.
const NUDGE_DELAY = { property: 5000, listing: 7000, map: 7000, home: 9000, calculator: 9000, compare: 8000 };
const NUDGE_SHOWN_FOR = 14000;
const nudge = ref(null); // { text, cta, draft?, action: 'highlights' | 'open' }
let nudgeTimer = null;
let hideTimer = null;

function nudgeSeen(path) {
    try { return window.sessionStorage.getItem(`mw-ai-nudge:${path}`) === '1'; } catch { return false; }
}
function markNudgeSeen(path) {
    try { window.sessionStorage.setItem(`mw-ai-nudge:${path}`, '1'); } catch { /* private mode */ }
}

/** The nudge for a page: what the assistant says, its main button, and (optionally) a starter for the chat box. */
function defaultNudge(type) {
    const listing = {
        text: t('chat_widget.agent.nudge.listing', "Too many results? Tell me what matters and I'll narrow this list for you."),
        cta: t('chat_widget.agent.nudge_cta.listing', 'Narrow it down'),
    };
    return {
        home: {
            text: t('chat_widget.agent.nudge.home', "Tell me what you need — or just say it — and I'll search and filter for you."),
            cta: t('chat_widget.agent.nudge_cta.home', 'Find me a home'),
        },
        listing,
        map: listing,
        calculator: {
            text: t('chat_widget.agent.nudge.calculator', 'Got a budget in mind? I can find homes that fit it.'),
            cta: t('chat_widget.agent.nudge_cta.calculator', 'Find homes in my budget'),
            draft: t('chat_widget.agent.nudge_draft.calculator', 'Show me homes under AED '),
        },
        compare: {
            text: t('chat_widget.agent.nudge.compare', "Can't decide? Ask me anything about these listings."),
            cta: t('chat_widget.agent.nudge_cta.compare', 'Help me choose'),
        },
    }[type] || null;
}

function scheduleNudge() {
    window.clearTimeout(nudgeTimer);
    window.clearTimeout(hideTimer);
    nudge.value = null;
    const type = pageType.value;
    const path = route.value.path;
    if (!NUDGE_DELAY[type] || nudgeSeen(path)) return;

    nudgeTimer = window.setTimeout(async () => {
        // Never a second card next to the guide's first-visit hello (phones) or during a tour.
        if (isOpen.value || route.value.path !== path || guide.welcomeShown.value || guide.active.value) return;
        let next = null;
        if (type === 'property') {
            const card = await fetchHighlights(String(route.value.params.slug || ''));
            if (route.value.path !== path || isOpen.value) return;
            next = { text: teaserFor(card), action: 'highlights', cta: t('chat_widget.agent.nudge_cta.property', 'See the highlights') };
        } else {
            const page = defaultNudge(type);
            next = page ? { ...page, action: 'open' } : null;
        }
        if (!next) return;
        nudge.value = next;
        markNudgeSeen(path);
        hideTimer = window.setTimeout(() => { nudge.value = null; }, NUDGE_SHOWN_FOR);
    }, NUDGE_DELAY[type]);
}

watch(() => route.value.path, scheduleNudge);
watch(isOpen, (o) => { if (o) nudge.value = null; });

function dismissNudge() {
    nudge.value = null;
}

function acceptNudge() {
    const action = nudge.value?.action;
    nudge.value = null;
    if (action === 'highlights') showHighlights();
    else open();
}

// --- The highlights card as a chat message.
async function showHighlights() {
    await open();
    const slug = String(route.value.params.slug || '');
    if (!slug) return;
    const card = await fetchHighlights(slug);
    // Already the last thing in the chat (e.g. tapped twice) — don't repeat it.
    const last = messages.value[messages.value.length - 1];
    if (last?.highlights?.slug === slug) return;
    pushLocal({
        text: card?.teaser || t('chat_widget.agent.highlights_intro', 'Here\'s what stands out about {name}:').replace('{name}', property.value?.name || t('chat_widget.agent.this_property', 'this property')),
        highlights: card || { slug, signals: [], stats: {}, points: [] },
    });
    trackAssist('highlights_opened', { property_id: property.value?.id, title: property.value?.name });
}

/** Opens a section of the page (and on small screens moves the panel out of the way). */
function goTo(selector, title) {
    if (!spotlight(selector)) return false;
    trackAssist('section_opened', { property_id: pageType.value === 'property' ? property.value?.id : undefined, title });
    if (window.innerWidth < 768) isOpen.value = false;
    return true;
}

/** "Book a viewing": the page's own viewing form, or the enquiry form when there's no viewing button. */
function bookViewing() {
    const button = document.querySelector('.mw-property__viewing-btn');
    trackAssist('viewing_requested', { property_id: property.value?.id, title: property.value?.name });
    if (window.innerWidth < 768) isOpen.value = false;
    if (button) { button.click(); return; }
    spotlight('.mw-property-enquiry');
    window.setTimeout(() => document.getElementById('enquiry-name')?.focus({ preventScroll: true }), 600);
}

// --- Chips: what one tap can do on this page.
const guide = useGuide();
// The guide's first-visit hello (phones) or a tour takes over — any page nudge already up steps aside.
watch(() => guide.welcomeShown.value || guide.active.value, (busy) => { if (busy) nudge.value = null; });
function showMeAround() {
    trackAssist('tour_started', { title: document.title });
    guide.startTour(t('assistant_guide.tour_intro', 'Let me show you around.'));
}

const chips = computed(() => [
    { id: 'tour', label: t('assistant_guide.show_around', 'Show me around'), icon: 'compass', run: showMeAround },
    ...pageChips.value,
]);

const pageChips = computed(() => {
    const type = pageType.value;
    const ask = (label, message, icon = 'chat', id = null) => ({ id, label, icon, run: () => sendMessage(message ?? label) });

    if (type === 'property') {
        const isRent = property.value?.listing_type === 'rent';
        return [
            { icon: 'sparkle', label: t('chat_widget.agent.chip.why', 'Why this property?'), run: showHighlights, primary: true },
            { icon: 'calendar', label: t('chat_widget.agent.chip.viewing', 'Book a viewing'), run: bookViewing },
            isRent
                ? { icon: 'receipt', label: t('chat_widget.agent.chip.rental_costs', 'Rental costs'), run: () => goTo('#rental-costs', 'Rental costs') }
                : { icon: 'calculator', label: t('chat_widget.agent.chip.mortgage', 'Mortgage estimate'), run: () => goTo('#mortgage', 'Mortgage estimate') },
            { icon: 'chart', label: t('chat_widget.agent.chip.market', 'Price vs market'), run: () => goTo('#market', 'Market insights') },
            { icon: 'pin', label: t('chat_widget.agent.chip.nearby', 'What\'s nearby?'), run: () => goTo('#location', 'Location & nearby') },
            ask(t('chat_widget.agent.chip.similar', 'Similar properties'), t('chat_widget.agent.ask.similar', 'Show me similar properties to this one.'), 'homes'),
        ];
    }
    if (type === 'listing' || type === 'map') {
        return [
            ask(t('chat_widget.agent.chip.ready', 'Only ready to move in'), undefined, 'key'),
            ask(t('chat_widget.agent.chip.furnished', 'Only furnished'), undefined, 'sofa'),
            ask(t('chat_widget.agent.chip.cheaper', 'Something cheaper'), t('chat_widget.agent.ask.cheaper', 'Show me cheaper options than these.'), 'coin'),
            ask(t('chat_widget.agent.chip.bigger', 'One more bedroom'), t('chat_widget.agent.ask.bigger', 'Same search, but with one more bedroom.'), 'bed'),
        ];
    }
    if (type === 'home') {
        return [
            ask(t('chat_widget.agent.chip.home_1', '2-bed apartment in Dubai Marina'), t('chat_widget.agent.ask.home_1', 'Show me 2 bedroom apartments for sale in Dubai Marina on the listing page.'), 'building'),
            ask(t('chat_widget.agent.chip.home_2', 'Villas for rent'), t('chat_widget.agent.ask.home_2', 'Show me villas for rent on the listing page.'), 'home'),
            ask(t('chat_widget.agent.chip.home_3', 'Off-plan under AED 1.5M'), t('chat_widget.agent.ask.home_3', 'Show me off-plan properties under AED 1,500,000 on the listing page.'), 'crane'),
            ask(t('chat_widget.agent.chip.calculator', 'Mortgage calculator'), t('chat_widget.agent.ask.calculator', 'Take me to the mortgage calculator.'), 'calculator', 'calculator'),
        ];
    }
    return [
        ask(t('chat_widget.agent.chip.find', 'Find me a property'), t('chat_widget.agent.ask.find', 'Help me find a property.'), 'search', 'find'),
        ask(t('chat_widget.agent.chip.calculator', 'Mortgage calculator'), t('chat_widget.agent.ask.calculator', 'Take me to the mortgage calculator.'), 'calculator', 'calculator'),
        ask(t('chat_widget.agent.chip.agent', 'Find an agent'), t('chat_widget.agent.ask.agent', 'Take me to the agents page.'), 'user'),
        ask(t('chat_widget.agent.chip.process', 'How does buying work in the UAE?'), undefined, 'book'),
        ask(t('chat_widget.agent.chip.rent_or_buy', 'Should I rent or buy?'), undefined, 'scale'),
    ];
});

export function useAssistantAgent() {
    return { chips, nudge, acceptNudge, dismissNudge, showHighlights, showMeAround, bookViewing, goTo, scheduleNudge };
}
