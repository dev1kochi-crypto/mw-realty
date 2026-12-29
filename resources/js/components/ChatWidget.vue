<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import router from '../router';
import { useAssistantAgent } from '../composables/useAssistantAgent';
import { badgeLabel, signalText } from './insights/assessment';
import { detectLanguage } from '../utils/detectLanguage';
import { useChatbot } from '../composables/useChatbot';
import { useGuide } from '../composables/useGuide';
import { useRecaptcha } from '../composables/useRecaptcha';
import { useSpeech } from '../composables/useSpeech';
import { useVoiceRecorder } from '../composables/useVoiceRecorder';
import { useStaticText } from '../composables/useStaticText';
import { useCurrency } from '../composables/useCurrency';
import PhoneInput from './PhoneInput.vue';
import ChatIcon from './chat/ChatIcon.vue';
import { contactError, responseError } from '../composables/useContactValidation';

const {
    messages, loading, isOpen, identified, detailsPrompt, open, startChat, dismissDetails, sendMessage, clearMessages,
    languages, currentLanguage, chooseLanguage, showOnListing, trackAssist, pushLocal,
} = useChatbot();
// The assistant as a page guide: one-tap chips for this page, the nudge beside the bot, the
// property "why this one" card (useAssistantAgent).
const { chips, nudge, acceptNudge, dismissNudge, bookViewing, goTo, scheduleNudge, showMeAround } = useAssistantAgent();

const guide = useGuide();

/**
 * "Find a property": opens the listing page and points at its filters; the chat says it can set them
 * from a sentence and puts the cursor in the box. On phones the chat steps aside so the page shows.
 */
function findProperty() {
    const note = t('chat_widget.agent.find_note', 'Here are all the properties. Use the filters at the top, or tell me what you want, e.g. “2 bed in Dubai Marina under 2M”, and I’ll set them for you.');
    trackAssist('page_opened', { title: '/properties' });
    const point = () => guide.afterPageSettles(() => guide.pointAt('listing-filters', note));
    const go = router.currentRoute.value.path === '/properties' ? Promise.resolve() : router.push('/properties');
    go.then(() => {
        pushLocal({ text: note });
        scrollToBottom();
        if (window.innerWidth < 768) { isOpen.value = false; point(); return; }
        nextTick(() => draftInput.value?.focus());
    });
}

// --- Welcome card: what the assistant can do, one tap each.
const capabilities = computed(() => [
    { icon: 'search', tone: 'red', title: t('chat_widget.agent.cap.find_title', 'Find a property'), sub: t('chat_widget.agent.cap.find_sub', 'Say what you want — I filter the listings'), run: findProperty },
    { icon: 'chat', tone: 'gold', title: t('chat_widget.agent.cap.talk_title', 'Just talk to me'), sub: t('chat_widget.agent.cap.talk_sub', 'Speak instead of typing'), run: () => (voiceChatSupported ? startVoiceChat() : toggleMic()) },
    { icon: 'compass', tone: 'blue', title: t('chat_widget.agent.cap.tour_title', 'Show me around'), sub: t('chat_widget.agent.cap.tour_sub', 'A quick tour of this page'), run: showMeAround },
    { icon: 'calculator', tone: 'green', title: t('chat_widget.agent.cap.tools_title', 'Calculators'), sub: t('chat_widget.agent.cap.tools_sub', 'Mortgage, eligibility & more'), run: () => sendMessage(t('chat_widget.agent.ask.calculator', 'Take me to the mortgage calculator.')).then(scrollToBottom) },
]);
// The bottom suggestions don't repeat what the welcome card offers while that card is on screen.
const WELCOME_CHIPS = ['tour', 'find', 'calculator'];
const welcomeVisible = ref(false);
let welcomeObserver = null;
function watchWelcome(el) {
    welcomeObserver?.disconnect();
    if (!el || !('IntersectionObserver' in window)) { welcomeVisible.value = !!el; return; }
    welcomeObserver = new IntersectionObserver(([entry]) => { welcomeVisible.value = entry.isIntersecting; }, { root: messageList.value, threshold: 0.25 });
    welcomeObserver.observe(el);
}
let welcomeEl = null;
function setWelcomeEl(el) {
    if (el === welcomeEl) return;
    welcomeEl = el;
    nextTick(() => watchWelcome(el));
}
onBeforeUnmount(() => welcomeObserver?.disconnect());
const visibleChips = computed(() => (welcomeVisible.value ? chips.value.filter((c) => !WELCOME_CHIPS.includes(c.id)) : chips.value));

// One slim, sideways-scrolling row; the arrow appears while there's more to the right.
const chipRow = ref(null);
const chipsMore = ref(false);
function updateChipsMore() {
    const el = chipRow.value;
    chipsMore.value = !!el && el.scrollLeft + el.clientWidth < el.scrollWidth - 4;
}
function scrollChips() {
    chipRow.value?.scrollBy({ left: 160, behavior: 'smooth' });
}
watch(visibleChips, () => nextTick(updateChipsMore));

function startTyping(starter) {
    draft.value = starter;
    nextTick(() => draftInput.value?.focus());
}

// The assistant's replies, lightly formatted: paragraphs, bullet lists, **bold**, and amounts stand out.
// The text is escaped first, so nothing from the reply can become markup.
function formatReply(text) {
    const escaped = String(text || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    const inline = (line) => line
        .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
        .replace(/\b(?:AED|USD|EUR|GBP|INR|SAR)\s?\d[\d,.]*(?:\s?(?:M|K|million|thousand))?\b/g, '<span class="mw-chatbot__money">$&</span>');
    let html = '';
    let inList = false;
    for (const raw of escaped.split('\n')) {
        const line = raw.trim();
        const item = line.match(/^(?:[-•*]|\d+[.)])\s+(.*)$/);
        if (item) {
            if (!inList) { html += '<ul>'; inList = true; }
            html += `<li>${inline(item[1])}</li>`;
            continue;
        }
        if (inList) { html += '</ul>'; inList = false; }
        if (line) html += `<span class="mw-chatbot__para">${inline(line)}</span>`;
    }
    return inList ? `${html}</ul>` : html;
}

// --- Launcher tip: the launcher is just the robot; now and then a small chat message pops up beside it
// with an example of what to ask ("Take me to the mortgage calculator"). Tapping it asks that; × hides
// the tips for this visit. Never while the chat is open or the page nudge is showing.
const labelExamples = computed(() => [
    t('chat_widget.agent.example.1', '“2 bed apartment in Dubai Marina”'),
    t('chat_widget.agent.example.2', '“Take me to the mortgage calculator”'),
    t('chat_widget.agent.example.3', '“Villas for rent under 250K”'),
    t('chat_widget.agent.example.4', '“Register me as an agent”'),
]);
const TIP_OFF = 'mw-chat-tips-off';
const labelIndex = ref(0);
const tipShown = ref(false);
const tipsOff = ref(sessionStorage.getItem(TIP_OFF) === '1');
const tipVisible = computed(() => tipShown.value && !tipsOff.value && !isOpen.value && !nudge.value);
let tipTimer = null;
function tipCycle(delay = 6000) {
    window.clearTimeout(tipTimer);
    tipTimer = window.setTimeout(() => {
        if (tipsOff.value) return;
        if (tipShown.value) {
            tipShown.value = false;            // rest a while, then the next example
            labelIndex.value = (labelIndex.value + 1) % labelExamples.value.length;
            tipCycle(14000);
        } else {
            tipShown.value = true;             // show for a few seconds
            tipCycle(7000);
        }
    }, delay);
}
function askTip() {
    const question = labelExamples.value[labelIndex.value].replace(/[“”"]/g, '');
    tipShown.value = false;
    open().then(() => sendMessage(question)).then(scrollToBottom);
}
function hideTips() {
    tipsOff.value = true;
    tipShown.value = false;
    sessionStorage.setItem(TIP_OFF, '1');
}
onMounted(() => tipCycle(900));
onBeforeUnmount(() => window.clearTimeout(tipTimer));
onMounted(() => router.isReady().then(scheduleNudge));

// The nudge's "typing…" moment, then its buttons: the page's action (with a starter in the chat box when
// it has one), or straight into hands-free voice chat.
const draftInput = ref(null);
const nudgeTyping = ref(false);
let nudgeTypingTimer = null;
watch(nudge, (n, old) => {
    if (!n || n === old) return;
    nudgeTyping.value = true;
    window.clearTimeout(nudgeTypingTimer);
    nudgeTypingTimer = window.setTimeout(() => { nudgeTyping.value = false; }, 1100);
});
function nudgeCta() {
    const starter = nudge.value?.draft;
    acceptNudge();
    if (starter) {
        draft.value = starter;
        nextTick(() => draftInput.value?.focus());
    }
}
async function nudgeTalk() {
    dismissNudge();
    await open();
    nextTick(startVoiceChat);
}

function runChip(chip) {
    if (loading.value || detailsPrompt.value) return;
    showFilters.value = false;
    Promise.resolve(chip.run()).then(scrollToBottom);
}

/** "Opening a listing" from the chat: the panel stays with them, except on small screens where it covers the page. */
function closeOnSmallScreen() {
    if (window.innerWidth < 768) isOpen.value = false;
}

// --- Highlights card wording (stats come as numbers; the AI's points, when there, are already worded).
function statPills(card) {
    const s = card?.stats || {};
    const pills = [];
    if (s.price_vs_market_pct != null && Math.abs(s.price_vs_market_pct) >= 1) {
        pills.push({
            tone: s.price_vs_market_pct < 0 ? 'positive' : 'caution',
            text: (s.price_vs_market_pct < 0 ? t('chat_widget.agent.stat.below', '{value}% below market') : t('chat_widget.agent.stat.above', '{value}% above market'))
                .replace('{value}', Math.round(Math.abs(s.price_vs_market_pct))),
        });
    }
    if (s.gross_yield_pct != null) pills.push({ tone: s.gross_yield_pct >= 6 ? 'positive' : 'neutral', text: t('chat_widget.agent.stat.yield', 'Est. yield {value}%').replace('{value}', s.gross_yield_pct) });
    if (s.growth_pct != null) pills.push({ tone: s.growth_pct > 0 ? 'positive' : 'caution', text: t('chat_widget.agent.stat.growth', 'Prices {value}% / yr').replace('{value}', (s.growth_pct > 0 ? '+' : '') + s.growth_pct) });
    if (s.demand_level) {
        pills.push({
            tone: s.demand_level === 'high' ? 'positive' : 'neutral',
            text: t(`chat_widget.agent.stat.demand_${s.demand_level}`, { high: 'High demand', medium: 'Steady demand', low: 'Low demand' }[s.demand_level] || s.demand_level),
        });
    }
    return pills;
}
function highlightPoints(card) {
    if (card?.points?.length) return card.points;
    return (card?.signals || []).filter((sig) => sig.tone !== 'caution').map((sig) => signalText(t, sig));
}
const { getRecaptchaToken } = useRecaptcha();
const {
    recognitionSupported, synthesisSupported, listening, startListening, stopListening, abortListening, speak, cancelSpeech,
} = useSpeech();
const { t } = useStaticText();
// Prices arrive in AED (price_value) and are shown in the visitor's chosen currency.
const { selectedCurrency, toAed } = useCurrency();

const botName = window.MW_CHATBOT_NAME || 'Noor';
const draft = ref('');
const messageList = ref(null);
const enquiryFor = ref(null);
const enquiryForm = reactive({ name: '', email: '', phone: '', phone_country_code: '+971' });
const enquirySubmitting = ref(false);
const enquiryFeedback = ref(null);

function toggle() {
    isOpen.value ? (isOpen.value = false) : open();
}

// --- Chat language — English by default; the header's language button (showing the current one)
// opens a short dropdown to change it at any time.
const languageMenuOpen = ref(false);
const languageMenu = ref(null);

// The panel clips overflow and gets short on low viewports, so cap the menu to the space left
// inside the panel and let its options scroll instead of being cut off.
const languageMenuMaxHeight = ref(null);
function fitLanguageMenu() {
    const menu = languageMenu.value?.querySelector('.mw-chatbot__lang-menu');
    const panel = languageMenu.value?.closest('.mw-chatbot__panel');
    if (!menu || !panel) return;
    const space = panel.getBoundingClientRect().bottom - menu.getBoundingClientRect().top - 8;
    languageMenuMaxHeight.value = Math.max(80, Math.floor(space));
}
function toggleLanguageMenu() {
    languageMenuOpen.value = !languageMenuOpen.value;
    if (languageMenuOpen.value) { languageMenuMaxHeight.value = null; nextTick(fitLanguageMenu); }
}

function pickLanguage(code) {
    chooseLanguage(code);
    languageMenuOpen.value = false;
    languageOffer.value = null;
    scrollToBottom();
}

// Click anywhere else (or Escape) closes the dropdown.
function closeLanguageMenu(event) {
    if (languageMenuOpen.value && (event.key === 'Escape' || (event.type === 'click' && !languageMenu.value?.contains(event.target)))) {
        languageMenuOpen.value = false;
    }
}
document.addEventListener('click', closeLanguageMenu);
document.addEventListener('keydown', closeLanguageMenu);

// Typing in another of the assistant's languages offers to switch to it (asked once per language).
const languageOffer = ref(null);
const declinedOffers = new Set();
const offeredLanguage = computed(() => languages.value.find((l) => l.code === languageOffer.value) || null);

function offerSwitchFor(text) {
    const detected = detectLanguage(text, languages.value.map((l) => l.code));
    if (detected && detected !== currentLanguage.value?.code && !declinedOffers.has(detected)) {
        languageOffer.value = detected;
    }
}

function declineOffer() {
    declinedOffers.add(languageOffer.value);
    languageOffer.value = null;
}

// --- Details form — shown once the visitor's free first question has been answered: name, email and
// phone to keep chatting, so the conversation is saved against a real lead (Api\ChatbotController::start).
// Kept in memory to prefill property enquiries.
const detailsForm = reactive({ name: '', email: '', phone: '', phone_country_code: '+971' });
const detailsSubmitting = ref(false);
const detailsError = ref(null);

async function submitDetails() {
    if (detailsSubmitting.value) return;
    const problem = (!detailsForm.name.trim() && t('chat_widget.details_form.name_required'))
        || contactError({ ...detailsForm, emailRequired: true, phoneRequired: true });
    if (problem) {
        detailsError.value = problem;
        return;
    }
    detailsSubmitting.value = true;
    detailsError.value = null;

    try {
        const recaptcha_token = await getRecaptchaToken('ai_chatbot_start');
        await startChat({ ...detailsForm, recaptcha_token });
        scrollToBottom();
    } catch (error) {
        detailsError.value = responseError(error, t('chat_widget.enquiry_form.generic_error'));
    } finally {
        detailsSubmitting.value = false;
    }
}

// --- Dark / light mode — a plain per-visitor preference, remembered across visits, no server
// involvement at all. Applied as a modifier class on the panel itself (not <body>/<html>) so it
// only ever affects this widget, never the rest of the page.
const THEME_KEY = 'mw-chatbot-theme';
const theme = ref(localStorage.getItem(THEME_KEY) || 'light');

function toggleTheme() {
    theme.value = theme.value === 'dark' ? 'light' : 'dark';
    localStorage.setItem(THEME_KEY, theme.value);
}

// --- Voice output ("read replies aloud") — off by default; only speaks a NEW reply that arrives
// while enabled, never the whole history back-to-back (see the `messages` watcher below).
const voiceEnabled = ref(false);

function toggleVoice() {
    voiceEnabled.value = !voiceEnabled.value;
    if (!voiceEnabled.value) cancelSpeech();
}

watch(
    () => messages.value.length,
    (length, previousLength) => {
        // Voice chat speaks its own replies (and then listens again) — see speakTurn().
        if (!voiceEnabled.value || voiceMode.value || length <= previousLength) return;
        const last = messages.value[messages.value.length - 1];
        if (last?.role === 'model') speak(last.text, currentLanguage.value?.speech);
    },
);

// --- Hearing the visitor — shared by the mic button and voice chat. The mic is recorded and turned
// into text on the server (useVoiceRecorder → POST /chatbot/transcribe, Grok), which works in every
// browser. Where the browser has its own SpeechRecognition (Chrome, Edge, Safari) it runs alongside
// to type the words live while they talk; Grok's text replaces it once they stop (or, if Grok hears
// nothing, the live text is used).
const recorder = useVoiceRecorder();
const hearingSupported = recorder.supported || recognitionSupported;
const micActive = ref(false);

/**
 * One spoken turn → `{ text, error }`. `onPreview(text)` gets the words as they're said,
 * `onTranscribing()` runs once the recording is done and is being written down.
 */
async function captureSpeech({ onPreview = () => {}, onTranscribing = () => {} } = {}) {
    const locale = currentLanguage.value?.speech;
    if (!recorder.supported) return browserOnlyTurn(locale, onPreview);

    let preview = '';
    // Live typing starts only once the recorder has the mic — starting it first could leave the
    // device busy for the recorder ("The microphone couldn't start").
    const livePreview = () => {
        if (!recognitionSupported) return;
        startListening((final) => { recorder.heard(); preview = `${preview} ${final}`.trim(); onPreview(preview); }, locale, {
            onInterim: (interim) => { recorder.heard(); onPreview(`${preview} ${interim}`.trim()); },
            continuous: true,
        });
    };
    const { blob, quiet, error, cancelled } = await recorder.record({ onStart: livePreview });
    if (cancelled) return { text: '', error: null, cancelled }; // the live words may already be the next turn's
    abortListening();
    if (error) return preview ? { text: preview, error: null } : { text: '', error };
    if (!blob) return { text: preview, error: null };

    onTranscribing();
    let text = '';
    try {
        text = await recorder.transcribe(blob, currentLanguage.value?.code || locale);
    } catch { /* transcription unavailable — fall back to the live text */ }
    text = text || preview;
    if (text) onPreview(text);
    // A turn that sounded quiet and came back empty was just silence, not a failed attempt.
    return { text, error: text || quiet ? null : 'not-understood' };
}

/** Browsers without MediaRecorder: the browser's own recognition only. */
function browserOnlyTurn(locale, onPreview) {
    return new Promise((resolve) => {
        let heard = '';
        startListening((final) => { heard = final; onPreview(final); }, locale, {
            onInterim: onPreview,
            onEnd: ({ error }) => resolve({
                text: heard,
                error: heard ? null : ((error === 'not-allowed' || error === 'service-not-allowed') ? 'not-allowed' : null),
            }),
        });
    });
}

function stopCapture() {
    recorder.stop();
    stopListening();
}

function abortCapture() {
    recorder.abort();
    abortListening();
}

function speechErrorText(error) {
    return {
        'not-allowed': t('chat_widget.voice_chat.mic_blocked', 'Microphone access is blocked — allow it in your browser to use voice chat.'),
        'no-device': t('chat_widget.voice_chat.no_mic', 'No microphone found — connect one and try again.'),
        'no-signal': t('chat_widget.voice_chat.no_signal', "We can't hear your microphone — check it isn't muted and is selected as the input device."),
        'not-understood': t('chat_widget.voice_chat.not_understood', 'Sorry, I couldn\'t catch that — tap the mic and try again.'),
        failed: t('chat_widget.voice_chat.failed', 'The microphone couldn\'t start — please try again.'),
    }[error] || null;
}

// --- Voice input (mic) — fills the draft box from speech instead of sending immediately, so the
// visitor can still glance at/edit the transcript before it goes out, same as typing it. The words
// appear in the box while they speak; tap again to stop early.
const micError = ref(null);

async function toggleMic() {
    if (micActive.value) {
        stopCapture();
        return;
    }
    micActive.value = true;
    micError.value = null;
    const before = draft.value.trim();
    const join = (words) => (before ? `${before} ${words}` : words);
    const { text, error } = await captureSpeech({ onPreview: (words) => { draft.value = join(words); } });
    micActive.value = false;
    if (text) draft.value = join(text);
    else if (error) micError.value = speechErrorText(error);
}

// --- Voice chat — hands-free conversation: listen → send when the visitor pauses → read the reply
// aloud → listen again, until they end it. Uses the same chat (same messages, property cards and
// lead capture) as typing; only the input/output changes. States: listening | transcribing |
// thinking | speaking | paused (stopped hearing anything, or the mic is blocked — tap the orb).
const voiceChatSupported = hearingSupported && synthesisSupported;
const voiceMode = ref(false);
const voiceState = ref('paused');
const voiceTranscript = ref('');
const voiceError = ref(null);
let silentTurns = 0;
let voiceTurn = 0; // bumped per turn and when voice chat ends, so a stale turn never carries on

const voiceStatus = computed(() => voiceError.value || {
    listening: t('chat_widget.voice_chat.listening', 'Listening… speak now'),
    transcribing: t('chat_widget.voice_chat.transcribing', 'Writing down what you said…'),
    thinking: t('chat_widget.voice_chat.thinking', 'Thinking…'),
    speaking: t('chat_widget.voice_chat.speaking', 'Speaking… tap to interrupt'),
    paused: t('chat_widget.voice_chat.paused', 'Tap the mic to talk'),
}[voiceState.value]);

// Mic volume → the orb's ring grows with it, so they can see it hears them.
const voiceLevelStyle = computed(() => ({
    '--mw-voice-level': voiceState.value === 'listening' ? recorder.level.value.toFixed(2) : 0,
}));

function startVoiceChat() {
    if (!voiceChatSupported || detailsPrompt.value) return;
    if (micActive.value) abortCapture();
    cancelSpeech();
    showFilters.value = false;
    voiceMode.value = true;
    voiceError.value = null;
    voiceTranscript.value = '';
    silentTurns = 0;
    listenTurn();
}

function endVoiceChat() {
    if (!voiceMode.value) return;
    voiceTurn++;
    voiceMode.value = false;
    voiceState.value = 'paused';
    voiceTranscript.value = '';
    abortCapture();
    cancelSpeech();
}

async function listenTurn() {
    if (!voiceMode.value) return;
    const turn = ++voiceTurn;
    voiceState.value = 'listening';
    voiceTranscript.value = '';
    const { text, error, cancelled } = await captureSpeech({
        onPreview: (words) => { if (turn === voiceTurn) voiceTranscript.value = words; },
        onTranscribing: () => { if (turn === voiceTurn) voiceState.value = 'transcribing'; },
    });
    if (!voiceMode.value || turn !== voiceTurn) return;

    if (text) {
        silentTurns = 0;
        sendTurn(text);
    } else if (error) {
        voiceError.value = speechErrorText(error);
        voiceState.value = 'paused';
    } else if (cancelled) {
        voiceState.value = 'paused';
    } else if (++silentTurns < 2) {
        listenTurn(); // a quiet moment — give them another go before pausing
    } else {
        voiceState.value = 'paused';
    }
}

async function sendTurn(text) {
    const turn = voiceTurn;
    voiceState.value = 'thinking';
    voiceTranscript.value = text;
    offerSwitchFor(text);
    const before = messages.value.length;
    await sendMessage(text);
    scrollToBottom();
    if (!voiceMode.value || turn !== voiceTurn) return;
    if (detailsPrompt.value) { // the details form takes over — it has to be typed
        endVoiceChat();
        return;
    }
    const last = messages.value[messages.value.length - 1];
    if (messages.value.length > before && last?.role === 'model') {
        speakTurn(last.text);
    } else {
        listenTurn();
    }
}

function speakTurn(text) {
    voiceState.value = 'speaking';
    speak(text, currentLanguage.value?.speech, { onEnd: () => { if (voiceMode.value) listenTurn(); } });
}

/** The orb: interrupt the reply, finish talking early, or resume after a pause. */
function tapOrb() {
    voiceError.value = null;
    if (voiceState.value === 'speaking') {
        cancelSpeech();
        listenTurn();
    } else if (voiceState.value === 'listening') {
        stopCapture(); // keeps what was said so far → transcribed and sent
    } else if (voiceState.value === 'paused') {
        silentTurns = 0;
        listenTurn();
    }
}

// Closing the panel or the details form appearing ends voice chat (and any mic dictation).
watch(isOpen, (open) => {
    if (open) return;
    endVoiceChat();
    if (micActive.value) abortCapture();
});
watch(detailsPrompt, (prompt) => { if (prompt) endVoiceChat(); });

// --- Delete/clear conversation
function clearConversation() {
    endVoiceChat();
    cancelSpeech();
    clearMessages();
}

// --- Filters — a quick-fill panel over the raw text box; applying one just asks the assistant the
// equivalent natural-language question, so no backend/API contract changes are needed.
const showFilters = ref(false);
const filters = reactive({ purpose: '', type: '', bedrooms: '', budget: '' });

function toggleFilters() {
    showFilters.value = !showFilters.value;
}

function applyFilters() {
    const parts = ['Show me'];
    if (filters.bedrooms) parts.push(`${filters.bedrooms}-bedroom`);
    parts.push(filters.type || 'properties');
    if (filters.purpose) parts.push(`for ${filters.purpose}`);
    // The budget is typed in the visitor's currency; listings are searched in AED.
    if (filters.budget) {
        const amount = Number(String(filters.budget).replace(/[^\d.]/g, ''));
        parts.push(amount ? `under AED ${Math.round(toAed(amount))}` : `under AED ${filters.budget}`);
    }

    showFilters.value = false;
    const text = parts.join(' ') + '.';
    sendMessage(text).then(scrollToBottom);
}

onBeforeUnmount(() => {
    document.removeEventListener('click', closeLanguageMenu);
    document.removeEventListener('keydown', closeLanguageMenu);
    voiceMode.value = false;
    abortCapture();
    cancelSpeech();
});

function scrollToBottom() {
    nextTick(() => {
        if (messageList.value) messageList.value.scrollTop = messageList.value.scrollHeight;
    });
}

watch([messages, isOpen, detailsPrompt], scrollToBottom, { deep: true });

function submit() {
    micError.value = null;
    const text = draft.value;
    draft.value = '';
    offerSwitchFor(text);
    sendMessage(text).then(scrollToBottom);
}

function startEnquiry(property) {
    enquiryFor.value = property;
    enquiryForm.name = detailsForm.name;
    enquiryForm.email = detailsForm.email;
    enquiryForm.phone = detailsForm.phone;
    enquiryForm.phone_country_code = detailsForm.phone_country_code;
    enquiryFeedback.value = null;
}

async function submitEnquiry() {
    if (enquirySubmitting.value || !enquiryFor.value) return;
    const problem = (!enquiryForm.name.trim() && 'Please enter your name.')
        || (!enquiryForm.email.trim() && !enquiryForm.phone.trim() && 'Please enter your email or phone number.')
        || contactError({ ...enquiryForm, emailRequired: false });
    if (problem) {
        enquiryFeedback.value = { type: 'error', text: problem };
        return;
    }
    enquirySubmitting.value = true;
    enquiryFeedback.value = null;

    try {
        const recaptcha_token = await getRecaptchaToken('ai_chatbot_enquiry');
        const { data } = await window.axios.post('/leads/capture', {
            property_id: enquiryFor.value.id,
            name: enquiryForm.name,
            email: enquiryForm.email,
            phone: enquiryForm.phone,
            phone_country_code: enquiryForm.phone_country_code,
            message: `I'm interested in "${enquiryFor.value.name}" — please share more details.`,
            page_source: 'ai-chatbot',
            recaptcha_token,
        });
        enquiryFeedback.value = { type: 'success', text: data.message };
    } catch (error) {
        enquiryFeedback.value = { type: 'error', text: responseError(error, t('chat_widget.enquiry_form.generic_error')) };
    } finally {
        enquirySubmitting.value = false;
    }
}
</script>

<template>
    <div class="mw-chatbot">
        <!-- The assistant speaks up for this page (once per page per visit): a short "typing…", then its
             message with one-tap answers — the page's own action, or talk to it straight away. -->
        <transition name="mw-chatbot-nudge">
            <div v-if="nudge && !isOpen" class="mw-chatbot__nudge" role="status">
                <div class="mw-chatbot__nudge-head">
                    <span class="mw-chatbot__nudge-avatar" aria-hidden="true">{{ botName.charAt(0) }}</span>
                    <span class="mw-chatbot__nudge-name">{{ botName }}</span>
                    <span class="mw-chatbot__nudge-badge">AI</span>
                    <button type="button" class="mw-chatbot__nudge-close" :aria-label="t('chat_widget.agent.dismiss', 'Dismiss')" @click="dismissNudge">&times;</button>
                </div>
                <p v-if="nudgeTyping" class="mw-chatbot__nudge-typing" aria-hidden="true"><span></span><span></span><span></span></p>
                <template v-else>
                    <p class="mw-chatbot__nudge-text" dir="auto">{{ nudge.text }}</p>
                    <div class="mw-chatbot__nudge-actions">
                        <button type="button" class="mw-chatbot__nudge-cta" @click="nudgeCta">
                            <span aria-hidden="true">✦</span> {{ nudge.cta || t('chat_widget.agent.nudge_cta.default', 'Yes, help me') }}
                        </button>
                        <button v-if="voiceChatSupported" type="button" class="mw-chatbot__nudge-talk" @click="nudgeTalk">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3" stroke="currentColor" stroke-width="2"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                            {{ t('chat_widget.agent.talk', 'Talk') }}
                        </button>
                    </div>
                </template>
            </div>
        </transition>

        <!-- Launcher: the round robot icon; example questions pop up beside it as a small message (tip). -->
        <transition name="mw-chatbot-tip">
            <div v-if="tipVisible" class="mw-chatbot__tip" role="status">
                <button type="button" class="mw-chatbot__tip-body" @click="askTip">
                    <span class="mw-chatbot__tip-name">{{ t('chat_widget.agent.label_title', 'Ask {name} anything').replace('{name}', botName) }}</span>
                    <span :key="labelIndex" class="mw-chatbot__tip-text">{{ labelExamples[labelIndex] }}</span>
                </button>
                <button type="button" class="mw-chatbot__tip-close" :aria-label="t('chat_widget.agent.dismiss', 'Dismiss')" @click="hideTips">&times;</button>
            </div>
        </transition>

        <button v-show="!isOpen" type="button" class="mw-chatbot__bubble" :class="{ 'is-idle': !isOpen, 'is-nudging': nudge && !isOpen, 'is-hinting': tipVisible }" :aria-label="isOpen ? t('chat_widget.close_aria') : t('chat_widget.open_aria')" @click="toggle">
            <span v-if="!isOpen" class="mw-chatbot__launcher-avatar">
            <!-- Animated assistant: floats, blinks, glances around, antenna glows, cheeks blush (all off for reduced motion). -->
            <svg v-if="!isOpen" class="mw-chatbot__ai-icon" width="40" height="40" viewBox="0 0 48 48" fill="none" aria-hidden="true">
                <defs>
                    <linearGradient id="mwBotVisor" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#1b2b52"/><stop offset="1" stop-color="#0d1630"/></linearGradient>
                    <linearGradient id="mwBotHead" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffffff"/><stop offset="1" stop-color="#e4e9f3"/></linearGradient>
                </defs>
                <!-- antenna -->
                <line x1="24" y1="7" x2="24" y2="12" stroke="#fff" stroke-width="2.2" stroke-linecap="round"/>
                <circle class="mw-chatbot__ai-antenna" cx="24" cy="5.6" r="3" fill="#7fe3ff"/>
                <!-- ears / headset -->
                <rect x="5" y="20" width="5" height="11" rx="2.5" fill="#fff"/>
                <rect x="38" y="20" width="5" height="11" rx="2.5" fill="#fff"/>
                <!-- head -->
                <rect x="9" y="12" width="30" height="27" rx="12" fill="url(#mwBotHead)"/>
                <!-- visor -->
                <rect x="12.5" y="17" width="23" height="14.5" rx="7.25" fill="url(#mwBotVisor)"/>
                <g class="mw-chatbot__ai-eyes">
                    <rect class="mw-chatbot__ai-eye" x="17" y="21" width="4.4" height="6" rx="2.2" fill="#7fe3ff"/>
                    <rect class="mw-chatbot__ai-eye" x="26.6" y="21" width="4.4" height="6" rx="2.2" fill="#7fe3ff"/>
                </g>
                <!-- smile -->
                <path d="M20.6 34.6c1 .7 2.1 1 3.4 1s2.4-.3 3.4-1" stroke="#c1263f" stroke-width="1.8" stroke-linecap="round"/>
                <!-- AI sparkle -->
                <path class="mw-chatbot__ai-spark" d="M40 6.5l1 2.6 2.6 1-2.6 1-1 2.6-1-2.6-2.6-1 2.6-1z" fill="#ffd36e"/>
            </svg>
            <span v-if="!isOpen" class="mw-chatbot__online" aria-hidden="true"></span>
            </span>
            <svg v-if="isOpen" width="22" height="22" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M6 6l12 12M18 6 6 18" stroke="#fff" stroke-width="2" stroke-linecap="round"/>
            </svg>
        </button>

        <div v-if="isOpen" class="mw-chatbot__panel" :class="{ 'mw-chatbot__panel--dark': theme === 'dark' }" role="dialog" :aria-label="t('chat_widget.dialog_aria')">
            <div class="mw-chatbot__header">
                <span class="mw-chatbot__header-avatar"><svg viewBox="0 0 48 48" width="26" height="26" fill="none" aria-hidden="true"><line x1="24" y1="6.5" x2="24" y2="11.5" stroke="#fff" stroke-width="2.4" stroke-linecap="round"/><circle cx="24" cy="5" r="3.4" fill="#ffd36e"/><rect x="8.5" y="11.5" width="31" height="27" rx="11" fill="#fff"/><rect x="12" y="16" width="24" height="16" rx="8" fill="#1d3561"/><ellipse class="mw-chatbot__bot-eye" cx="19" cy="23" rx="2.8" ry="3.2" fill="#7fe3ff"/><ellipse class="mw-chatbot__bot-eye" cx="29" cy="23" rx="2.8" ry="3.2" fill="#7fe3ff"/><path d="M20.5 27.8c1 .9 2.2 1.3 3.5 1.3s2.5-.4 3.5-1.3" stroke="#7fe3ff" stroke-width="1.9" stroke-linecap="round"/></svg><i class="mw-chatbot__header-dot" aria-hidden="true"></i></span>
                <div>
                    <p class="mw-chatbot__header-name">{{ botName }} <span class="mw-chatbot__header-badge">AI</span></p>
                    <p class="mw-chatbot__header-sub">{{ t('chat_widget.agent.status', 'Online · type or talk') }}</p>
                </div>

                <div class="mw-chatbot__header-actions">
                    <!-- Chat language: shows the current one; the dropdown changes it. -->
                    <div v-if="languages.length" ref="languageMenu" class="mw-chatbot__lang-switch">
                        <button type="button" class="mw-chatbot__lang-btn" :class="{ 'is-open': languageMenuOpen }" :title="t('chat_widget.language.change_aria', 'Change chat language')" aria-haspopup="listbox" :aria-expanded="languageMenuOpen ? 'true' : 'false'" @click="toggleLanguageMenu">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.8"/><path d="M3 12h18M12 3c2.5 2.5 3.8 5.5 3.8 9s-1.3 6.5-3.8 9c-2.5-2.5-3.8-5.5-3.8-9S9.5 5.5 12 3Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
                            <span class="mw-chatbot__lang-code">{{ (currentLanguage?.code || 'en').toUpperCase() }}</span>
                            <svg class="mw-chatbot__lang-caret" width="9" height="9" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </button>
                        <div v-if="languageMenuOpen" class="mw-chatbot__lang-menu" :style="languageMenuMaxHeight ? { maxHeight: languageMenuMaxHeight + 'px', overflowY: 'auto' } : null">
                            <p class="mw-chatbot__lang-menu-title">{{ t('chat_widget.language.title', 'Chat language') }}</p>
                            <ul role="listbox" :aria-label="t('chat_widget.language.title', 'Chat language')">
                                <li v-for="l in languages" :key="l.code" role="option" :aria-selected="l.code === currentLanguage?.code ? 'true' : 'false'">
                                    <button type="button" class="mw-chatbot__lang-option" :class="{ 'is-current': l.code === currentLanguage?.code }" :lang="l.code" @click="pickLanguage(l.code)">
                                        <span class="mw-chatbot__lang-option-text">
                                            <strong :dir="l.dir">{{ l.native }}</strong>
                                            <small>{{ l.name }}</small>
                                        </span>
                                        <svg v-if="l.code === currentLanguage?.code" width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 12l5 5L20 7" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    </button>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <button type="button" class="mw-chatbot__icon-btn" :aria-label="theme === 'dark' ? t('chat_widget.theme_switch_light') : t('chat_widget.theme_switch_dark')" @click="toggleTheme">
                        <svg v-if="theme === 'dark'" width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="4" stroke="currentColor" stroke-width="1.8"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                        <svg v-else width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M20 14.5A8.5 8.5 0 1 1 9.5 4a7 7 0 0 0 10.5 10.5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
                    </button>

                    <button v-if="synthesisSupported" type="button" class="mw-chatbot__icon-btn" :aria-label="voiceEnabled ? t('chat_widget.voice_mute') : t('chat_widget.voice_read')" @click="toggleVoice">
                        <svg v-if="voiceEnabled" width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 9v6h4l5 4V5L8 9H4Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M16.5 8.5a5 5 0 0 1 0 7" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
                        <svg v-else width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 9v6h4l5 4V5L8 9H4Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M17 9l4 6M21 9l-4 6" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
                    </button>

                    <button type="button" class="mw-chatbot__icon-btn" :aria-label="t('chat_widget.clear_conversation_aria')" @click="clearConversation">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16M9 7V5a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2m-9 0 1 12a1 1 0 0 0 1 1h6a1 1 0 0 0 1-1l1-12" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>

                    <button type="button" class="mw-chatbot__icon-btn" :aria-label="t('chat_widget.close_aria')" @click="isOpen = false">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    </button>
                </div>
            </div>

            <div class="mw-chatbot__messages" ref="messageList">
                <template v-for="(m, i) in messages" :key="i">
                    <!-- Welcome card: who the assistant is and what it can do, one tap each. -->
                    <div v-if="m.welcome" :ref="setWelcomeEl" class="mw-chatbot__welcome">
                        <p class="mw-chatbot__welcome-title">{{ t('chat_widget.agent.welcome_title', 'Hi, I’m {name}! 👋').replace('{name}', botName) }}</p>
                        <p class="mw-chatbot__welcome-text" dir="auto">{{ t('chat_widget.agent.welcome_short', 'Find homes, open calculators or get a quick tour — tap one, or just type or talk.') }}</p>
                        <div class="mw-chatbot__welcome-grid">
                            <button v-for="cap in capabilities" :key="cap.title" type="button" class="mw-chatbot__cap" :class="`is-${cap.tone}`" :title="cap.sub" :disabled="loading || detailsPrompt" @click="cap.run">
                                <span class="mw-chatbot__cap-icon" aria-hidden="true"><ChatIcon :name="cap.icon" :size="15" /></span>
                                <strong>{{ cap.title }}</strong>
                            </button>
                        </div>
                    </div>
                    <div v-else class="mw-chatbot__bubble-row" :class="`mw-chatbot__bubble-row--${m.role}`">
                        <span v-if="m.role === 'model'" class="mw-chatbot__msg-avatar"><svg viewBox="0 0 48 48" width="20" height="20" fill="none" aria-hidden="true"><line x1="24" y1="6.5" x2="24" y2="11.5" stroke="#fff" stroke-width="2.4" stroke-linecap="round"/><circle cx="24" cy="5" r="3.4" fill="#ffd36e"/><rect x="8.5" y="11.5" width="31" height="27" rx="11" fill="#fff"/><rect x="12" y="16" width="24" height="16" rx="8" fill="#1d3561"/><ellipse class="mw-chatbot__bot-eye" cx="19" cy="23" rx="2.8" ry="3.2" fill="#7fe3ff"/><ellipse class="mw-chatbot__bot-eye" cx="29" cy="23" rx="2.8" ry="3.2" fill="#7fe3ff"/><path d="M20.5 27.8c1 .9 2.2 1.3 3.5 1.3s2.5-.4 3.5-1.3" stroke="#7fe3ff" stroke-width="1.9" stroke-linecap="round"/></svg></span>
                        <div v-if="m.role === 'model'" class="mw-chatbot__text mw-chatbot__text--rich" dir="auto" v-html="formatReply(m.text)"></div>
                        <p v-else class="mw-chatbot__text" dir="auto">{{ m.text }}</p>
                    </div>

                    <!-- The search, on the listing page: done for them, or one tap away. -->
                    <div v-if="m.listingQuery" class="mw-chatbot__applied" :class="{ 'is-done': m.applied }">
                        <span v-if="m.applied" class="mw-chatbot__applied-done">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 12l5 5L20 7" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            {{ t('chat_widget.agent.applied', 'Applied to the listing page') }}
                        </span>
                        <button type="button" class="mw-chatbot__applied-btn" @click="showOnListing(m.listingQuery, { reveal: true })">
                            {{ m.applied ? t('chat_widget.agent.view_results', 'View results') : t('chat_widget.agent.see_all', 'See all results on the listing page') }}
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </button>
                    </div>

                    <!-- Property page: why this one stands out (verdict, key figures, highlights) and what to do next. -->
                    <div v-if="m.highlights" class="mw-chatbot__insight">
                        <p v-if="m.highlights.headline" class="mw-chatbot__insight-badge" :class="`is-${m.highlights.headline.tone}`">
                            <span aria-hidden="true">✦</span> {{ badgeLabel(t, m.highlights.headline.key) }}
                        </p>
                        <div v-if="statPills(m.highlights).length" class="mw-chatbot__insight-stats">
                            <span v-for="(pill, pi) in statPills(m.highlights)" :key="pi" class="mw-chatbot__insight-stat" :class="`is-${pill.tone}`">{{ pill.text }}</span>
                        </div>
                        <ul v-if="highlightPoints(m.highlights).length" class="mw-chatbot__insight-points">
                            <li v-for="(point, pi) in highlightPoints(m.highlights)" :key="pi" dir="auto">{{ point }}</li>
                        </ul>
                        <p v-if="!m.highlights.headline && !statPills(m.highlights).length && !highlightPoints(m.highlights).length" class="mw-chatbot__insight-empty">
                            {{ t('chat_widget.agent.no_insight', 'There isn\'t enough market data for this one yet — ask me anything about it, or book a viewing.') }}
                        </p>
                        <p v-if="m.highlights.stats && (m.highlights.stats.price_vs_market_pct != null || m.highlights.stats.gross_yield_pct != null)" class="mw-chatbot__insight-note">
                            {{ t('chat_widget.agent.estimate_note', 'Estimates from comparable listings — confirm with the agent.') }}
                        </p>
                        <div class="mw-chatbot__insight-actions">
                            <button type="button" class="mw-chatbot__card-btn mw-chatbot__card-btn--solid" @click="bookViewing">{{ t('chat_widget.agent.chip.viewing', 'Book a viewing') }}</button>
                            <button type="button" class="mw-chatbot__card-btn mw-chatbot__card-btn--ghost" @click="goTo('#market', 'Market insights')">{{ t('chat_widget.agent.full_report', 'Full market report') }}</button>
                        </div>
                    </div>

                    <div v-if="m.properties && m.properties.length" class="mw-chatbot__results">
                        <article v-for="p in m.properties" :key="p.id" class="mw-chatbot__card" v-track-impression="p.id">
                            <img :src="p.image" :alt="p.name" class="mw-chatbot__card-photo">
                            <div class="mw-chatbot__card-body">
                                <h4 class="mw-chatbot__card-name">{{ p.name }}</h4>
                                <!-- How well it fits what they described (PropertyMatcher). -->
                                <p v-if="p.match && p.match.score !== null" class="mw-chatbot__card-match" :title="[...p.match.reasons, ...p.match.misses].join(' · ')">
                                    <strong>{{ t('chat_widget.card.match', '{score}% match').replace('{score}', p.match.score) }}</strong>
                                    <!-- The reasons are worded in English; in other chat languages the reply explains the fit. -->
                                    <span v-if="p.match.reasons.length && (currentLanguage?.code || 'en') === 'en'">{{ p.match.reasons.slice(0, 3).join(' · ') }}</span>
                                </p>
                                <p class="mw-chatbot__card-location">
                                    <img src="/frontend/assets/images/icons/location.svg" alt="">
                                    {{ p.location }}
                                </p>
                                <p class="mw-chatbot__card-price">{{ p.price_value ? `${selectedCurrency.code} ${Math.round(p.price_value * selectedCurrency.rate).toLocaleString('en-US')}` : p.price }}</p>
                                <div class="mw-chatbot__card-stats">
                                    <span>{{ p.beds }} {{ t('chat_widget.card.bed_suffix') }}</span>
                                    <span>{{ p.baths }} {{ t('chat_widget.card.bath_suffix') }}</span>
                                    <span>{{ p.area }}</span>
                                </div>
                                <div class="mw-chatbot__card-actions">
                                    <router-link v-if="p.slug" :to="`/property-details/${p.slug}`" class="mw-chatbot__card-btn mw-chatbot__card-btn--ghost" @click="closeOnSmallScreen">{{ t('chat_widget.card.details') }}</router-link>
                                    <button type="button" class="mw-chatbot__card-btn mw-chatbot__card-btn--solid" @click="startEnquiry(p)">{{ t('chat_widget.card.enquire') }}</button>
                                </div>

                                <form v-if="enquiryFor && enquiryFor.id === p.id" class="mw-chatbot__enquiry" novalidate @submit.prevent="submitEnquiry">
                                    <p v-if="enquiryFeedback" class="mw-chatbot__enquiry-feedback" :class="`mw-chatbot__enquiry-feedback--${enquiryFeedback.type}`">{{ enquiryFeedback.text }}</p>
                                    <template v-if="enquiryFeedback?.type !== 'success'">
                                        <input v-model="enquiryForm.name" type="text" :placeholder="t('chat_widget.enquiry_form.name_placeholder')" required>
                                        <PhoneInput v-model="enquiryForm.phone" v-model:country-code="enquiryForm.phone_country_code" :placeholder="t('chat_widget.enquiry_form.phone_placeholder')" />
                                        <input v-model="enquiryForm.email" type="email" :placeholder="t('chat_widget.enquiry_form.email_placeholder')">
                                        <button type="submit" class="mw-chatbot__card-btn mw-chatbot__card-btn--solid" :disabled="enquirySubmitting">
                                            {{ enquirySubmitting ? t('chat_widget.enquiry_form.sending') : t('chat_widget.enquiry_form.submit') }}
                                        </button>
                                    </template>
                                </form>
                            </div>
                        </article>
                    </div>
                    <button v-if="m.listingQuery && m.properties && m.properties.length" type="button" class="mw-chatbot__listing-cta" @click="showOnListing(m.listingQuery, { reveal: true })">
                        <span class="mw-chatbot__listing-cta-icon" aria-hidden="true"><ChatIcon name="homes" :size="14" /></span>
                        <span class="mw-chatbot__listing-cta-text">{{ m.total > m.properties.length
                            ? t('chat_widget.agent.view_all_count', 'View all {count} on the listing page').replace('{count}', m.total)
                            : t('chat_widget.agent.view_all', 'Open these on the listing page') }}</span>
                        <span class="mw-chatbot__listing-cta-arrow" aria-hidden="true"><svg width="12" height="12" viewBox="0 0 24 24" fill="none"><path d="M5 12h14M13 6l6 6-6 6" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                    </button>
                </template>

                <div v-if="loading || identified === null" class="mw-chatbot__bubble-row mw-chatbot__bubble-row--model">
                    <span class="mw-chatbot__msg-avatar"><svg viewBox="0 0 48 48" width="20" height="20" fill="none" aria-hidden="true"><line x1="24" y1="6.5" x2="24" y2="11.5" stroke="#fff" stroke-width="2.4" stroke-linecap="round"/><circle cx="24" cy="5" r="3.4" fill="#ffd36e"/><rect x="8.5" y="11.5" width="31" height="27" rx="11" fill="#fff"/><rect x="12" y="16" width="24" height="16" rx="8" fill="#1d3561"/><ellipse class="mw-chatbot__bot-eye" cx="19" cy="23" rx="2.8" ry="3.2" fill="#7fe3ff"/><ellipse class="mw-chatbot__bot-eye" cx="29" cy="23" rx="2.8" ry="3.2" fill="#7fe3ff"/><path d="M20.5 27.8c1 .9 2.2 1.3 3.5 1.3s2.5-.4 3.5-1.3" stroke="#7fe3ff" stroke-width="1.9" stroke-linecap="round"/></svg></span>
                    <p class="mw-chatbot__text mw-chatbot__text--typing">
                        <span></span><span></span><span></span>
                    </p>
                </div>

                <form v-if="detailsPrompt && !loading" class="mw-chatbot__details" novalidate @submit.prevent="submitDetails">
                    <button type="button" class="mw-chatbot__details-close" :aria-label="t('chat_widget.details_form.close_aria', 'Not now')" @click="draft = dismissDetails()">&times;</button>
                    <p class="mw-chatbot__details-title">{{ t('chat_widget.details_form.title') }}</p>
                    <p class="mw-chatbot__details-sub">{{ t('chat_widget.details_form.subtitle') }}</p>
                    <input v-model="detailsForm.name" type="text" autocomplete="name" :placeholder="t('chat_widget.details_form.name_placeholder')" required>
                    <input v-model="detailsForm.email" type="email" autocomplete="email" :placeholder="t('chat_widget.details_form.email_placeholder')" required>
                    <PhoneInput v-model="detailsForm.phone" v-model:country-code="detailsForm.phone_country_code" :placeholder="t('chat_widget.details_form.phone_placeholder')" />
                    <p v-if="detailsError" class="mw-chatbot__enquiry-feedback mw-chatbot__enquiry-feedback--error">{{ detailsError }}</p>
                    <button type="submit" class="mw-chatbot__card-btn mw-chatbot__card-btn--solid" :disabled="detailsSubmitting">
                        {{ detailsSubmitting ? t('chat_widget.enquiry_form.sending') : t('chat_widget.details_form.submit') }}
                    </button>
                </form>
            </div>

            <div v-if="showFilters && !detailsPrompt" class="mw-chatbot__filters">
                <div class="mw-chatbot__filters-row">
                    <select v-model="filters.purpose" :aria-label="t('chat_widget.filters.purpose_aria')">
                        <option value="">{{ t('chat_widget.filters.purpose_placeholder') }}</option>
                        <option value="sale">{{ t('chat_widget.filters.buy') }}</option>
                        <option value="rent">{{ t('chat_widget.filters.rent') }}</option>
                    </select>
                    <select v-model="filters.type" :aria-label="t('chat_widget.filters.type_aria')">
                        <option value="">{{ t('chat_widget.filters.type_placeholder') }}</option>
                        <option value="apartment">{{ t('chat_widget.filters.apartment') }}</option>
                        <option value="villa">{{ t('chat_widget.filters.villa') }}</option>
                        <option value="townhouse">{{ t('chat_widget.filters.townhouse') }}</option>
                        <option value="penthouse">{{ t('chat_widget.filters.penthouse') }}</option>
                    </select>
                </div>
                <div class="mw-chatbot__filters-row">
                    <select v-model="filters.bedrooms" :aria-label="t('chat_widget.filters.bedrooms_aria')">
                        <option value="">{{ t('chat_widget.filters.bedrooms_placeholder') }}</option>
                        <option value="studio">{{ t('chat_widget.filters.studio') }}</option>
                        <option v-for="n in 5" :key="n" :value="n">{{ n }}</option>
                    </select>
                    <input v-model="filters.budget" type="text" inputmode="numeric" :placeholder="t('chat_widget.filters.budget_placeholder').replace('AED', selectedCurrency.code)">
                </div>
                <button type="button" class="mw-chatbot__filters-apply" @click="applyFilters">{{ t('chat_widget.filters.apply') }}</button>
            </div>

            <!-- They typed in another language: offer it, asked in that language. -->
            <div v-if="offeredLanguage" class="mw-chatbot__lang-offer" role="status">
                <p :dir="offeredLanguage.dir" :lang="offeredLanguage.code">{{ offeredLanguage.strings.switch_offer }}</p>
                <div class="mw-chatbot__lang-offer-actions">
                    <button type="button" class="mw-chatbot__card-btn mw-chatbot__card-btn--solid" :lang="offeredLanguage.code" @click="pickLanguage(offeredLanguage.code)">{{ offeredLanguage.native }}</button>
                    <button type="button" class="mw-chatbot__card-btn mw-chatbot__card-btn--ghost" :lang="currentLanguage?.code" @click="declineOffer">{{ currentLanguage?.native }}</button>
                </div>
            </div>

            <!-- Voice chat: replaces the input row while on; replies and property cards still appear above. -->
            <div v-if="voiceMode" class="mw-chatbot__voice" role="region" :aria-label="t('chat_widget.voice_chat.region_aria', 'Voice chat')">
                <button type="button" class="mw-chatbot__voice-orb" :class="`is-${voiceState}`" :style="voiceLevelStyle" :aria-label="voiceStatus" :disabled="voiceState === 'thinking' || voiceState === 'transcribing'" @click="tapOrb">
                    <span class="mw-chatbot__voice-ring" aria-hidden="true"></span>
                    <span v-if="voiceState === 'speaking'" class="mw-chatbot__voice-bars" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
                    <span v-else-if="voiceState === 'thinking' || voiceState === 'transcribing'" class="mw-chatbot__text--typing mw-chatbot__voice-dots" aria-hidden="true"><span></span><span></span><span></span></span>
                    <svg v-else width="26" height="26" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3" stroke="currentColor" stroke-width="1.8"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </button>
                <div class="mw-chatbot__voice-info" aria-live="polite">
                    <p class="mw-chatbot__voice-status">{{ voiceStatus }}</p>
                    <p v-if="voiceTranscript" class="mw-chatbot__voice-transcript" dir="auto" :lang="currentLanguage?.code">“{{ voiceTranscript }}”</p>
                </div>
                <button type="button" class="mw-chatbot__voice-end" :aria-label="t('chat_widget.voice_chat.end', 'End voice chat')" :title="t('chat_widget.voice_chat.end', 'End voice chat')" @click="endVoiceChat">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                </button>
            </div>

            <p v-if="micError && !voiceMode" class="mw-chatbot__mic-error" role="alert">{{ micError }}</p>

            <!-- One-tap help for the page they're on (search, filter the listing, jump to a section …). -->
            <div v-if="visibleChips.length && !detailsPrompt && !showFilters" class="mw-chatbot__suggest">
                <div ref="chipRow" class="mw-chatbot__chips" role="toolbar" :aria-label="t('chat_widget.agent.chips_aria', 'Suggestions')" @scroll.passive="updateChipsMore">
                    <button v-for="(chip, ci) in visibleChips" :key="chip.id || ci" type="button" class="mw-chatbot__chip" :class="{ 'is-primary': chip.primary }" :disabled="loading" @click="runChip(chip)">
                        <ChatIcon v-if="chip.icon" :name="chip.icon" :size="13" class="mw-chatbot__chip-icon" />{{ chip.label }}
                    </button>
                </div>
                <button v-if="chipsMore" type="button" class="mw-chatbot__chips-more" :aria-label="t('chat_widget.agent.more', 'More suggestions')" @click="scrollChips">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 6l6 6-6 6" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
            </div>

            <form v-if="!voiceMode" class="mw-chatbot__input-row" novalidate @submit.prevent="submit">
                <button type="button" class="mw-chatbot__icon-btn mw-chatbot__icon-btn--muted" :class="{ 'is-active': showFilters }" :aria-label="t('chat_widget.input.filters_aria')" :disabled="detailsPrompt" @click="toggleFilters">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </button>
                <!-- One rounded field: mic, the text, and hands-free voice chat (same layout as the CRM assistant). -->
                <div class="mw-chatbot__field" :class="{ 'is-disabled': loading || detailsPrompt }">
                    <button v-if="hearingSupported" type="button" class="mw-chatbot__field-btn" :class="{ 'is-listening': micActive }" :aria-label="t('chat_widget.input.voice_aria')" :disabled="detailsPrompt" @click="toggleMic">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3" stroke="currentColor" stroke-width="1.6"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
                </button>
                    <input ref="draftInput" v-model="draft" type="text" dir="auto" :lang="currentLanguage?.code" :placeholder="detailsPrompt ? t('chat_widget.input.details_placeholder') : (micActive ? t('chat_widget.input.listening_placeholder') : (currentLanguage?.strings?.placeholder || t('chat_widget.input.ask_placeholder')))" :disabled="loading || detailsPrompt">
                    <button v-if="voiceChatSupported" type="button" class="mw-chatbot__field-btn" :aria-label="t('chat_widget.voice_chat.start_aria', 'Start voice chat')" :title="t('chat_widget.voice_chat.start_aria', 'Start voice chat')" :disabled="detailsPrompt || loading" @click="startVoiceChat">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 10v4M8 7v10M12 4v16M16 7v10M20 10v4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </button>
                </div>
                <button type="submit" class="mw-chatbot__send" :aria-label="t('chat_widget.input.send_aria')" :disabled="loading || detailsPrompt || !draft.trim()">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="m3 11 18-8-8 18-2-8-8-2Z" stroke="#fff" stroke-width="1.6" stroke-linejoin="round"/>
                    </svg>
                </button>
            </form>
        </div>
    </div>
</template>

<style>
/* Voice chat bar — replaces the input row while hands-free voice chat is on. */
.mw-chatbot__voice {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 14px;
    border-top: 1px solid #e1e8ed;
    background: #fff;
}
.mw-chatbot__voice-orb {
    position: relative;
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 56px;
    height: 56px;
    border: 0;
    border-radius: 50%;
    background: #b9233c;
    color: #fff;
    cursor: pointer;
    transition: background 0.2s ease, transform 0.15s ease;
}
.mw-chatbot__voice-orb:hover:not(:disabled) { transform: scale(1.04); }
/* The site's global button/svg styles were dimming the icon — keep it solid white on every state. */
.mw-chatbot .mw-chatbot__voice-orb,
.mw-chatbot .mw-chatbot__voice-orb svg {
    color: #fff;
    opacity: 1;
}
.mw-chatbot .mw-chatbot__voice-orb svg { stroke: #fff; }
.mw-chatbot__voice-orb:disabled { cursor: default; }
.mw-chatbot__voice-orb.is-paused { background: #6b7094; }
.mw-chatbot__voice-orb.is-thinking { background: #244373; }
.mw-chatbot__voice-ring {
    position: absolute;
    inset: 0;
    border-radius: 50%;
    pointer-events: none;
}
/* Grows with the mic volume (--mw-voice-level, 0–1) — visible proof it hears them. */
.mw-chatbot__voice-orb.is-listening .mw-chatbot__voice-ring {
    box-shadow: 0 0 0 calc(4px + var(--mw-voice-level, 0) * 18px) rgba(185, 35, 60, 0.22);
    transition: box-shadow 0.08s linear;
}
.mw-chatbot__mic-error {
    flex-shrink: 0;
    margin: 0;
    padding: 8px 14px 0;
    font-size: 12px;
    color: #b9233c;
    background: #fff;
    border-top: 1px solid #e1e8ed;
}
.mw-chatbot__panel--dark .mw-chatbot__mic-error {
    background: #1c1f26;
    border-top-color: #2f333c;
}
.mw-chatbot__voice-bars {
    display: flex;
    align-items: center;
    gap: 3px;
    height: 24px;
}
.mw-chatbot__voice-bars i {
    display: block;
    width: 4px;
    height: 8px;
    border-radius: 2px;
    background: #fff;
    animation: mw-chatbot-voice-bar 0.9s infinite ease-in-out;
}
.mw-chatbot__voice-bars i:nth-child(2) { animation-delay: 0.15s; }
.mw-chatbot__voice-bars i:nth-child(3) { animation-delay: 0.3s; }
.mw-chatbot__voice-bars i:nth-child(4) { animation-delay: 0.45s; }
@keyframes mw-chatbot-voice-bar {
    0%, 100% { height: 6px; }
    50% { height: 22px; }
}
.mw-chatbot__voice-dots {
    padding: 0 !important;
    background: transparent !important;
}
.mw-chatbot__voice-dots span { background: #fff !important; }
.mw-chatbot__voice-info {
    flex: 1;
    min-width: 0;
}
.mw-chatbot__voice-status {
    margin: 0;
    font-size: 13px;
    font-weight: 700;
    color: #1f2340;
}
.mw-chatbot__voice-transcript {
    margin: 3px 0 0;
    font-size: 12px;
    color: #6b7094;
    overflow: hidden;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
}
.mw-chatbot__voice-end {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    border: 1px solid #e1e8ed;
    border-radius: 50%;
    background: #fff;
    color: #6b7094;
    cursor: pointer;
}
.mw-chatbot__voice-end:hover { color: #b9233c; border-color: #b9233c; }
.mw-chatbot__panel--dark .mw-chatbot__voice {
    background: #1c1f26;
    border-top-color: #2f333c;
}
.mw-chatbot__panel--dark .mw-chatbot__voice-status { color: #e8eaed; }
.mw-chatbot__panel--dark .mw-chatbot__voice-transcript { color: #9aa0ab; }
.mw-chatbot__panel--dark .mw-chatbot__voice-end {
    background: #262a33;
    border-color: #3a3f48;
    color: #9aa0ab;
}
@media (prefers-reduced-motion: reduce) {
    .mw-chatbot__voice-orb.is-listening .mw-chatbot__voice-ring { transition: none; }
    .mw-chatbot__voice-bars i { animation: none; }
}
/* "92% match · Within budget · Near school" on a chat result card. */
.mw-chatbot__card-match {
    margin: 0 0 6px;
    font-size: 10px;
    line-height: 1.35;
    color: #6a6a6a;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}
.mw-chatbot__card-match strong {
    display: inline-block;
    margin-right: 4px;
    padding: 1px 6px;
    border-radius: 999px;
    background: rgba(185, 35, 60, 0.1);
    color: #b9233c;
    font-weight: 700;
}
.mw-chatbot__panel--dark .mw-chatbot__card-match {
    color: #b8bcc6;
}
/* Details form — shown after the visitor's free first question (see submitDetails). */
.mw-chatbot__details {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin: 4px 0 8px;
    padding: 14px;
    background: #fff;
    border: 1px solid #e1e8ed;
    border-radius: 14px;
}
.mw-chatbot__details-title {
    margin: 0;
    font-size: 14px;
    font-weight: 700;
    color: #1f2340;
}
.mw-chatbot__details-sub {
    margin: 0 0 4px;
    font-size: 12px;
    color: #6b7094;
}
.mw-chatbot__details > input,
.mw-chatbot__details .mw-phone-input .iti input[type='tel'] {
    box-sizing: border-box;
    width: 100%;
    height: 40px;
    padding: 0 14px;
    border: 1px solid #e1e8ed;
    border-radius: 999px;
    background: #fff;
    color: #1f2340;
    font-size: 13px;
    font-family: "Plus Jakarta Sans", sans-serif;
    outline: none;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.mw-chatbot__details > input:focus,
.mw-chatbot__details .mw-phone-input .iti input[type='tel']:focus {
    border-color: #b9233c;
    box-shadow: 0 0 0 3px rgba(185, 35, 60, 0.1);
}
.mw-chatbot__details > input::placeholder,
.mw-chatbot__details .mw-phone-input .iti input[type='tel']::placeholder {
    color: #9aa0b8;
}
/* Phone: "🇦🇪 +971 ⌄ | number" inside the same pill as the other fields. */
.mw-chatbot__details .iti__country-container {
    padding: 0 0 0 4px;
}
.mw-chatbot__details .iti__selected-country {
    position: relative;
    height: 100%;
    background: transparent !important;
    border-radius: 999px 0 0 999px;
}
.mw-chatbot__details .iti__selected-country::after {
    content: "";
    position: absolute;
    right: 0;
    top: 10px;
    bottom: 10px;
    width: 1px;
    background: #e1e8ed;
}
.mw-chatbot__details .iti__selected-country-primary {
    padding: 0 6px 0 10px;
}
.mw-chatbot__details .mw-phone-input .iti__selected-dial-code {
    margin-left: 6px;
    font-size: 13px;
    color: #1f2340;
}
.mw-chatbot__details .mw-chatbot__card-btn {
    height: 40px;
    margin-top: 2px;
    border-radius: 999px;
    font-size: 13px;
    font-weight: 600;
}
.mw-chatbot__icon-btn:disabled {
    opacity: 0.4;
    cursor: not-allowed;
}
.mw-chatbot__panel--dark .mw-chatbot__details {
    background: #262a33;
    border-color: #3a3f48;
}
.mw-chatbot__panel--dark .mw-chatbot__details-title,
.mw-chatbot__panel--dark .mw-chatbot__details .mw-phone-input .iti__selected-dial-code {
    color: #e8eaed;
}
.mw-chatbot__panel--dark .mw-chatbot__details-sub {
    color: #a3a8b8;
}
.mw-chatbot__panel--dark .mw-chatbot__details > input,
.mw-chatbot__panel--dark .mw-chatbot__details .mw-phone-input .iti input[type='tel'] {
    background: #1c1f26;
    border-color: #3a3f48;
    color: #e8eaed;
}
.mw-chatbot__panel--dark .mw-chatbot__details .iti__selected-country::after {
    background: #3a3f48;
}

/* Launcher — animated assistant. */
.mw-chatbot__bubble {
    position: relative;
    width: 60px;
    height: 60px;
}
.mw-chatbot__bubble.is-idle {
    animation: mwBotFloat 3.2s ease-in-out infinite;
}
.mw-chatbot__bubble.is-idle::before,
.mw-chatbot__bubble.is-idle::after {
    content: "";
    position: absolute;
    inset: 0;
    border-radius: 50%;
    border: 2px solid rgba(185, 35, 60, 0.55);
    animation: mwBotRing 2.8s ease-out infinite;
    pointer-events: none;
}
.mw-chatbot__bubble.is-idle::after {
    border-color: rgba(36, 67, 115, 0.5);
    animation-delay: 1.4s;
}
.mw-chatbot__bot {
    overflow: visible;
    transition: transform 0.25s ease;
}
.mw-chatbot__bubble:hover .mw-chatbot__bot {
    transform: rotate(-8deg) scale(1.08);
}
.mw-chatbot__bot-eye {
    transform-box: fill-box;
    transform-origin: center;
    animation: mwBotBlink 4.5s infinite;
}
.mw-chatbot__bot-eyes {
    animation: mwBotLook 7s ease-in-out infinite;
}
.mw-chatbot__bot-antenna {
    transform-box: fill-box;
    transform-origin: center;
    animation: mwBotAntenna 1.6s ease-in-out infinite;
}
.mw-chatbot__online {
    position: absolute;
    top: 3px;
    right: 3px;
    width: 13px;
    height: 13px;
    border-radius: 50%;
    background: #22c55e;
    border: 2px solid #fff;
}
@keyframes mwBotFloat {
    0%, 100% { transform: translateY(0); }
    50% { transform: translateY(-5px); }
}
@keyframes mwBotRing {
    0% { transform: scale(1); opacity: 0.9; }
    100% { transform: scale(1.55); opacity: 0; }
}
@keyframes mwBotBlink {
    0%, 90%, 100% { transform: scaleY(1); }
    94% { transform: scaleY(0.1); }
}
@keyframes mwBotLook {
    0%, 20%, 100% { transform: translateX(0); }
    30%, 45% { transform: translateX(-2px); }
    55%, 70% { transform: translateX(2px); }
}
@keyframes mwBotAntenna {
    0%, 100% { fill: #fff; transform: scale(1); }
    50% { fill: #7fe3ff; transform: scale(1.25); }
}
@media (prefers-reduced-motion: reduce) {
    .mw-chatbot__bubble.is-idle,
    .mw-chatbot__bot-eye,
    .mw-chatbot__bot-eyes,
    .mw-chatbot__bot-antenna {
        animation: none;
    }
    .mw-chatbot__bubble.is-idle::before,
    .mw-chatbot__bubble.is-idle::after {
        display: none;
    }
}

/* Chat language — header pill ("🌐 EN ▾") with its dropdown, and the switch offer above the input. */
.mw-chatbot__header {
    position: relative;
}
.mw-chatbot__lang-switch {
    position: relative;
    margin-right: 6px;
}
.mw-chatbot__header .mw-chatbot__lang-btn {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    height: 28px;
    padding: 0 9px 0 8px;
    border: 0;
    border-radius: 14px;
    background: rgba(255, 255, 255, 0.14);
    color: #fff;
    font-family: "Plus Jakarta Sans", sans-serif;
    font-size: 12px;
    font-weight: 700;
    line-height: 1;
    letter-spacing: 0.03em;
    cursor: pointer;
    transition: background-color 0.15s ease;
}
.mw-chatbot__header .mw-chatbot__lang-btn:hover,
.mw-chatbot__header .mw-chatbot__lang-btn.is-open {
    background: rgba(255, 255, 255, 0.26);
}
.mw-chatbot__header .mw-chatbot__lang-btn svg,
.mw-chatbot__header .mw-chatbot__lang-btn svg * {
    color: #fff;
    stroke: #fff;
}
/* Set on the label itself — a site-wide span style otherwise makes it 13.5px regular. */
.mw-chatbot__header .mw-chatbot__lang-btn .mw-chatbot__lang-code {
    color: #fff;
    font-size: 11px;
    font-weight: 700;
    line-height: 1;
    letter-spacing: 0.06em;
}
.mw-chatbot__lang-caret {
    transition: transform 0.2s ease;
}
.mw-chatbot__lang-btn.is-open .mw-chatbot__lang-caret {
    transform: rotate(180deg);
}
.mw-chatbot__lang-menu {
    position: absolute;
    top: calc(100% + 10px);
    right: -60px;
    z-index: 5;
    width: 230px;
    padding: 6px;
    border: 1px solid #e6ebf2;
    border-radius: 14px;
    background: #fff;
    box-shadow: 0 18px 40px rgba(31, 35, 64, 0.22);
    animation: mw-chatbot-lang-in 0.16s ease-out;
}
@keyframes mw-chatbot-lang-in {
    from { opacity: 0; transform: translateY(-4px); }
}
.mw-chatbot__lang-menu-title {
    margin: 4px 10px 6px;
    color: #8a8fa6;
    font-family: "Plus Jakarta Sans", sans-serif;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.1em;
    text-transform: uppercase;
}
.mw-chatbot__lang-menu ul {
    max-height: 280px;
    overflow-y: auto;
    margin: 0;
    padding: 0;
    list-style: none;
}
.mw-chatbot__lang-option {
    display: flex;
    width: 100%;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 7px 10px;
    border: 0;
    border-radius: 9px;
    background: transparent;
    color: #1f2340;
    font-family: "Plus Jakarta Sans", sans-serif;
    text-align: start;
    cursor: pointer;
    transition: background-color 0.12s ease;
}
.mw-chatbot__lang-option-text {
    display: flex;
    flex-direction: column;
    align-items: flex-start; /* right-to-left names (العربية, اردو) line up with the rest */
    gap: 1px;
}
.mw-chatbot__lang-option-text strong {
    font-size: 13px;
    font-weight: 700;
}
.mw-chatbot__lang-option-text small {
    color: #8a8fa6;
    font-size: 11px;
    font-weight: 500;
}
.mw-chatbot__lang-option:hover {
    background: #f4f6fb;
}
.mw-chatbot__lang-option.is-current {
    background: rgba(36, 67, 115, 0.08);
    color: #244373;
}
.mw-chatbot__lang-offer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    padding: 10px 14px;
    border-top: 1px solid #e1e8ed;
    background: #fff8e8;
}
.mw-chatbot__lang-offer p {
    flex: 1 1 100%;
    margin: 0;
    font-size: 12px;
    color: #1f2340;
}
.mw-chatbot__lang-offer-actions {
    display: flex;
    gap: 8px;
}
.mw-chatbot__panel--dark .mw-chatbot__lang-offer p {
    color: #e8eaed;
}
.mw-chatbot__panel--dark .mw-chatbot__lang-menu {
    background: #262a33;
    border-color: #343841;
}
.mw-chatbot__panel--dark .mw-chatbot__lang-option {
    color: #e8eaed;
}
.mw-chatbot__panel--dark .mw-chatbot__lang-option:hover {
    background: #2f343e;
}
.mw-chatbot__panel--dark .mw-chatbot__lang-option.is-current {
    background: rgba(127, 227, 255, 0.1);
    color: #9fdcff;
}
.mw-chatbot__panel--dark .mw-chatbot__lang-offer {
    background: #2a2618;
    border-color: #343841;
}

/* "Not now" on the details form — the message goes back into the input box. */
.mw-chatbot__details {
    position: relative;
}
.mw-chatbot__details-close {
    position: absolute;
    top: 8px;
    right: 8px;
    width: 26px;
    height: 26px;
    padding: 0;
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: #8a8fa6;
    font-size: 20px;
    line-height: 1;
    cursor: pointer;
}
.mw-chatbot__details-close:hover {
    background: #f4f6fb;
    color: #b9233c;
}

/* ---- Page guide: launcher (robot + halo + "Ask Noor" label), the nudge card, page chips, applied state, highlights card. ---- */

/* Launcher: a navy pill — robot avatar, "Ask Noor anything" and a rotating example — with a crisp
   animated gradient border. A plain circle while the chat is open, while nudging, and on phones. */
.mw-chatbot .mw-chatbot__bubble {
    position: relative;
    width: 62px;
    height: 62px;
    padding: 0;
    gap: 12px;
    border-radius: 999px;
    background: linear-gradient(135deg, #c1263f 0%, #244373 100%);
    box-shadow: 0 12px 30px rgba(16, 22, 44, 0.3);
    transition: width 0.35s cubic-bezier(0.2, 0.9, 0.3, 1), transform 0.2s ease, box-shadow 0.2s ease;
}
.mw-chatbot .mw-chatbot__bubble:hover { transform: translateY(-2px); box-shadow: 0 16px 36px rgba(16, 22, 44, 0.38); }
.mw-chatbot .mw-chatbot__bubble.is-pill {
    width: auto;
    justify-content: flex-start;
    padding: 5px 20px 5px 5px;
    background: #16213f;
    isolation: isolate;
}
/* The moving gradient border (masked to a 2px ring). */
.mw-chatbot .mw-chatbot__bubble.is-pill::before {
    content: "";
    display: block;
    position: absolute;
    inset: 0;
    padding: 2px;
    border: 0;
    border-radius: inherit;
    background: linear-gradient(90deg, #c1263f, #ffd36e, #7fe3ff, #244373, #c1263f);
    background-size: 300% 100%;
    -webkit-mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);
    -webkit-mask-composite: xor;
    mask-composite: exclude;
    opacity: 1;
    transform: none;
    animation: mwBorderFlow 4s linear infinite;
    pointer-events: none;
}
.mw-chatbot .mw-chatbot__bubble.is-idle::after { display: none; }
.mw-chatbot .mw-chatbot__bubble:not(.is-pill).is-idle::before { display: none; }
.mw-chatbot__launcher-avatar {
    position: relative;
    flex-shrink: 0;
    width: 52px;
    height: 52px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #c1263f 0%, #7a2b5e 50%, #244373 100%);
    box-shadow: inset 0 0 0 2px rgba(255, 255, 255, 0.25);
}
.mw-chatbot__bubble:not(.is-pill) .mw-chatbot__launcher-avatar { width: 62px; height: 62px; box-shadow: none; background: none; }
.mw-chatbot__bubble .mw-chatbot__bot { position: relative; z-index: 1; filter: drop-shadow(0 2px 3px rgba(0, 0, 0, 0.2)); }
.mw-chatbot__launcher-text { display: flex; flex-direction: column; align-items: flex-start; gap: 2px; text-align: start; white-space: nowrap; }
.mw-chatbot__launcher-title { font-size: 14.5px; font-weight: 800; color: #fff; letter-spacing: -0.01em; }
.mw-chatbot__launcher-sub { display: block; min-width: 220px; font-size: 12px; font-weight: 500; color: rgba(255, 255, 255, 0.72); }
.mw-chatbot__bot-cheek { animation: mwBotBlush 3.5s ease-in-out infinite; }
.mw-chatbot .mw-chatbot__online {
    top: 1px;
    right: 1px;
    width: 13px;
    height: 13px;
    z-index: 2;
    border-color: #16213f;
    animation: mwOnlinePulse 2s ease-out infinite;
}
@keyframes mwBorderFlow { to { background-position: 300% 0; } }
@keyframes mwBotBlush { 0%, 100% { opacity: 0.45; } 50% { opacity: 1; } }
@keyframes mwOnlinePulse {
    0% { box-shadow: 0 0 0 0 rgba(34, 197, 94, 0.6); }
    100% { box-shadow: 0 0 0 9px rgba(34, 197, 94, 0); }
}
@media (max-width: 767px) {
    .mw-chatbot .mw-chatbot__bubble.is-pill { width: 62px; padding: 0; justify-content: center; background: linear-gradient(135deg, #c1263f 0%, #244373 100%); }
    .mw-chatbot .mw-chatbot__bubble.is-pill::before { display: none; }
    .mw-chatbot__launcher-text { display: none; }
    .mw-chatbot__bubble.is-pill .mw-chatbot__launcher-avatar { width: 62px; height: 62px; background: none; box-shadow: none; }
}


/* Launcher tip: a small chat message beside the robot, tail pointing at it. */
.mw-chatbot__tip {
    position: absolute;
    right: 74px;
    bottom: 8px;
    display: flex;
    align-items: flex-start;
    gap: 2px;
    width: max-content;
    max-width: min(320px, calc(100vw - 100px));
    padding: 10px 8px 11px 14px;
    border-radius: 16px 16px 4px 16px;
    background: #fff;
    box-shadow: 0 10px 28px rgba(16, 22, 44, 0.18), 0 0 0 1px rgba(36, 67, 115, 0.06);
}
.mw-chatbot__tip::after {
    content: "";
    position: absolute;
    right: -6px;
    bottom: 10px;
    width: 12px;
    height: 12px;
    background: #fff;
    transform: rotate(45deg);
    border-radius: 2px;
    box-shadow: 3px -3px 6px rgba(16, 22, 44, 0.05);
}
.mw-chatbot__tip-body {
    display: flex;
    flex-direction: column;
    gap: 2px;
    padding: 0;
    border: 0;
    background: none;
    text-align: start;
    cursor: pointer;
}
.mw-chatbot__tip-name {
    white-space: nowrap;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.02em;
    background: linear-gradient(90deg, #c1263f, #244373);
    -webkit-background-clip: text;
    background-clip: text;
    color: transparent;
}
.mw-chatbot__tip-text { font-size: 13.5px; font-weight: 600; line-height: 1.35; color: #1f2340; white-space: nowrap; }
@media (max-width: 420px) { .mw-chatbot__tip-text { white-space: normal; } }
.mw-chatbot__tip-body:hover .mw-chatbot__tip-text { color: #c1263f; }
.mw-chatbot__tip-close {
    flex-shrink: 0;
    width: 20px;
    height: 20px;
    margin-top: -2px;
    border: 0;
    border-radius: 50%;
    background: none;
    color: #9aa0ab;
    font-size: 16px;
    line-height: 1;
    cursor: pointer;
}
.mw-chatbot__tip-close:hover { background: #f1f3f7; color: #1f2340; }
.mw-chatbot-tip-enter-active { transition: opacity 0.3s ease, transform 0.4s cubic-bezier(0.2, 0.9, 0.3, 1.3); transform-origin: right bottom; }
.mw-chatbot-tip-leave-active { transition: opacity 0.2s ease, transform 0.2s ease; transform-origin: right bottom; }
.mw-chatbot-tip-enter-from, .mw-chatbot-tip-leave-to { opacity: 0; transform: translateX(8px) scale(0.9); }
/* The robot gives a little hop when it "says" something. */
.mw-chatbot .mw-chatbot__bubble.is-hinting { animation: mwLauncherHop 0.6s ease 1; }
@keyframes mwLauncherHop { 30% { transform: translateY(-6px); } 60% { transform: translateY(0); } 80% { transform: translateY(-2px); } }
[dir="rtl"] .mw-chatbot__tip { right: auto; left: 74px; border-radius: 16px 16px 16px 4px; }
[dir="rtl"] .mw-chatbot__tip::after { right: auto; left: -6px; }
@media (prefers-reduced-motion: reduce) { .mw-chatbot .mw-chatbot__bubble.is-hinting { animation: none; } }


/* Launcher icon: gradient orb + spinning light ring, a chat bubble whose dots "type", and a sparkle. */
.mw-chatbot .mw-chatbot__bubble:not(.is-pill) .mw-chatbot__launcher-avatar {
    background: radial-gradient(circle at 30% 25%, #e0485f 0%, #a32a52 45%, #244373 100%);
    overflow: visible;
}
.mw-chatbot__bubble.is-idle .mw-chatbot__launcher-avatar::before {
    content: "";
    position: absolute;
    inset: -3px;
    border-radius: 50%;
    padding: 3px;
    background: conic-gradient(from 0deg, transparent 0 55%, #ffd36e 70%, #7fe3ff 85%, transparent 100%);
    -webkit-mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);
    -webkit-mask-composite: xor;
    mask-composite: exclude;
    animation: mwOrbSpin 3.2s linear infinite;
    pointer-events: none;
}
.mw-chatbot__ai-icon { position: relative; z-index: 1; margin-top: 3px; filter: drop-shadow(0 3px 4px rgba(0, 0, 0, 0.22)); transition: transform 0.25s ease; }
.mw-chatbot__bubble:hover .mw-chatbot__ai-icon { transform: scale(1.08) rotate(-4deg); }
.mw-chatbot__ai-dot { animation: mwAiDot 1.4s ease-in-out infinite; transform-box: fill-box; transform-origin: center; }
.mw-chatbot__ai-dot:nth-of-type(2) { animation-delay: 0.18s; }
.mw-chatbot__ai-dot:nth-of-type(3) { animation-delay: 0.36s; }
.mw-chatbot__ai-spark { transform-box: fill-box; transform-origin: center; animation: mwAiSpark 2.4s ease-in-out infinite; }
@keyframes mwOrbSpin { to { transform: rotate(360deg); } }
@keyframes mwAiDot { 0%, 60%, 100% { transform: translateY(0); opacity: 0.55; } 30% { transform: translateY(-2.5px); opacity: 1; } }
@keyframes mwAiSpark { 0%, 100% { transform: scale(0.6) rotate(0); opacity: 0.6; } 50% { transform: scale(1.15) rotate(45deg); opacity: 1; } }
@media (prefers-reduced-motion: reduce) {
    .mw-chatbot__bubble .mw-chatbot__launcher-avatar::before, .mw-chatbot__ai-dot, .mw-chatbot__ai-spark { animation: none; }
}


/* Compact welcome: greeting, one line, four one-line buttons — leaves room for the conversation. */
.mw-chatbot .mw-chatbot__welcome { padding: 12px; border-radius: 16px; }
.mw-chatbot .mw-chatbot__welcome-title { font-size: 15px; margin: 0 0 2px; }
.mw-chatbot .mw-chatbot__welcome-text { font-size: 12.5px; margin: 0 0 10px; }
.mw-chatbot .mw-chatbot__welcome-grid { gap: 6px; }
.mw-chatbot .mw-chatbot__cap { flex-direction: row; align-items: center; gap: 8px; padding: 7px 9px; border-radius: 12px; }
.mw-chatbot .mw-chatbot__cap-icon { width: 26px; height: 26px; margin: 0; border-radius: 8px; flex-shrink: 0; }
.mw-chatbot .mw-chatbot__cap strong { font-size: 12px; line-height: 1.25; }
.mw-chatbot__cap.is-red .mw-chatbot__cap-icon { color: #c1263f; }
.mw-chatbot__cap.is-gold .mw-chatbot__cap-icon { color: #b7791f; }
.mw-chatbot__cap.is-blue .mw-chatbot__cap-icon { color: #244373; }
.mw-chatbot__cap.is-green .mw-chatbot__cap-icon { color: #15803d; }


/* AI robot launcher icon: floats, blinks, glances, antenna glows, sparkle twinkles. */
.mw-chatbot__ai-icon { margin-top: 0; animation: mwAiFloat 3s ease-in-out infinite; overflow: visible; }
.mw-chatbot__ai-eye { transform-box: fill-box; transform-origin: center; animation: mwAiBlink 4.2s infinite; }
.mw-chatbot__ai-eyes { animation: mwAiLook 6.5s ease-in-out infinite; }
.mw-chatbot__ai-antenna { transform-box: fill-box; transform-origin: center; animation: mwAiAntenna 1.8s ease-in-out infinite; }
@keyframes mwAiFloat { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-2.5px); } }
@keyframes mwAiBlink { 0%, 44%, 50%, 100% { transform: scaleY(1); } 47% { transform: scaleY(0.12); } }
@keyframes mwAiLook { 0%, 30%, 100% { transform: translateX(0); } 40%, 55% { transform: translateX(2px); } 65%, 80% { transform: translateX(-2px); } }
@keyframes mwAiAntenna { 0%, 100% { opacity: 0.65; filter: drop-shadow(0 0 0 #7fe3ff); } 50% { opacity: 1; filter: drop-shadow(0 0 4px #7fe3ff); } }
@media (prefers-reduced-motion: reduce) { .mw-chatbot__ai-icon, .mw-chatbot__ai-eye, .mw-chatbot__ai-eyes, .mw-chatbot__ai-antenna { animation: none; } }


/* "View all on the listing page" under the property cards: a link row — icon badge, bold text, arrow. */
.mw-chatbot .mw-chatbot__panel .mw-chatbot__listing-cta {
    display: flex !important;
    align-items: center;
    gap: 10px;
    width: calc(100% - 34px);
    margin: 8px 0 4px 34px;
    padding: 7px 8px 7px 7px !important;
    border: 1px solid #eadfe6;
    border-radius: 14px;
    background: linear-gradient(90deg, #fff3f5 0%, #f1f5fc 100%);
    color: #1f2340;
    text-align: start;
    cursor: pointer;
    box-shadow: 0 2px 8px rgba(31, 35, 64, 0.05);
    transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
}
.mw-chatbot .mw-chatbot__panel .mw-chatbot__listing-cta:hover { transform: translateY(-1px); border-color: #e3b6c0; box-shadow: 0 8px 18px rgba(185, 35, 60, 0.14); }
.mw-chatbot__listing-cta-icon {
    flex-shrink: 0;
    width: 30px;
    height: 30px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #c1263f, #244373);
    color: #fff;
}
.mw-chatbot .mw-chatbot__panel .mw-chatbot__listing-cta-text { flex: 1; font-size: 13px !important; font-weight: 700 !important; line-height: 1.3; color: #1f2340; }
.mw-chatbot__listing-cta-arrow {
    flex-shrink: 0;
    width: 26px;
    height: 26px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #fff;
    color: #b9233c;
    box-shadow: 0 1px 4px rgba(31, 35, 64, 0.12);
    transition: transform 0.15s ease;
}
.mw-chatbot__listing-cta:hover .mw-chatbot__listing-cta-arrow { transform: translateX(2px); background: #b9233c; color: #fff; }
[dir="rtl"] .mw-chatbot .mw-chatbot__panel .mw-chatbot__listing-cta { margin: 8px 34px 4px 0; }
[dir="rtl"] .mw-chatbot__listing-cta-arrow svg { transform: scaleX(-1); }
.mw-chatbot__panel--dark .mw-chatbot__listing-cta { background: rgba(255, 255, 255, 0.06) !important; border-color: rgba(255, 255, 255, 0.14) !important; }
.mw-chatbot__panel--dark .mw-chatbot__listing-cta-text { color: #f1f3fa !important; }


/* ==== Panel size, header and footer — same proportions as the CRM assistant. ==== */
.mw-chatbot .mw-chatbot__panel {
    bottom: 0;
    width: min(380px, calc(100vw - 24px));
    height: min(600px, calc(100vh - 100px));
    border-radius: 22px;
    box-shadow: 0 26px 64px rgba(16, 22, 44, 0.28);
    animation: mwPanelPop 0.28s cubic-bezier(0.2, 0.9, 0.3, 1.2) both;
}
@keyframes mwPanelPop { from { opacity: 0; transform: translateY(16px) scale(0.96); } }
@media (max-width: 767px) {
    /* Phones: a sheet pinned to the visible screen. Hanging it off the launcher (raised 78px over the
       bottom nav) with a viewport-tall height pushed the header off the top. Covers the bottom nav
       while open; × closes it. */
    .mw-chatbot .mw-chatbot__panel {
        position: fixed;
        top: calc(10px + env(safe-area-inset-top, 0px));
        right: 8px;
        bottom: calc(10px + env(safe-area-inset-bottom, 0px));
        left: 8px;
        width: auto;
        height: auto;
        max-height: none;
        border-radius: 20px;
    }
}
/* Header: the name shortens, the buttons stay — the × is always visible. */
.mw-chatbot .mw-chatbot__header { gap: 8px; }
.mw-chatbot .mw-chatbot__header > div:not(.mw-chatbot__header-actions):not(.mw-chatbot__header-avatar) { flex: 1 1 auto; min-width: 0; }
.mw-chatbot .mw-chatbot__header-name { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 100%; }
.mw-chatbot .mw-chatbot__header-sub { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mw-chatbot .mw-chatbot__header-actions { flex: 0 0 auto; display: flex; align-items: center; gap: 2px; }
.mw-chatbot .mw-chatbot__header-actions .mw-chatbot__icon-btn { width: 30px; height: 30px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; }
.mw-chatbot .mw-chatbot__header-actions .mw-chatbot__icon-btn:last-child { background: rgba(255, 255, 255, 0.16); margin-inline-start: 2px; }
.mw-chatbot .mw-chatbot__header-actions .mw-chatbot__icon-btn:last-child:hover { background: rgba(255, 255, 255, 0.3); }

/* Footer: filter · one rounded field (mic, text, voice chat) · send. */
.mw-chatbot .mw-chatbot__input-row { display: flex; align-items: center; gap: 6px; padding: 10px 12px 12px; background: #fff; }
.mw-chatbot .mw-chatbot__field {
    flex: 1 1 auto;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: 2px;
    padding: 3px 4px;
    border: 1.5px solid #e6e9f0;
    border-radius: 999px;
    background: #f7f8fc;
    transition: border-color 0.15s ease, box-shadow 0.15s ease, background 0.15s ease;
}
.mw-chatbot .mw-chatbot__field:focus-within { border-color: #c1263f; background: #fff; box-shadow: 0 0 0 4px rgba(185, 35, 60, 0.1); }
.mw-chatbot .mw-chatbot__field.is-disabled { opacity: 0.7; }
.mw-chatbot .mw-chatbot__input-row .mw-chatbot__field input {
    flex: 1 1 auto;
    min-width: 0;
    height: 34px;
    padding: 0 6px;
    border: 0 !important;
    border-radius: 0;
    background: transparent !important;
    box-shadow: none !important;
    font-size: 13.5px;
    outline: none;
}
.mw-chatbot .mw-chatbot__field-btn {
    flex: 0 0 auto;
    width: 32px;
    height: 32px;
    padding: 0;
    border: 0;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: transparent;
    color: #6b7094;
    cursor: pointer;
    transition: background 0.15s ease, color 0.15s ease;
}
.mw-chatbot .mw-chatbot__field-btn:hover:not(:disabled) { background: #eef0f6; color: #c1263f; }
.mw-chatbot .mw-chatbot__field-btn:disabled { opacity: 0.45; cursor: default; }
.mw-chatbot .mw-chatbot__field-btn.is-listening { background: #c1263f; color: #fff; animation: mwMicPing 1.2s infinite; }
@keyframes mwMicPing { 0% { box-shadow: 0 0 0 0 rgba(193, 38, 63, 0.5); } 100% { box-shadow: 0 0 0 10px rgba(193, 38, 63, 0); } }
.mw-chatbot .mw-chatbot__input-row .mw-chatbot__send { flex: 0 0 auto; width: 42px; height: 42px; border-radius: 50%; }
.mw-chatbot__panel--dark .mw-chatbot__input-row { background: #1c1f26; }
.mw-chatbot__panel--dark .mw-chatbot__field { background: #262a33; border-color: #3a3f48; }
.mw-chatbot__panel--dark .mw-chatbot__field input { color: #e8eaed; }
.mw-chatbot__panel--dark .mw-chatbot__field-btn { color: #a3a9b6; }
.mw-chatbot__panel--dark .mw-chatbot__field-btn:hover:not(:disabled) { background: #323743; }
@media (prefers-reduced-motion: reduce) { .mw-chatbot .mw-chatbot__panel, .mw-chatbot__field-btn.is-listening { animation: none; } }

/* The nudge card. */
.mw-chatbot__nudge {
    position: absolute;
    right: 0;
    bottom: calc(100% + 16px);
    width: min(300px, calc(100vw - 32px));
    padding: 12px 14px 14px;
    border-radius: 18px 18px 6px 18px;
    background: #fff;
    box-shadow: 0 18px 44px rgba(31, 35, 64, 0.25);
}
/* Gradient frame. */
.mw-chatbot__nudge::before {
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
.mw-chatbot__nudge::after {
    content: "";
    position: absolute;
    right: 24px;
    bottom: -7px;
    width: 14px;
    height: 14px;
    background: #fff;
    transform: rotate(45deg);
    box-shadow: 3px 3px 6px rgba(31, 35, 64, 0.08);
}
.mw-chatbot__nudge-head { display: flex; align-items: center; gap: 7px; margin-bottom: 8px; }
.mw-chatbot__nudge-avatar {
    width: 26px;
    height: 26px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #b9233c, #244373);
    color: #fff;
    font-size: 12px;
    font-weight: 800;
}
.mw-chatbot__nudge-name { font-size: 13px; font-weight: 800; color: #1f2340; }
.mw-chatbot__nudge-badge {
    padding: 1px 6px;
    border-radius: 6px;
    background: linear-gradient(90deg, #b9233c, #244373);
    color: #fff;
    font-size: 9.5px;
    font-weight: 800;
    letter-spacing: 0.06em;
}
.mw-chatbot__nudge-close {
    margin-inline-start: auto;
    width: 24px;
    height: 24px;
    border: 0;
    border-radius: 50%;
    background: none;
    color: #9aa0ab;
    font-size: 18px;
    line-height: 1;
    cursor: pointer;
}
.mw-chatbot__nudge-close:hover { background: #f1f3f7; color: #1f2340; }
.mw-chatbot__nudge-text { margin: 0 0 12px; font-size: 14px; line-height: 1.5; font-weight: 500; color: #1f2340; }
.mw-chatbot__nudge-typing { display: flex; gap: 4px; margin: 4px 0 6px; }
.mw-chatbot__nudge-typing span {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #b9233c;
    animation: mwNudgeDot 1s infinite ease-in-out;
}
.mw-chatbot__nudge-typing span:nth-child(2) { animation-delay: 0.15s; background: #7a2b5e; }
.mw-chatbot__nudge-typing span:nth-child(3) { animation-delay: 0.3s; background: #244373; }
@keyframes mwNudgeDot { 0%, 100% { transform: translateY(0); opacity: 0.5; } 50% { transform: translateY(-4px); opacity: 1; } }
.mw-chatbot__nudge-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.mw-chatbot__nudge-cta,
.mw-chatbot__nudge-talk {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 14px;
    border-radius: 999px;
    font-size: 12.5px;
    font-weight: 700;
    cursor: pointer;
    transition: transform 0.15s ease, filter 0.15s ease, background 0.15s ease;
}
.mw-chatbot__nudge-cta { border: 0; background: linear-gradient(90deg, #b9233c 0%, #244373 100%); color: #fff; box-shadow: 0 6px 16px rgba(185, 35, 60, 0.3); }
.mw-chatbot__nudge-cta:hover { transform: translateY(-1px); filter: brightness(1.08); }
.mw-chatbot__nudge-talk { border: 1px solid #d9dfe8; background: #fff; color: #244373; }
.mw-chatbot__nudge-talk:hover { border-color: #b9233c; color: #b9233c; }
.mw-chatbot-nudge-enter-active { transition: opacity 0.3s ease, transform 0.4s cubic-bezier(0.2, 0.9, 0.3, 1.3); }
.mw-chatbot-nudge-leave-active { transition: opacity 0.2s ease, transform 0.2s ease; }
.mw-chatbot-nudge-enter-from,
.mw-chatbot-nudge-leave-to { opacity: 0; transform: translateY(10px) scale(0.92); transform-origin: bottom right; }
/* The robot waves while it has something to say. */
.mw-chatbot__bubble.is-nudging { animation: mwBotWave 1.6s ease-in-out infinite; }
@keyframes mwBotWave {
    0%, 60%, 100% { transform: rotate(0) translateY(0); }
    10% { transform: rotate(-12deg) translateY(-4px); }
    20% { transform: rotate(10deg) translateY(-4px); }
    30% { transform: rotate(-8deg) translateY(-2px); }
    40% { transform: rotate(6deg); }
}
@keyframes mwBotSpark {
    0%, 100% { transform: scale(1) rotate(0); opacity: 1; }
    50% { transform: scale(1.3) rotate(20deg); opacity: 0.7; }
}

.mw-chatbot__chips {
    flex-shrink: 0;
    display: flex;
    gap: 6px;
    padding: 8px 12px;
    overflow-x: auto;
    scrollbar-width: none;
    border-top: 1px solid #e1e8ed;
    background: #fff;
}
.mw-chatbot__chips::-webkit-scrollbar { display: none; }
.mw-chatbot__chip {
    flex-shrink: 0;
    padding: 6px 12px;
    border: 1px solid #d9dfe8;
    border-radius: 999px;
    background: #f7f8fb;
    color: #244373;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
    cursor: pointer;
    transition: background 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}
.mw-chatbot__chip:hover:not(:disabled) { border-color: #b9233c; color: #b9233c; background: #fff; }
.mw-chatbot__chip:disabled { opacity: 0.55; cursor: default; }
.mw-chatbot__chip.is-primary {
    border-color: transparent;
    background: linear-gradient(90deg, #b9233c 0%, #244373 100%);
    color: #fff;
}
.mw-chatbot__chip.is-primary:hover:not(:disabled) { color: #fff; filter: brightness(1.08); }
.mw-chatbot__panel--dark .mw-chatbot__chips { background: #1c1f26; border-top-color: #2f333c; }
.mw-chatbot__panel--dark .mw-chatbot__chip:not(.is-primary) { background: #262a33; border-color: #3a3f48; color: #c9d4ea; }

.mw-chatbot__applied {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin: -4px 0 10px;
}
.mw-chatbot__applied-done {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 10px;
    border-radius: 999px;
    background: #e8f7ee;
    color: #15803d;
    font-size: 12px;
    font-weight: 700;
    animation: mwAppliedIn 0.45s cubic-bezier(0.2, 0.9, 0.3, 1.4);
}
.mw-chatbot__applied-btn {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 0;
    border: 0;
    background: none;
    color: #b9233c;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
}
.mw-chatbot__applied-btn:hover { text-decoration: underline; }
@keyframes mwAppliedIn {
    from { transform: scale(0.6); opacity: 0; }
    to { transform: scale(1); opacity: 1; }
}

.mw-chatbot__insight {
    margin: -2px 0 12px;
    padding: 12px;
    border-radius: 12px;
    background: linear-gradient(135deg, rgba(185, 35, 60, 0.06), rgba(36, 67, 115, 0.08));
    border: 1px solid rgba(36, 67, 115, 0.14);
    animation: mwAppliedIn 0.35s ease-out;
}
.mw-chatbot__insight-badge {
    display: inline-flex;
    gap: 4px;
    margin: 0 0 8px;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    background: #eef1f7;
    color: #244373;
}
.mw-chatbot__insight-badge.is-positive { background: #e8f7ee; color: #15803d; }
.mw-chatbot__insight-badge.is-caution { background: #fff4e5; color: #b45309; }
.mw-chatbot__insight-stats { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
.mw-chatbot__insight-stat {
    padding: 3px 8px;
    border-radius: 6px;
    font-size: 11.5px;
    font-weight: 700;
    background: #fff;
    color: #244373;
    border: 1px solid #e1e8ed;
}
.mw-chatbot__insight-stat.is-positive { color: #15803d; border-color: #bfe8cf; }
.mw-chatbot__insight-stat.is-caution { color: #b45309; border-color: #fbd9a8; }
.mw-chatbot__insight-points { margin: 0 0 8px; padding: 0; list-style: none; }
.mw-chatbot__insight-points li {
    position: relative;
    padding-inline-start: 18px;
    margin-bottom: 4px;
    font-size: 12.5px;
    line-height: 1.45;
    color: #1f2340;
}
.mw-chatbot__insight-points li::before {
    content: "✓";
    position: absolute;
    inset-inline-start: 0;
    color: #b9233c;
    font-weight: 700;
}
.mw-chatbot__insight-empty,
.mw-chatbot__insight-note { margin: 0 0 8px; font-size: 11.5px; color: #6b7094; }
.mw-chatbot__insight-actions { display: flex; gap: 6px; flex-wrap: wrap; }
.mw-chatbot__panel--dark .mw-chatbot__insight { background: #232733; border-color: #343a48; }
.mw-chatbot__panel--dark .mw-chatbot__insight-points li { color: #e8eaed; }
.mw-chatbot__panel--dark .mw-chatbot__insight-stat { background: #1c1f26; border-color: #3a3f48; }

/* Where the assistant took them on the page glows for a moment. */
.mw-ai-spotlight {
    animation: mwAiSpotlight 2.6s ease-out;
    border-radius: 12px;
}
@keyframes mwAiSpotlight {
    0% { box-shadow: 0 0 0 0 rgba(185, 35, 60, 0); }
    15% { box-shadow: 0 0 0 4px rgba(185, 35, 60, 0.45), 0 0 28px rgba(185, 35, 60, 0.25); }
    100% { box-shadow: 0 0 0 0 rgba(185, 35, 60, 0); }
}

@media (prefers-reduced-motion: reduce) {
    .mw-chatbot__bubble.is-nudging,
    .mw-chatbot__bubble.is-pill::before,
    .mw-chatbot__bot-cheek,
    .mw-chatbot__online,
    .mw-chatbot__nudge-typing span,
    .mw-chatbot__applied-done,
    .mw-chatbot__insight,
    .mw-ai-spotlight { animation: none; }
    .mw-chatbot-nudge-enter-active,
    .mw-chatbot-nudge-leave-active { transition: none; }
}

/* One font for the whole assistant — the page's own text styles (sizes, weights, fonts) must not leak in. */
.mw-chatbot,
.mw-chatbot button,
.mw-chatbot input,
.mw-chatbot select,
.mw-chatbot p,
.mw-chatbot div,
.mw-chatbot span,
.mw-chatbot li,
.mw-guide,
.mw-guide p,
.mw-guide button {
    font-family: "Plus Jakarta Sans", "Segoe UI", system-ui, -apple-system, sans-serif;
    -webkit-font-smoothing: antialiased;
    -moz-osx-font-smoothing: grayscale;
}
.mw-chatbot .mw-chatbot__text,
.mw-chatbot .mw-chatbot__text--rich,
.mw-chatbot .mw-chatbot__text--rich span,
.mw-chatbot .mw-chatbot__text--rich li {
    font-size: 13.5px;
    font-weight: 500;
    line-height: 1.6;
    letter-spacing: -0.003em;
}
.mw-chatbot .mw-chatbot__bubble-row--model .mw-chatbot__text,
.mw-chatbot .mw-chatbot__bubble-row--model .mw-chatbot__text span,
.mw-chatbot .mw-chatbot__bubble-row--model .mw-chatbot__text li { color: #2a2d45; }
.mw-chatbot .mw-chatbot__text--rich strong { font-weight: 800; }
.mw-chatbot .mw-chatbot__bubble-row--model .mw-chatbot__text .mw-chatbot__money { color: #b9233c; font-weight: 800; }
/* Dark theme — must out-rank the span/li colour above, or reply text stays navy on the dark bubble. */
.mw-chatbot .mw-chatbot__panel--dark .mw-chatbot__bubble-row--model .mw-chatbot__text,
.mw-chatbot .mw-chatbot__panel--dark .mw-chatbot__bubble-row--model .mw-chatbot__text span,
.mw-chatbot .mw-chatbot__panel--dark .mw-chatbot__bubble-row--model .mw-chatbot__text li { color: #e8eaed; }
.mw-chatbot .mw-chatbot__panel--dark .mw-chatbot__bubble-row--model .mw-chatbot__text .mw-chatbot__money { color: #b9233c; }

/* ==== Look & feel: header, welcome card, message bubbles, chips, input (overrides the base chat styles). ==== */
.mw-chatbot .mw-chatbot__panel {
    border-radius: 22px;
    box-shadow: 0 24px 60px rgba(16, 22, 44, 0.28), 0 0 0 1px rgba(36, 67, 115, 0.06);
}
.mw-chatbot .mw-chatbot__header {
    position: relative;
    padding: 14px 14px 14px 16px;
    background:
        radial-gradient(120% 140% at 0% 0%, rgba(255, 211, 110, 0.28) 0%, transparent 45%),
        radial-gradient(120% 140% at 100% 100%, rgba(127, 227, 255, 0.22) 0%, transparent 50%),
        linear-gradient(120deg, #c1263f 0%, #7a2b5e 48%, #244373 100%);
}
.mw-chatbot .mw-chatbot__header-avatar {
    position: relative;
    width: 40px;
    height: 40px;
    background: rgba(255, 255, 255, 0.16);
    box-shadow: inset 0 0 0 1.5px rgba(255, 255, 255, 0.45);
}
.mw-chatbot__header-dot {
    position: absolute;
    right: -1px;
    bottom: 1px;
    width: 11px;
    height: 11px;
    border-radius: 50%;
    background: #22c55e;
    border: 2px solid #fff;
    animation: mwOnlinePulse 2s ease-out infinite;
}
.mw-chatbot .mw-chatbot__header-name { display: flex; align-items: center; gap: 6px; font-size: 15px; font-weight: 800; }
.mw-chatbot__header-badge {
    padding: 1px 6px;
    border-radius: 6px;
    background: rgba(255, 255, 255, 0.22);
    font-size: 9.5px;
    font-weight: 800;
    letter-spacing: 0.06em;
}
.mw-chatbot .mw-chatbot__header-sub { font-size: 11.5px; opacity: 0.9; }

.mw-chatbot .mw-chatbot__messages {
    gap: 12px;
    padding: 16px 14px;
    background:
        radial-gradient(circle at 12% 8%, rgba(185, 35, 60, 0.05) 0, transparent 40%),
        radial-gradient(circle at 90% 80%, rgba(36, 67, 115, 0.06) 0, transparent 45%),
        #f6f7fb;
}

/* Welcome card. */
.mw-chatbot__welcome {
    flex-shrink: 0;
    padding: 14px;
    border-radius: 18px;
    background: #fff;
    box-shadow: 0 8px 24px rgba(31, 35, 64, 0.08);
    animation: mwMsgIn 0.4s ease-out;
}
.mw-chatbot__welcome-hero { display: flex; gap: 10px; align-items: flex-start; margin-bottom: 12px; }
.mw-chatbot__welcome-avatar {
    flex-shrink: 0;
    width: 46px;
    height: 46px;
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #c1263f, #244373);
    box-shadow: 0 6px 16px rgba(185, 35, 60, 0.3);
}
.mw-chatbot__welcome-title {
    margin: 0 0 3px;
    font-size: 16px;
    font-weight: 800;
    background: linear-gradient(90deg, #b9233c, #244373);
    -webkit-background-clip: text;
    background-clip: text;
    color: transparent;
}
.mw-chatbot__welcome-text { margin: 0; font-size: 12.5px; line-height: 1.5; color: #4b5070; }
.mw-chatbot__welcome-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.mw-chatbot__cap {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 2px;
    padding: 10px;
    border: 1px solid #edf0f5;
    border-radius: 14px;
    background: #fafbfd;
    text-align: start;
    cursor: pointer;
    transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
}
.mw-chatbot__cap:hover:not(:disabled) { transform: translateY(-2px); box-shadow: 0 8px 18px rgba(31, 35, 64, 0.1); border-color: transparent; }
.mw-chatbot__cap:disabled { opacity: 0.55; cursor: default; }
.mw-chatbot__cap-icon {
    width: 30px;
    height: 30px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 4px;
    font-size: 16px;
}
.mw-chatbot__cap.is-red .mw-chatbot__cap-icon { background: #fde8ec; }
.mw-chatbot__cap.is-gold .mw-chatbot__cap-icon { background: #fff4d6; }
.mw-chatbot__cap.is-blue .mw-chatbot__cap-icon { background: #e6eefc; }
.mw-chatbot__cap.is-green .mw-chatbot__cap-icon { background: #e3f6ea; }
.mw-chatbot__cap strong { font-size: 12.5px; font-weight: 800; color: #1f2340; }
.mw-chatbot__cap small { font-size: 11px; line-height: 1.35; color: #6b7094; }

/* Message bubbles. */
.mw-chatbot .mw-chatbot__bubble-row { align-items: flex-end; gap: 8px; animation: mwMsgIn 0.3s ease-out; }
.mw-chatbot__msg-avatar {
    flex-shrink: 0;
    width: 28px;
    height: 28px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #c1263f, #244373);
    box-shadow: 0 3px 8px rgba(185, 35, 60, 0.25);
}
.mw-chatbot .mw-chatbot__text { font-size: 13.5px; line-height: 1.55; max-width: 82%; }
.mw-chatbot .mw-chatbot__bubble-row--model .mw-chatbot__text {
    border: 0;
    border-radius: 18px 18px 18px 6px;
    background: #fff;
    color: #2a2d45;
    box-shadow: 0 4px 14px rgba(31, 35, 64, 0.07);
}
.mw-chatbot .mw-chatbot__bubble-row--user .mw-chatbot__text {
    border-radius: 18px 18px 6px 18px;
    background: linear-gradient(135deg, #c1263f 0%, #8a2a59 55%, #244373 100%);
    box-shadow: 0 6px 16px rgba(185, 35, 60, 0.25);
}
.mw-chatbot__text--rich { white-space: normal; }
.mw-chatbot__para { display: block; }
.mw-chatbot__para + .mw-chatbot__para { margin-top: 6px; }
.mw-chatbot__text--rich ul { margin: 6px 0; padding: 0; list-style: none; }
.mw-chatbot__text--rich li { position: relative; padding-inline-start: 16px; margin-bottom: 4px; }
.mw-chatbot__text--rich li::before {
    content: "";
    position: absolute;
    inset-inline-start: 2px;
    top: 0.6em;
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: linear-gradient(135deg, #c1263f, #244373);
}
.mw-chatbot__text--rich strong { color: #1d3561; font-weight: 800; }
.mw-chatbot__money {
    padding: 0 5px;
    border-radius: 6px;
    background: #fde8ec;
    color: #b9233c;
    font-weight: 800;
    white-space: nowrap;
}
.mw-chatbot .mw-chatbot__text--typing span { background: #b9233c; }
.mw-chatbot .mw-chatbot__text--typing span:nth-child(2) { background: #7a2b5e; }
.mw-chatbot .mw-chatbot__text--typing span:nth-child(3) { background: #244373; }
@keyframes mwMsgIn {
    from { opacity: 0; transform: translateY(6px); }
    to { opacity: 1; transform: none; }
}

/* Suggestions: one slim row that scrolls sideways (edges fade), with an arrow while there's more. */
.mw-chatbot__suggest {
    position: relative;
    flex-shrink: 0;
    border-top: 1px solid #eef0f5;
    background: #fff;
}
.mw-chatbot .mw-chatbot__chips {
    flex-wrap: nowrap;
    max-height: none;
    overflow-x: auto;
    overflow-y: hidden;
    gap: 6px;
    padding: 9px 40px 9px 12px;
    border-top: 0;
    -webkit-mask-image: linear-gradient(90deg, transparent 0, #000 12px, #000 calc(100% - 44px), transparent 100%);
    mask-image: linear-gradient(90deg, transparent 0, #000 12px, #000 calc(100% - 44px), transparent 100%);
    scroll-behavior: smooth;
}
.mw-chatbot .mw-chatbot__chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px 6px 10px;
    border: 1px solid #e9ecf3;
    border-radius: 999px;
    background: #f7f8fb;
    color: #2a2d45;
    font-size: 12px;
    font-weight: 600;
    box-shadow: none;
    transition: background 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}
.mw-chatbot .mw-chatbot__chip-icon { flex-shrink: 0; color: #c1263f; }
.mw-chatbot .mw-chatbot__chip:hover:not(:disabled) { background: #fff; border-color: #f0b9c3; color: #b9233c; transform: none; }
.mw-chatbot .mw-chatbot__chip.is-primary { border-color: transparent; background: linear-gradient(90deg, #c1263f 0%, #244373 100%); color: #fff; }
.mw-chatbot .mw-chatbot__chip.is-primary .mw-chatbot__chip-icon { color: #ffd36e; }
.mw-chatbot__chips-more {
    position: absolute;
    top: 50%;
    right: 8px;
    width: 26px;
    height: 26px;
    border: 1px solid #e9ecf3;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #fff;
    color: #244373;
    box-shadow: 0 3px 10px rgba(31, 35, 64, 0.12);
    transform: translateY(-50%);
    cursor: pointer;
}
.mw-chatbot__chips-more:hover { color: #b9233c; border-color: #f0b9c3; }
.mw-chatbot__panel--dark .mw-chatbot__suggest { background: #1c1f26; border-top-color: #2f333c; }
.mw-chatbot__panel--dark .mw-chatbot__chips-more { background: #262a33; border-color: #3a3f48; color: #c9d4ea; }

/* Input row. */
.mw-chatbot .mw-chatbot__input-row { gap: 6px; padding: 10px 12px 12px; }
.mw-chatbot .mw-chatbot__input-row input {
    border: 1.5px solid #e6e9f0;
    background: #f8f9fc;
    transition: border-color 0.15s ease, box-shadow 0.15s ease, background 0.15s ease;
}
.mw-chatbot .mw-chatbot__input-row input:focus {
    outline: none;
    border-color: #c1263f;
    background: #fff;
    box-shadow: 0 0 0 4px rgba(185, 35, 60, 0.1);
}
.mw-chatbot .mw-chatbot__send {
    background: linear-gradient(135deg, #c1263f, #244373);
    box-shadow: 0 6px 14px rgba(185, 35, 60, 0.3);
}
.mw-chatbot .mw-chatbot__send:disabled { opacity: 0.45; box-shadow: none; }

.mw-chatbot-example-enter-active, .mw-chatbot-example-leave-active { transition: opacity 0.25s ease, transform 0.25s ease; }
.mw-chatbot-example-enter-from { opacity: 0; transform: translateY(6px); }
.mw-chatbot-example-leave-to { opacity: 0; transform: translateY(-6px); }

/* Dark mode for the new parts. */
.mw-chatbot__panel--dark .mw-chatbot__messages { background: #171a21; }
.mw-chatbot__panel--dark .mw-chatbot__welcome,
.mw-chatbot__panel--dark .mw-chatbot__bubble-row--model .mw-chatbot__text { background: #232733; color: #e8eaed; box-shadow: none; }
.mw-chatbot__panel--dark .mw-chatbot__welcome-text,
.mw-chatbot__panel--dark .mw-chatbot__cap small { color: #a3a9b6; }
.mw-chatbot__panel--dark .mw-chatbot__cap { background: #1c1f26; border-color: #2f333c; }
.mw-chatbot__panel--dark .mw-chatbot__cap strong,
.mw-chatbot__panel--dark .mw-chatbot__text--rich strong { color: #e8eaed; }
.mw-chatbot__panel--dark .mw-chatbot__chip:not(.is-primary) { background: #262a33; border-color: #3a3f48; color: #c9d4ea; box-shadow: none; }
.mw-chatbot__panel--dark .mw-chatbot__input-row input { background: #262a33; }

@media (prefers-reduced-motion: reduce) {
    .mw-chatbot__welcome, .mw-chatbot .mw-chatbot__bubble-row, .mw-chatbot__header-dot { animation: none; }
    .mw-chatbot-example-enter-active, .mw-chatbot-example-leave-active { transition: none; }
}

.mw-chatbot__welcome-hint {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: 0 0 10px;
    padding: 7px 10px;
    border-radius: 10px;
    background: linear-gradient(90deg, rgba(193, 38, 63, 0.08), rgba(36, 67, 115, 0.08));
    font-size: 12px;
    font-weight: 700;
    color: #7a2b5e;
}
.mw-chatbot__welcome-hint span { color: #c1263f; }
.mw-chatbot__panel--dark .mw-chatbot__welcome-hint { color: #f0b9c3; }
@media (max-width: 767px) {
    /* Messages: use the width — narrower padding, wider bubbles, a smaller bot avatar. */
    .mw-chatbot .mw-chatbot__messages { padding-left: 10px; padding-right: 10px; }
    .mw-chatbot .mw-chatbot__bubble-row { gap: 6px; }
    .mw-chatbot .mw-chatbot__msg-avatar { width: 24px; height: 24px; flex: 0 0 24px; }
    .mw-chatbot .mw-chatbot__msg-avatar svg { width: 16px; height: 16px; }
    .mw-chatbot .mw-chatbot__text { max-width: 88%; padding: 9px 12px; }
    .mw-chatbot .mw-chatbot__bubble-row--model .mw-chatbot__text { max-width: calc(100% - 30px); }
}
</style>
