import { computed, ref } from 'vue';
import { useStaticText } from './useStaticText';
import { useLanguages } from './useLanguages';
import { usePageContext } from './usePageContext';
import { guideTargets, useGuide } from './useGuide';
import router from '../router';

// Module-level (not per-component ref()) so the conversation and open/closed state survive SPA
// route navigation. The conversation itself lives on the server (Api\ChatbotController): a visitor
// asks their first question straight away, then gives their name / email / phone to keep going
// (startChat) — every message is saved, and reopening the widget (even after a reload) picks the
// latest conversation back up.
const messages = ref([]);
const loading = ref(false);
const isOpen = ref(false);
// null = not asked the server yet.
const identified = ref(null);
// The free question is used up — the next message needs their details first.
const detailsRequired = ref(false);
// The details form is on screen: only once they try to send while detailsRequired (never just
// for opening the chat). Their message waits in pendingMessage and goes out after the form.
const detailsPrompt = ref(false);
let pendingMessage = null;
const conversationId = ref(null);

// Chat language — separate from the website language: the assistant can chat in more languages
// than the site has (GET /chatbot/session → languages, from config('chatbot.languages')). Picked
// in the widget ("Choose your language"), remembered in this browser, and sent with every message
// so the AI replies in it. null = not picked yet → the widget shows the picker first.
const LANGUAGE_KEY = 'mw-chat-language';
const languages = ref([]);
const defaultLanguage = ref('en');
const language = ref(readLanguage());

function readLanguage() {
    try { return window.localStorage.getItem(LANGUAGE_KEY); } catch { return null; }
}

const currentLanguage = computed(() => languages.value.find((l) => l.code === language.value)
    || languages.value.find((l) => l.code === defaultLanguage.value)
    || null);

// Singleton, called once for this module (same pattern as the refs above), not per-usage —
// avoids re-registering a language-change watcher every time welcomeText()/sendMessage() runs.
const { t } = useStaticText();
const { selectedLanguage } = useLanguages();
const { isListing, pageContext, applyListingQuery, keepHandChanges, removedFilters, forgetRemoved, spotlight } = usePageContext();
const guide = useGuide();

// Bumped by clearMessages() so a reply still in flight when the visitor resets
// doesn't land in the fresh conversation a moment later — sendMessage() captures the generation
// it was sent under and only applies its result if nothing has reset the chat since.
let generation = 0;
let sessionRequest = null;

function welcomeText() {
    if (currentLanguage.value?.strings?.welcome) return currentLanguage.value.strings.welcome;
    const name = window.MW_CHATBOT_NAME || 'Noor';
    return t('chat_widget.welcome_message').replace('{name}', name);
}

/**
 * Picks the chat language. Before anything's been said the welcome is simply re-shown in it;
 * mid-conversation the assistant confirms the switch in the new language (the next reply follows).
 */
function chooseLanguage(code) {
    if (!languages.value.some((l) => l.code === code)) return;
    const changed = language.value !== code;
    language.value = code;
    try { window.localStorage.setItem(LANGUAGE_KEY, code); } catch { /* private mode etc. */ }
    if (!changed) return;
    if (messages.value.length <= 1) { // just the welcome
        freshConversation();
    } else {
        messages.value.push({ role: 'model', text: currentLanguage.value.strings.switched });
    }
}

function freshConversation() {
    // `welcome`: the widget shows it as its welcome card (what the assistant can do, one tap each).
    messages.value = [{ role: 'model', text: welcomeText(), welcome: true }];
}

/** GET /chatbot/session — who this browser is and the conversation to resume (once per page load). */
function loadSession() {
    sessionRequest ??= window.axios.get('/chatbot/session')
        .then(({ data }) => {
            identified.value = !!data.identified;
            detailsRequired.value = !!data.details_required;
            conversationId.value = data.conversation_id || null;
            languages.value = data.languages || [];
            defaultLanguage.value = data.default_language || 'en';
            // This browser's last pick wins; else the language the resumed conversation was in.
            if (!languages.value.some((l) => l.code === language.value)) language.value = data.language || null;
            freshConversation();
            (data.messages || []).forEach((m) => messages.value.push({ role: m.role, text: m.text, properties: m.properties || [] }));
        })
        .catch(() => {
            identified.value = false;
            freshConversation();
        })
        .finally(() => { sessionRequest = null; });

    return sessionRequest;
}

/** Opens the panel; resolves once the conversation is loaded (so a message added after it stays). */
function open() {
    isOpen.value = true;
    if (identified.value === null) {
        return loadSession();
    }
    if (messages.value.length === 0) {
        freshConversation();
    }
    return sessionRequest || Promise.resolve();
}

/**
 * The details form — carries on the same conversation, then sends the message they were trying to
 * send (or, with none waiting, says thanks). Throws the axios error for the widget to show.
 */
function startChat(details) {
    return window.axios.post('/chatbot/start', { ...details, conversation_id: conversationId.value }).then(({ data }) => {
        identified.value = true;
        detailsRequired.value = false;
        detailsPrompt.value = false;
        conversationId.value = data.conversation_id;
        if (pendingMessage) {
            const text = pendingMessage;
            pendingMessage = null;
            post(text);
        } else {
            const thanks = t('chat_widget.details_form.thanks', 'Thanks, {name}! What else would you like to know?');
            messages.value.push({ role: 'model', text: thanks.replace('{name}', String(data.name || '').split(' ')[0]) });
        }
        return data;
    });
}

/** The form's close button — the waiting message comes off the chat and is handed back for the input box. */
function dismissDetails() {
    detailsPrompt.value = false;
    const text = pendingMessage;
    pendingMessage = null;
    const last = messages.value[messages.value.length - 1];
    if (text && last?.role === 'user' && last.text === text) messages.value.pop();
    return text || '';
}

/** Shows their message and the details form; the message is sent once the form is done. */
function askForDetails(text) {
    pendingMessage = text;
    detailsPrompt.value = true;
}

/** "Delete" button in the widget header — the saved transcript is kept; a new conversation starts. */
function clearMessages() {
    generation += 1;
    loading.value = false;
    detailsPrompt.value = false;
    pendingMessage = null;
    freshConversation();
    conversationId.value = null;
    forgetRemoved(removedFilters());
    // Guests included — otherwise the server still hands the old anonymous chat back on reload.
    window.axios.post('/chatbot/reset')
        .then(({ data }) => { conversationId.value = data.conversation_id; })
        .catch(() => {});
}


/**
 * `focus` ({ key, label }): asked from the spot helper on one part of the page (AssistantSpot) — the
 * AI answers for that part, and a search it runs opens on the listing page straight away.
 */
function sendMessage(text, { focus = null } = {}) {
    const trimmed = text.trim();
    if (!trimmed || loading.value || detailsPrompt.value) return Promise.resolve();

    messages.value.push({ role: 'user', text: trimmed });
    if (detailsRequired.value) {
        askForDetails(trimmed);
        return Promise.resolve();
    }
    return post(trimmed, focus);
}

/** POST /chatbot/message for a message already shown in the chat. */
function post(trimmed, focus = null) {
    const requestGeneration = generation;
    loading.value = true;
    const page = pageContext();
    const removed = removedFilters();

    return window.axios.post('/chatbot/message', {
        message: trimmed,
        conversation_id: conversationId.value,
        language: currentLanguage.value?.code,
        lang: selectedLanguage.value?.code,
        // Where they are — "this property" questions, and the listing page's filters to refine.
        page: focus ? { ...page, focus } : page,
    })
        .then(({ data }) => {
            if (requestGeneration !== generation) return;
            conversationId.value = data.conversation_id || conversationId.value;
            forgetRemoved(removed);
            const sent = page.filters || {};
            const found = data.listing_query && Object.keys(data.listing_query).length ? data.listing_query : null;
            // They asked to take off a filter the search can't hold (the maximum size), unless they changed it since.
            const now = pageContext().filters || {};
            const remove = (data.remove_filters || []).filter((key) => now[key] && now[key] === sent[key]);
            // They dropped the page's last filter: it goes from the page too.
            const cleared = isListing.value && (!!data.clear_listing || remove.length > 0);
            // The search goes onto the listing page: in place when they're on it, else when they asked.
            const applied = cleared || (!!found && (isListing.value || !!data.open_listing));
            const query = applied && isListing.value ? keepHandChanges(found || {}, sent) : found;
            const listingQuery = query && Object.keys(query).length ? query : null;
            messages.value.push({
                role: 'model',
                text: data.reply,
                properties: data.properties || [],
                pagination: data.pagination || null,
                total: Number.isFinite(data.total) ? data.total : null, // all matches on the listing page
                listingQuery,
                applied,
            });
            detailsRequired.value = !!data.details_required;
            if (applied) showOnListing(listingQuery || {}, { reveal: !!focus, remove });
            // A search from the spot helper already took them to the results — no extra pointing on top.
            // From the spot helper the answer is shown right there: a search already opened the results, and
            // no guide pointer goes on top of it (only a move to another page is followed).
            const navigate = focus && data.navigate && !data.navigate.path ? null : data.navigate;
            if (navigate && !(focus && applied)) followNavigate(navigate, data.reply);
        })
        .catch((error) => {
            if (requestGeneration !== generation) return;
            if (error?.response?.data?.details_required) {
                // Free question already used (e.g. in another tab) — ask for details; it's sent after.
                identified.value = false;
                detailsRequired.value = true;
                askForDetails(trimmed);
                return;
            }
            messages.value.push({ role: 'model', text: currentLanguage.value?.strings?.error || t('chat_widget.generic_reply_error'), properties: [] });
        })
        .finally(() => {
            if (requestGeneration === generation) loading.value = false;
        });
}

// How each filter reads in the activity log; any other key shows its value as it is.
const aed = (v) => `AED ${Number(v).toLocaleString('en-US')}`;
const SUMMARY = {
    bedrooms: (v) => `${v} bed`,
    bathrooms: (v) => `${v} bath`,
    min_price: (v) => `from ${aed(v)}`,
    max_price: (v) => `up to ${aed(v)}`,
    min_sqft: (v) => `${v}+ sq.ft`,
};

/** A search's filters as one short line ("sale · Dubai Marina · 2 bed · up to AED 2,000,000") for the activity log. */
function querySummary(query) {
    return Object.entries(query).map(([key, value]) => (SUMMARY[key] ? SUMMARY[key](value) : value)).join(' · ');
}

/** Applies a reply's search to the listing page (in place there, else opens it) and logs it. */
/**
 * Puts the search on the listing page. `reveal` (a tap on "See all" / "Open the listing page"): also
 * close the chat and scroll to the results, glowing for a moment — even when those filters are
 * already applied (then only the scrolling happens).
 */
function showOnListing(listingQuery, { reveal = false, remove = [] } = {}) {
    trackAssist('filters_applied', { title: querySummary(listingQuery) });
    Promise.resolve(applyListingQuery(listingQuery, remove)).then(() => {
        if (!reveal) return;
        guide.afterPageSettles(() => spotlight('[data-properties-grid]'));
    });
    // The panel covers the page — step aside so they see the results (always on small screens).
    if (reveal || window.innerWidth < 768) isOpen.value = false;
}

/**
 * The assistant's open_page: go to the page (or stay), then fly over and point at the part they need —
 * the named section, or the new page's main part (page content before the header's own targets).
 */
function followNavigate({ path, section, query }, text) {
    if (section) {
        guide.pointAt(section, text);
        trackAssist('section_opened', { title: section });
        return;
    }
    if (!path) return;
    trackAssist('page_opened', { title: path });
    const pointAtMain = () => {
        const main = guideTargets().filter((target) => target.order < 80).sort((x, y) => x.order - y.order)[0];
        if (main) guide.pointAt(main.key, text);
    };
    const to = { path, query: query || {} };
    if (router.currentRoute.value.path === path) {
        // Same page in another state (e.g. sign up → the agent tab): the page follows its query.
        if (query) router.replace(to).then(() => guide.afterPageSettles(pointAtMain));
        else pointAtMain();
        return;
    }
    router.push(to).then(() => guide.afterPageSettles(pointAtMain));
}

/** Something the assistant did for them, on their website activity (Lead Insights). Fire and forget. */
function trackAssist(action, extra = {}) {
    window.axios.post('/chatbot/assist', { action, url: window.location.href, ...extra }).catch(() => {});
}

/** A message the widget adds itself (e.g. the property highlights card) — not sent to the AI. */
function pushLocal(message) {
    messages.value.push({ role: 'model', ...message });
}

/** /chatbot/* -> Api\ChatbotController (messages -> ChatbotService::reply). */
export function useChatbot() {
    return {
        messages, loading, isOpen, identified, detailsRequired, detailsPrompt, open, startChat, dismissDetails, sendMessage, clearMessages,
        languages, language, currentLanguage, chooseLanguage, showOnListing, trackAssist, pushLocal,
    };
}
