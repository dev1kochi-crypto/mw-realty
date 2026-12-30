<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import router from '../router';
import { useChatbot } from '../composables/useChatbot';
import { useGuide } from '../composables/useGuide';
import { useStaticText } from '../composables/useStaticText';
import { useSpeech } from '../composables/useSpeech';
import { useVoiceRecorder } from '../composables/useVoiceRecorder';

// The assistant right where the visitor is looking: when the mouse rests on a part of the page the
// assistant knows (any v-ai-guide target — the search box, filters, a calculator, the menu …) a small
// "Need help here? Ask AI" bubble appears at the mouse. Clicking it opens a mini chat on that spot; the
// question goes to the same assistant as the chat widget, with that part of the page as its focus, so
// "2 bed 2 bath in Marina" fills in the filters and opens the results straight away.
// Computers only (a mouse that can rest) — phones keep the chat launcher and the guide.

const { messages, loading, isOpen, detailsPrompt, open, sendMessage, trackAssist, currentLanguage } = useChatbot();
const { active: guideActive, welcomeShown, afterPageSettles } = useGuide();
const { t } = useStaticText();
const botName = window.MW_CHATBOT_NAME || 'Noor';

const DWELL_MS = 800;       // the mouse rests this long on a part → the bubble
const JITTER_PX = 14;       // small hand movements still count as resting
const LEAVE_MS = 700;       // grace to move from the part onto the bubble
const COOLDOWN_MS = 1500;   // after a bubble goes away, a short pause before the next one
const PANEL_W = 340;
// Parts closed with × — not offered again until they move to another page (or reload).

const enabled = ref(false);
const bubble = ref(null);   // { x, y, key, label, el }
const panel = ref(null);    // { x, y, key, label, searchy }
const panelEl = ref(null);
const inputEl = ref(null);
const question = ref('');
const exchange = ref(null); // { question, reply, properties, applied, pending }

let dwellTimer = null;
let leaveTimer = null;
let quietUntil = 0;
let hovered = null;         // the target under the mouse
let last = { x: 0, y: 0 };
let dwellFrom = null;       // where the mouse started resting
let lastKeyAt = 0;          // typing right now → no bubble
let lastShown = null;       // { el, hiddenAt } — the same part offers help again a moment after its bubble went
const RESHOW_MS = 2500;
const closedThisPage = new Set();

function doneKeys() { return [...closedThisPage]; }
function markDone(key) { closedThisPage.add(key); }

/**
 * The part of the page under the mouse: a v-ai-guide target, or a property page's section (its tab —
 * "Location & Nearby", "Mortgage & Investment" … — names it). Gets data-ai-guide/label on first use.
 */
function targetAt(node) {
    if (!node?.closest || node.closest('.mw-spot, .mw-guide, .mw-chatbot')) return null;
    for (let el = node; el && el !== document.body; el = el.parentElement) {
        if (el.dataset?.aiGuide) return el;
        if (el.id) {
            const tab = document.querySelector(`[data-property-tab="${CSS.escape(el.id)}"]`);
            if (tab) {
                el.dataset.aiGuide = `section-${el.id}`.toLowerCase().replace(/[^a-z0-9_-]/g, '-').slice(0, 40);
                el.dataset.aiLabel = tab.textContent.trim();
                return el;
            }
        }
    }
    return null;
}

// A property card (anywhere: home, listings, agent pages …) = the smallest box around one property's
// details link. Checked before the section around it, so the card wins.
const DETAILS_LINK = /\/property-details\/([^/?#]+)\/?(?:[?#].*)?$/;
const slugsIn = (el) => new Set([...el.querySelectorAll('a[href*="/property-details/"]')]
    .map((a) => (a.getAttribute('href') || '').match(DETAILS_LINK)?.[1]).filter(Boolean));
function propertyCardAt(node) {
    if (!node?.closest || node.closest('.mw-spot, .mw-guide, .mw-chatbot, .mw-header')) return null;
    let card = null;
    for (let el = node, depth = 0; el && el !== document.body && depth < 10; el = el.parentElement, depth += 1) {
        const slugs = slugsIn(el);
        if (slugs.size > 1) break;               // gone past the card into the list
        if (slugs.size === 1) card = el;
    }
    if (!card) return null;
    const slug = [...slugsIn(card)][0];
    if (card.dataset.aiProperty !== slug) {
        card.dataset.aiProperty = slug;
        card.dataset.aiGuide = `property-${slug}`.slice(0, 60);
        card.dataset.aiLabel = card.querySelector('h2, h3, h4')?.textContent.trim() || '';
    }
    return card;
}

const isSearchy = (el) => el.matches('form, [role="search"]') || !!el.querySelector('form, [role="search"], input, select');

function onMove(e) {
    last = { x: e.clientX, y: e.clientY };
    if (e.target.closest?.('.mw-spot')) { keepBubble(); return; }
    const el = propertyCardAt(e.target) || targetAt(e.target);

    // A bubble is up: it stays while the mouse is on its part, and goes once the mouse has left it.
    if (bubble.value) {
        if (el === bubble.value.el) keepBubble();
        else if (!leaveTimer) leaveTimer = window.setTimeout(hideBubble, LEAVE_MS);
    }
    // Still resting on the same part (only a small wobble) → let the timer run on.
    if (el && el === hovered && dwellFrom && Math.hypot(e.clientX - dwellFrom.x, e.clientY - dwellFrom.y) < JITTER_PX) return;
    hovered = el;
    window.clearTimeout(dwellTimer);
    dwellFrom = el ? { x: e.clientX, y: e.clientY } : null;
    if (!el) return;
    dwellTimer = window.setTimeout(showBubble, DWELL_MS);
}

function showBubble() {
    const el = hovered;
    if (!el || !el.isConnected) return;
    if (bubble.value?.el === el) return;
    // Right after another bubble, or while they type: try again in a moment (the mouse may not move again).
    const wait = Math.max(quietUntil - Date.now(), lastKeyAt + 2000 - Date.now());
    if (wait > 0) { dwellTimer = window.setTimeout(showBubble, wait + 50); return; }
    if (!enabled.value || panel.value || guideActive.value || welcomeShown.value) return;
    const key = el.dataset.aiGuide;
    if (doneKeys().includes(key)) return;
    if (lastShown?.el === el && (!lastShown.hiddenAt || Date.now() - lastShown.hiddenAt < RESHOW_MS)) {
        // Same part, bubble only just gone: offer again once the pause is over (if the mouse still rests there).
        if (lastShown.hiddenAt) dwellTimer = window.setTimeout(showBubble, RESHOW_MS - (Date.now() - lastShown.hiddenAt) + 50);
        return;
    }
    // Only when the mouse is still over that part.
    const under = document.elementFromPoint(last.x, last.y);
    if ((propertyCardAt(under) || targetAt(under)) !== el) return;
    keepBubble();
    lastShown = { el, hiddenAt: 0 };
    bubble.value = { x: last.x, y: last.y, key, label: el.dataset.aiLabel || '', el, searchy: !el.dataset.aiProperty && isSearchy(el), property: el.dataset.aiProperty || null };
}

function keepBubble() {
    window.clearTimeout(leaveTimer);
    leaveTimer = null;
}

function hideBubble() {
    window.clearTimeout(leaveTimer);
    leaveTimer = null;
    if (bubble.value && lastShown?.el === bubble.value.el) lastShown.hiddenAt = Date.now();
    bubble.value = null;
}

function muteBubble() {
    if (bubble.value) markDone(bubble.value.key);
    hideBubble();
}

const bubbleStyle = computed(() => {
    const b = bubble.value;
    if (!b) return null;
    const W = 300;
    const H = 64;
    const flipX = b.x + 10 + W > window.innerWidth - 8;
    const flipY = b.y + 16 + H > window.innerHeight - 8;
    return {
        style: { left: `${Math.max(8, flipX ? b.x - W - 4 : b.x + 10)}px`, top: `${Math.max(8, flipY ? b.y - H - 12 : b.y + 16)}px` },
        tail: `${flipY ? 'is-below' : 'is-above'} ${flipX ? 'is-right' : 'is-left'}`,
    };
});

// --- The mini chat, opened on that spot.
async function openPanel() {
    const b = bubble.value;
    if (!b) return;
    if (b.property) return checkProperty(b);
    panel.value = { x: b.x, y: b.y, key: b.key, label: b.label, searchy: b.searchy };
    hideBubble();
    exchange.value = null;
    question.value = '';
    trackAssist('spot_opened', { title: b.key });
    await nextTick();
    inputEl.value?.focus();
}

const panelH = ref(220);
const panelStyle = computed(() => {
    const p = panel.value;
    if (!p) return null;
    const w = Math.min(PANEL_W, window.innerWidth - 24);
    const left = Math.min(Math.max(12, p.x - 24), window.innerWidth - w - 12);
    const below = p.y + 16;
    const top = below + panelH.value + 12 > window.innerHeight ? Math.max(12, p.y - panelH.value - 16) : below;
    return { left: `${left}px`, top: `${top}px`, width: `${w}px` };
});
let panelObserver = null;
watch(panelEl, (el) => {
    panelObserver?.disconnect();
    if (!el || !('ResizeObserver' in window)) return;
    panelObserver = new ResizeObserver(() => { panelH.value = el.offsetHeight || 220; });
    panelObserver.observe(el);
});

/**
 * "Is this property worth buying?" from a card: opens the property's page, then asks there — the
 * assistant answers from that listing's facts and its price-vs-market estimate (property page context).
 */
function checkProperty(b) {
    hideBubble();
    trackAssist('spot_opened', { title: `property:${b.property}` });
    const ask = () => {
        panel.value = { x: window.innerWidth - 380, y: 110, key: 'property-worth', label: t('assistant_spot.worth_label', 'Is this property a good buy?'), searchy: false };
        exchange.value = null;
        question.value = t('assistant_spot.worth_question', 'Is this property worth buying? What makes it a good deal, and what should I check?');
        nextTick(askQuestion);
    };
    const path = `/property-details/${b.property}`;
    if (router.currentRoute.value.path === path) { ask(); return; }
    router.push(path).then(() => afterPageSettles(ask));
}

/** Closed with its × or Escape. By keyboard the focus goes to the chat's Ask button (the bubble that opened it is gone); by mouse it stays put. */
function dismissPanel() {
    const el = document.activeElement;
    const byKeyboard = panelEl.value?.contains(el) && el.matches(':focus-visible');
    closePanel();
    if (byKeyboard) document.querySelector('.noor__dock-btn--ask')?.focus({ preventScroll: true });
}

function closePanel() {
    stopVoice();
    panel.value = null;
    exchange.value = null;
    quietUntil = Date.now() + COOLDOWN_MS;
}

// --- Voice: tap the mic, speak — the words appear in the box as they talk, and the question goes out
// by itself when they stop. An answer to a spoken question is read aloud. Same hearing as the chat
// widget: the recording is written down on the server, with the browser's live recognition alongside.
const { recognitionSupported, synthesisSupported, startListening, stopListening, abortListening, speak, cancelSpeech } = useSpeech();
const recorder = useVoiceRecorder();
const voiceSupported = recorder.supported || recognitionSupported;
const listening = ref(false);
const transcribing = ref(false);
const voiceError = ref('');
let spoken = false;
let voiceTurn = 0; // goes up on every start and stopVoice(), so a question said before closing is never sent

async function hear() {
    const locale = currentLanguage.value?.speech;
    if (!recorder.supported) {
        return new Promise((resolve) => {
            let heard = '';
            startListening((final) => { heard = final; question.value = final; }, locale, {
                onInterim: (words) => { question.value = words; },
                onEnd: ({ error }) => resolve({ text: heard, error: heard ? null : error }),
            });
        });
    }
    let preview = '';
    const live = () => {
        if (!recognitionSupported) return;
        startListening((final) => { recorder.heard(); preview = `${preview} ${final}`.trim(); question.value = preview; }, locale, {
            onInterim: (words) => { recorder.heard(); question.value = `${preview} ${words}`.trim(); },
            continuous: true,
        });
    };
    const { blob, error, cancelled } = await recorder.record({ onStart: live });
    if (cancelled) return { text: '', error: null, cancelled }; // the live words may already be the next turn's
    abortListening();
    if (error) return { text: preview, error: preview ? null : error };
    if (!blob) return { text: preview, error: null };
    transcribing.value = true;
    let text = '';
    try { text = await recorder.transcribe(blob, currentLanguage.value?.code || locale); } catch { /* live text instead */ }
    transcribing.value = false;
    return { text: text || preview, error: null };
}

async function toggleMic() {
    if (listening.value) { recorder.stop(); stopListening(); return; }
    cancelSpeech();
    voiceError.value = '';
    listening.value = true;
    question.value = '';
    const mine = ++voiceTurn;
    const { text, error, cancelled } = await hear();
    if (mine !== voiceTurn) return;
    listening.value = false;
    if (cancelled || !panel.value) return;
    if (text) {
        question.value = text;
        spoken = true;
        ask();
    } else {
        voiceError.value = error === 'not-allowed'
            ? t('chat_widget.voice_chat.mic_blocked', 'Microphone access is blocked — allow it in your browser to use voice chat.')
            : t('chat_widget.voice_chat.not_understood', 'Sorry, I couldn\'t catch that — tap the mic and try again.');
    }
}

function stopVoice() {
    voiceTurn++;
    if (listening.value) { recorder.abort(); abortListening(); listening.value = false; }
    cancelSpeech();
}

/** Their question goes to the assistant with this part of the page as its focus. */
const askQuestion = () => ask();
async function ask() {
    const text = question.value.trim();
    const p = panel.value;
    if (!text || !p || loading.value) return;
    question.value = '';
    voiceError.value = '';
    exchange.value = { question: text, reply: '', properties: [], applied: false, pending: true };

    // Same conversation as the chat widget — the answer shows here, and the chat has it too.
    const before = messages.value.length;
    await sendMessage(text, { focus: { key: p.key, label: p.label } });

    if (detailsPrompt.value) {
        // Their free question is used up — the details form lives in the chat widget.
        closePanel();
        open();
        return;
    }
    const reply = messages.value.slice(before).reverse().find((m) => m.role === 'model');
    if (!panel.value || !exchange.value) return;
    if (spoken && reply?.text && synthesisSupported) speak(plain(reply.text), currentLanguage.value?.speech);
    spoken = false;
    exchange.value = {
        question: text,
        reply: plain(reply?.text || ''),
        properties: reply?.properties || [],
        applied: !!reply?.applied,
        pending: false,
    };
}

/** The reply as plain text (the chat's markdown bold / links / bullets reduced to words). */
function plain(text) {
    return String(text)
        .replace(/\*\*(.+?)\*\*/g, '$1')
        .replace(/\[([^\]]+)\]\([^)]+\)/g, '$1')
        .replace(/^\s*[-*]\s+/gm, '• ')
        .trim();
}

function continueInChat() {
    closePanel();
    open();
}

// --- Closing: Escape, a click elsewhere, scrolling (bubble only), another page.
function onKey(e) {
    if (!e.target.closest?.('.mw-spot')) lastKeyAt = Date.now();
    if (e.key !== 'Escape') return;
    if (panel.value) dismissPanel();
    else hideBubble();
}
function onDown(e) {
    if (e.target.closest?.('.mw-spot')) return;
    if (panel.value && !loading.value) closePanel();
    if (bubble.value) hideBubble();
}
function onScroll() {
    if (bubble.value) hideBubble();
}
const stopOnNavigate = router.afterEach((to, from) => {
    if (to.path === from.path) return;
    lastShown = null;
    closedThisPage.clear();
    hideBubble();
    // Another page (e.g. the results a search from here opened): the mini chat closes. The
    // conversation is kept in the chat widget's history — open it there any time.
    if (panel.value) closePanel();
});
// A tour taking over (or the chat opened from the mini chat) → the spot steps aside.
watch([isOpen, guideActive], ([o, g]) => {
    if (g || (o && panel.value)) {
        hideBubble();
        if (panel.value && !exchange.value?.pending) closePanel();
    }
});

let media = null;
const onMedia = () => { enabled.value = !!media?.matches; if (!enabled.value) { hideBubble(); closePanel(); } };

onMounted(() => {
    media = window.matchMedia('(any-hover: hover)');
    onMedia();
    media.addEventListener?.('change', onMedia);
    document.addEventListener('mousemove', onMove, { passive: true });
    document.addEventListener('mousedown', onDown);
    document.addEventListener('keydown', onKey);
    window.addEventListener('scroll', onScroll, { passive: true });
});
onBeforeUnmount(() => {
    stopVoice();
    media?.removeEventListener?.('change', onMedia);
    document.removeEventListener('mousemove', onMove);
    document.removeEventListener('mousedown', onDown);
    document.removeEventListener('keydown', onKey);
    window.removeEventListener('scroll', onScroll);
    window.clearTimeout(dwellTimer);
    window.clearTimeout(leaveTimer);
    panelObserver?.disconnect();
    stopOnNavigate();
});
</script>

<template>
    <div class="mw-spot">
        <!-- The assistant offers help at the mouse, on the part it rests on. -->
        <transition name="mw-spot-pop">
            <div v-if="bubble" class="mw-spot__bubble" :class="bubbleStyle.tail" :style="bubbleStyle.style" @mouseenter="keepBubble">
                <button type="button" class="mw-spot__ask" @click="openPanel">
                    <span class="mw-spot__bot" aria-hidden="true">
                        <svg viewBox="0 0 48 48" width="24" height="24" fill="none"><line x1="24" y1="6.5" x2="24" y2="12" stroke="#fff" stroke-width="2.4" stroke-linecap="round"/><circle cx="24" cy="5" r="3.2" fill="#fff"/><rect x="8.5" y="12" width="31" height="26" rx="10" fill="#fff"/><rect x="12.5" y="16.5" width="23" height="15" rx="7.5" fill="#244373"/><ellipse class="mw-spot__eye" cx="19" cy="23" rx="2.6" ry="3" fill="#7fe3ff"/><ellipse class="mw-spot__eye" cx="29" cy="23" rx="2.6" ry="3" fill="#7fe3ff"/><path d="M20.5 27.6c1 .9 2.2 1.3 3.5 1.3s2.5-.4 3.5-1.3" stroke="#7fe3ff" stroke-width="1.8" stroke-linecap="round"/></svg>
                    </span>
                    <span class="mw-spot__copy">
                        <span class="mw-spot__kicker">
                            <svg viewBox="0 0 24 24" width="11" height="11" aria-hidden="true"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3z" fill="#ffd36e"/></svg>
                            {{ t('assistant_spot.kicker', '{name} · AI assistant').replace('{name}', botName) }}
                        </span>
                        <span class="mw-spot__line">{{ bubble.property ? t('assistant_spot.prompt_property', 'Good buy? Let me check it!') : bubble.searchy ? t('assistant_spot.prompt_search', 'Tell me, I’ll find it fast!') : t('assistant_spot.prompt', 'Curious? Ask me anything!') }}</span>
                    </span>
                    <span class="mw-spot__go" aria-hidden="true">→</span>
                </button>
                <button type="button" class="mw-spot__mute" :title="t('assistant_spot.dismiss', 'Hide for now')" :aria-label="t('assistant_spot.dismiss', 'Hide for now')" @click="muteBubble">&times;</button>
            </div>
        </transition>

        <!-- The mini chat on that spot. -->
        <transition name="mw-spot-pop">
            <div v-if="panel" ref="panelEl" class="mw-spot__panel" :style="panelStyle" role="dialog" :aria-label="t('assistant_spot.title', 'Ask {name} about this').replace('{name}', botName)">
                <div class="mw-spot__head">
                    <span class="mw-spot__bot mw-spot__bot--sm" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3z" fill="#fff"/></svg>
                    </span>
                    <p class="mw-spot__title">{{ t('assistant_spot.title', 'Ask {name} about this').replace('{name}', botName) }}</p>
                    <button type="button" class="mw-spot__close" :aria-label="t('assistant_spot.close', 'Close')" @click="dismissPanel">&times;</button>
                </div>
                <p v-if="panel.label && !exchange" class="mw-spot__hint" dir="auto">{{ panel.label }}</p>

                <div v-if="exchange" class="mw-spot__thread" aria-live="polite">
                    <p class="mw-spot__msg mw-spot__msg--me" dir="auto">{{ exchange.question }}</p>
                    <p v-if="exchange.pending" class="mw-spot__msg mw-spot__msg--ai mw-spot__typing" role="status" :aria-label="t('assistant_spot.thinking', 'Thinking…')"><i></i><i></i><i></i></p>
                    <template v-else>
                        <p class="mw-spot__msg mw-spot__msg--ai" dir="auto">{{ exchange.reply }}</p>
                        <p v-if="exchange.applied" class="mw-spot__applied">✓ {{ t('assistant_spot.applied', 'Filters applied — showing your results.') }}</p>
                    </template>
                </div>

                <form class="mw-spot__form" @submit.prevent="ask">
                    <input ref="inputEl" v-model="question" type="text" class="mw-spot__input" dir="auto" maxlength="500"
                           :placeholder="panel.searchy ? t('assistant_spot.placeholder_search', 'e.g. 2 bed, 2 bath in Dubai Marina under 2M') : t('assistant_spot.placeholder', 'Type what you need…')">
                    <button v-if="voiceSupported" type="button" class="mw-spot__mic" :class="{ 'is-on': listening }" :disabled="loading || transcribing"
                            :aria-label="listening ? t('assistant_spot.mic_stop', 'Stop listening') : t('assistant_spot.mic', 'Speak your question')"
                            :title="listening ? t('assistant_spot.mic_stop', 'Stop listening') : t('assistant_spot.mic', 'Speak your question')" @click="toggleMic">
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3" fill="currentColor"/><path d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                    </button>
                    <button type="submit" class="mw-spot__send" :disabled="!question.trim() || loading" :aria-label="t('assistant_spot.send', 'Send')">
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true"><path d="M4 12l16-8-6 16-2.5-6.5L4 12z" fill="currentColor"/></svg>
                    </button>
                </form>
                <p v-if="listening || transcribing || voiceError" class="mw-spot__voice" :class="{ 'is-error': voiceError && !listening }" role="status">
                    <span v-if="listening" class="mw-spot__wave" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
                    {{ listening ? t('assistant_spot.listening', 'Listening… speak now, I’ll send it when you stop') : transcribing ? t('assistant_spot.transcribing', 'Writing down what you said…') : voiceError }}
                </p>
                <button v-if="exchange && !exchange.pending" type="button" class="mw-spot__more" @click="continueInChat">
                    {{ t('assistant_spot.continue', 'Continue in chat') }} →
                </button>
            </div>
        </transition>
    </div>
</template>

<style>
.mw-spot { font-family: "Plus Jakarta Sans", sans-serif; }

.mw-spot__bubble {
    position: fixed;
    z-index: 3985;
    width: 300px;
    display: flex;
    align-items: center;
    gap: 4px;
    padding: 8px 8px 8px 8px;
    border-radius: 16px;
    background: linear-gradient(135deg, #c1263f 0%, #6a2d5c 50%, #244373 100%);
    box-shadow: 0 14px 34px rgba(16, 22, 44, 0.35), 0 0 0 1px rgba(255, 255, 255, 0.12) inset;
    color: #fff;
}
/* Little tail pointing at the mouse. */
.mw-spot__bubble::before {
    content: "";
    position: absolute;
    width: 12px;
    height: 12px;
    background: inherit;
    transform: rotate(45deg);
    border-radius: 2px;
}
.mw-spot__bubble.is-above::before { top: -5px; }
.mw-spot__bubble.is-below::before { bottom: -5px; background: #6a2d5c; }
.mw-spot__bubble.is-left::before { left: 14px; }
.mw-spot__bubble.is-right::before { right: 14px; }
.mw-spot__bubble.is-above.is-left::before { background: #c1263f; }
.mw-spot__bubble.is-above.is-right::before { background: #244373; }
.mw-spot__ask {
    position: relative;
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 0;
    border: 0;
    background: none;
    color: #fff;
    text-align: start;
    cursor: pointer;
}
.mw-spot__bot {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    background: rgba(255, 255, 255, 0.16);
    box-shadow: 0 0 0 2px rgba(255, 255, 255, 0.35), 0 0 16px rgba(127, 227, 255, 0.45);
    animation: mwSpotBob 2s ease-in-out infinite;
}
.mw-spot__bot--sm { width: 26px; height: 26px; animation: none; background: linear-gradient(135deg, #b9233c 0%, #244373 100%); box-shadow: none; }
.mw-spot__eye { transform-box: fill-box; transform-origin: center; animation: mwBotBlink 4.5s infinite; }
@keyframes mwSpotBob {
    0%, 100% { transform: translateY(0) rotate(0); }
    50% { transform: translateY(-2px) rotate(-5deg); }
}
.mw-spot__copy { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
.mw-spot__kicker {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font: 700 10.5px "Plus Jakarta Sans", sans-serif;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    color: rgba(255, 255, 255, 0.75);
}
.mw-spot__line { display: block; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font: 600 13.5px/1.3 "Plus Jakarta Sans", sans-serif; color: #fff; }
.mw-spot__go {
    margin-inline-start: auto;
    width: 26px;
    height: 26px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    background: #fff;
    color: #c1263f;
    font-weight: 800;
    transition: transform 0.2s ease;
}
.mw-spot__ask:hover .mw-spot__go { transform: translateX(2px); }
.mw-spot__mute {
    align-self: flex-start;
    width: 20px;
    height: 20px;
    flex-shrink: 0;
    border: 0;
    border-radius: 50%;
    background: rgba(255, 255, 255, 0.15);
    color: #fff;
    font-size: 14px;
    line-height: 1;
    cursor: pointer;
}
.mw-spot__mute:hover { background: rgba(255, 255, 255, 0.3); }

.mw-spot__panel {
    position: fixed;
    z-index: 3986;
    padding: 12px;
    border-radius: 16px;
    padding-top: 15px;
    background: linear-gradient(90deg, #b9233c, #244373) top / 100% 3px no-repeat, #fff;
    box-shadow: 0 18px 48px rgba(16, 22, 44, 0.32);
}
.mw-spot__head { display: flex; align-items: center; gap: 8px; }
.mw-spot__title { flex: 1; margin: 0; font-size: 14px; font-weight: 700; color: #141415; }
.mw-spot__close {
    border: 0;
    background: none;
    font-size: 20px;
    line-height: 1;
    color: #6b7280;
    cursor: pointer;
}
.mw-spot__hint { margin: 8px 0 0; font-size: 12.5px; line-height: 1.45; color: #5b6170; }
.mw-spot__thread {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin-top: 10px;
    max-height: 220px;
    overflow-y: auto;
}
.mw-spot__msg {
    margin: 0;
    padding: 8px 11px;
    border-radius: 12px;
    font-size: 13px;
    line-height: 1.5;
    white-space: pre-line;
    max-width: 92%;
}
.mw-spot__msg--me { align-self: flex-end; background: linear-gradient(135deg, #b9233c, #244373); color: #fff; border-bottom-right-radius: 4px; }
.mw-spot__msg--ai { align-self: flex-start; background: #f1f3f7; color: #141415; border-bottom-left-radius: 4px; }
.mw-spot__typing { display: inline-flex; gap: 4px; }
.mw-spot__typing i { width: 6px; height: 6px; border-radius: 50%; background: #8a91a2; animation: mwSpotDot 1s infinite ease-in-out; }
.mw-spot__typing i:nth-child(2) { animation-delay: 0.15s; }
.mw-spot__typing i:nth-child(3) { animation-delay: 0.3s; }
@keyframes mwSpotDot { 0%, 80%, 100% { opacity: 0.3; transform: translateY(0); } 40% { opacity: 1; transform: translateY(-3px); } }
.mw-spot__applied { margin: 2px 0 0; font-size: 12px; font-weight: 600; color: #1f8a4c; }
.mw-spot__form { display: flex; gap: 6px; margin-top: 10px; }
.mw-spot__input {
    flex: 1;
    min-width: 0;
    height: 38px;
    padding: 0 12px;
    border: 1px solid #dfe3ea;
    border-radius: 10px;
    font: 400 13px "Plus Jakarta Sans", sans-serif;
    color: #141415;
    outline: none;
}
.mw-spot__input:focus { border-color: #244373; box-shadow: 0 0 0 3px rgba(36, 67, 115, 0.12); }
.mw-spot__send {
    width: 38px;
    height: 38px;
    border: 0;
    border-radius: 10px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #b9233c, #244373);
    color: #fff;
    cursor: pointer;
}
.mw-spot__send:disabled { opacity: 0.45; cursor: default; }
.mw-spot__mic {
    width: 38px;
    height: 38px;
    flex-shrink: 0;
    border: 1px solid #dfe3ea;
    border-radius: 10px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: #fff;
    color: #244373;
    cursor: pointer;
    transition: background 0.2s ease, color 0.2s ease;
}
.mw-spot__mic:hover { background: #f1f3f7; }
.mw-spot__mic:disabled { opacity: 0.45; cursor: default; }
.mw-spot__mic.is-on {
    border-color: transparent;
    background: #c1263f;
    color: #fff;
    animation: mwSpotMic 1.2s ease-out infinite;
}
@keyframes mwSpotMic {
    0% { box-shadow: 0 0 0 0 rgba(193, 38, 63, 0.55); }
    100% { box-shadow: 0 0 0 10px rgba(193, 38, 63, 0); }
}
.mw-spot__voice {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 8px 0 0;
    font-size: 12.5px;
    color: #244373;
}
.mw-spot__voice.is-error { color: #c1263f; }
.mw-spot__wave { display: inline-flex; align-items: center; gap: 2px; height: 14px; }
.mw-spot__wave i { width: 3px; height: 100%; border-radius: 2px; background: #c1263f; animation: mwSpotWave 0.9s ease-in-out infinite; }
.mw-spot__wave i:nth-child(2) { animation-delay: 0.15s; }
.mw-spot__wave i:nth-child(3) { animation-delay: 0.3s; }
.mw-spot__wave i:nth-child(4) { animation-delay: 0.45s; }
@keyframes mwSpotWave { 0%, 100% { transform: scaleY(0.3); } 50% { transform: scaleY(1); } }
.mw-spot__more {
    margin-top: 8px;
    padding: 0;
    border: 0;
    background: none;
    color: #244373;
    font: 600 12.5px "Plus Jakarta Sans", sans-serif;
    cursor: pointer;
}
.mw-spot__more:hover { text-decoration: underline; }

.mw-spot-pop-enter-active { transition: opacity 0.2s ease, transform 0.3s cubic-bezier(0.2, 0.9, 0.3, 1.3); }
.mw-spot-pop-leave-active { transition: opacity 0.15s ease, transform 0.15s ease; }
.mw-spot-pop-enter-from, .mw-spot-pop-leave-to { opacity: 0; transform: translateY(6px) scale(0.96); }
@media (prefers-reduced-motion: reduce) {
    .mw-spot__bot, .mw-spot__eye { animation: none; }
}
</style>
