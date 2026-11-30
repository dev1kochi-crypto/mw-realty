<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { detectLanguage } from '../utils/detectLanguage';
import { useChatbot } from '../composables/useChatbot';
import { useRecaptcha } from '../composables/useRecaptcha';
import { useSpeech } from '../composables/useSpeech';
import { useVoiceRecorder } from '../composables/useVoiceRecorder';
import { useStaticText } from '../composables/useStaticText';
import { useCurrency } from '../composables/useCurrency';
import PhoneInput from './PhoneInput.vue';
import { contactError, responseError } from '../composables/useContactValidation';

const {
    messages, loading, isOpen, identified, detailsPrompt, open, startChat, dismissDetails, sendMessage, clearMessages,
    languages, currentLanguage, chooseLanguage,
} = useChatbot();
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
    const { blob, quiet, error } = await recorder.record({ onStart: livePreview });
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
    const { text, error } = await captureSpeech({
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
        <button type="button" class="mw-chatbot__bubble" :class="{ 'is-idle': !isOpen }" :aria-label="isOpen ? t('chat_widget.close_aria') : t('chat_widget.open_aria')" @click="toggle">
            <!-- Animated assistant: floats, blinks, glances around, antenna pulses (all off for reduced motion). -->
            <svg v-if="!isOpen" class="mw-chatbot__bot" width="36" height="36" viewBox="0 0 48 48" fill="none" aria-hidden="true">
                <line x1="24" y1="6.5" x2="24" y2="12" stroke="#fff" stroke-width="2.4" stroke-linecap="round"/>
                <circle class="mw-chatbot__bot-antenna" cx="24" cy="5" r="3.2" fill="#fff"/>
                <rect x="4.5" y="21" width="4" height="9" rx="2" fill="#fff" opacity=".85"/>
                <rect x="39.5" y="21" width="4" height="9" rx="2" fill="#fff" opacity=".85"/>
                <rect x="8.5" y="12" width="31" height="26" rx="10" fill="#fff"/>
                <rect x="12.5" y="16.5" width="23" height="15" rx="7.5" fill="#244373"/>
                <g class="mw-chatbot__bot-eyes">
                    <ellipse class="mw-chatbot__bot-eye" cx="19" cy="23" rx="2.6" ry="3" fill="#7fe3ff"/>
                    <ellipse class="mw-chatbot__bot-eye" cx="29" cy="23" rx="2.6" ry="3" fill="#7fe3ff"/>
                </g>
                <path d="M20.5 27.6c1 .9 2.2 1.3 3.5 1.3s2.5-.4 3.5-1.3" stroke="#7fe3ff" stroke-width="1.8" stroke-linecap="round"/>
                <path d="M17 38v4.5l5-4.5" fill="#fff"/>
            </svg>
            <span v-if="!isOpen" class="mw-chatbot__online" aria-hidden="true"></span>
            <svg v-else width="22" height="22" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M6 6l12 12M18 6 6 18" stroke="#fff" stroke-width="2" stroke-linecap="round"/>
            </svg>
        </button>

        <div v-if="isOpen" class="mw-chatbot__panel" :class="{ 'mw-chatbot__panel--dark': theme === 'dark' }" role="dialog" :aria-label="t('chat_widget.dialog_aria')">
            <div class="mw-chatbot__header">
                <span class="mw-chatbot__header-avatar">{{ botName.charAt(0) }}</span>
                <div>
                    <p class="mw-chatbot__header-name">{{ botName }}</p>
                    <p class="mw-chatbot__header-sub">{{ t('chat_widget.header_sub') }}</p>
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
                    <div class="mw-chatbot__bubble-row" :class="`mw-chatbot__bubble-row--${m.role}`">
                        <p class="mw-chatbot__text" dir="auto">{{ m.text }}</p>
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
                                    <router-link v-if="p.slug" :to="`/property-details/${p.slug}`" class="mw-chatbot__card-btn mw-chatbot__card-btn--ghost" @click="isOpen = false">{{ t('chat_widget.card.details') }}</router-link>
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
                </template>

                <div v-if="loading || identified === null" class="mw-chatbot__bubble-row mw-chatbot__bubble-row--model">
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

            <form v-if="!voiceMode" class="mw-chatbot__input-row" novalidate @submit.prevent="submit">
                <button type="button" class="mw-chatbot__icon-btn mw-chatbot__icon-btn--muted" :class="{ 'is-active': showFilters }" :aria-label="t('chat_widget.input.filters_aria')" :disabled="detailsPrompt" @click="toggleFilters">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </button>
                <button v-if="hearingSupported" type="button" class="mw-chatbot__icon-btn mw-chatbot__icon-btn--muted" :class="{ 'is-listening': micActive }" :aria-label="t('chat_widget.input.voice_aria')" :disabled="detailsPrompt" @click="toggleMic">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3" stroke="currentColor" stroke-width="1.6"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
                </button>
                <button v-if="voiceChatSupported" type="button" class="mw-chatbot__icon-btn mw-chatbot__icon-btn--muted" :aria-label="t('chat_widget.voice_chat.start_aria', 'Start voice chat')" :title="t('chat_widget.voice_chat.start_aria', 'Start voice chat')" :disabled="detailsPrompt || loading" @click="startVoiceChat">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 10v4M8 7v10M12 4v16M16 7v10M20 10v4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </button>
                <input v-model="draft" type="text" dir="auto" :lang="currentLanguage?.code" :placeholder="detailsPrompt ? t('chat_widget.input.details_placeholder') : (micActive ? t('chat_widget.input.listening_placeholder') : (currentLanguage?.strings?.placeholder || t('chat_widget.input.ask_placeholder')))" :disabled="loading || detailsPrompt">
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
</style>
