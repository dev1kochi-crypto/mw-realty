<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import router from '../router';
import { useChatbot } from '../composables/useChatbot';
import { useGuide } from '../composables/useGuide';
import { useChatEmbed } from '../composables/useChatEmbed';
import { useStaticText } from '../composables/useStaticText';
import { useCurrency } from '../composables/useCurrency';
import { useRecaptcha } from '../composables/useRecaptcha';
import { useVoiceInput } from '../composables/useVoiceInput';
import { contactError, responseError } from '../composables/useContactValidation';
import PhoneInput from './PhoneInput.vue';

// The Noor assistant on the website: the edge dock (Ask / Talk / Tour on the right edge) and the
// split-screen panel it opens (full height on the right; on wide screens the site moves aside).
// Conversation via useChatbot: search + filters, page guide, property cards, details form, voice.
const {
    messages, loading, isOpen, detailsPrompt, open, startChat, sendMessage, clearMessages,
    languages, currentLanguage, chooseLanguage, showOnListing,
} = useChatbot();
const guide = useGuide();
// The panel can be moved inside a page element (home banner "Ask AI") — see useChatEmbed.
const { embedTarget, unembed } = useChatEmbed();
const embedded = computed(() => !!embedTarget.value && isOpen.value);
const { t } = useStaticText();
const { selectedCurrency } = useCurrency();
const { getRecaptchaToken } = useRecaptcha();
const voice = useVoiceInput(() => currentLanguage.value);
const botName = window.MW_CHATBOT_NAME || 'Noor';

// --- Talking to Noor
const draft = ref('');
const inputEl = ref(null);
const threadEl = ref(null);
const voiceError = ref('');
let spokenTurn = false;

function openChat({ listen = false } = {}) {
    open().then(() => {
        nextTick(() => inputEl.value?.focus());
        if (listen) toggleMic();
    });
}
function close() {
    voice.abort();
    isOpen.value = false;
}
// Closed anywhere → the panel goes back to its usual place next time.
watch(isOpen, (o) => { if (!o) unembed(); });

// Closed by keyboard (Close, Escape, a button in the chat): focus goes back to what opened the chat, or to
// Ask when that is gone — not to the top of the page. Mouse and touch closes move no focus.
const surfaceEl = ref(null);
const byKeyboard = (el) => !!el?.matches(':focus-visible');
let opener = null;
let openedByKeyboard = false;
let returnFocus = false;
let escaping = false;
function rememberOpener() {
    opener = document.activeElement === document.body ? null : document.activeElement;
    openedByKeyboard = byKeyboard(opener);
    returnFocus = false;
}
// The home page opens the chat by itself; "Ask AI" then moves the open chat into the banner.
watch(embedTarget, (target) => { if (target && isOpen.value) rememberOpener(); }, { flush: 'sync' });
// Sync: read before the launcher (on opening) or the panel (on closing) leaves the page.
watch(isOpen, (o) => {
    if (o) { rememberOpener(); return; }
    const el = document.activeElement === document.body ? null : document.activeElement;
    // On phones a sent message can close the panel by itself while the message box has the focus.
    const phoneTyping = !escaping && el === inputEl.value && window.matchMedia('(hover: none)').matches;
    // No focus at all: the launcher they used disappeared when the chat opened (home banner, mini chat).
    returnFocus = el ? !!surfaceEl.value?.contains(el) && byKeyboard(el) && !phoneTyping : openedByKeyboard;
}, { flush: 'sync' });
watch(isOpen, (o) => {
    if (o || !returnFocus) return;
    returnFocus = false;
    opener?.focus({ preventScroll: true });
    // The dock (and its Ask button) is drawn anew on closing; a hidden or removed opener takes no focus.
    if (!opener || document.activeElement !== opener) dockEl.value?.querySelector('.noor__dock-btn--ask')?.focus({ preventScroll: true });
    opener = null;
}, { flush: 'post' });
function send(text = draft.value) {
    const q = String(text || '').trim();
    if (!q || loading.value) return;
    draft.value = '';
    voiceError.value = '';
    sendMessage(q);
}

async function toggleMic() {
    if (voice.listening.value) { voice.stop(); return; }
    voiceError.value = '';
    const { text, error } = await voice.listen({ onPreview: (words) => { draft.value = words; } });
    if (text) {
        spokenTurn = true;
        send(text);
    } else if (error) {
        voiceError.value = error === 'not-allowed'
            ? t('chat_widget.voice_chat.mic_blocked', 'Microphone access is blocked — allow it in your browser to use voice chat.')
            : t('chat_widget.voice_chat.not_understood', 'Sorry, I couldn\'t catch that — tap the mic and try again.');
    }
}
// A spoken question gets a spoken answer.
watch(loading, (busy) => {
    if (busy || !spokenTurn) return;
    spokenTurn = false;
    const last = messages.value[messages.value.length - 1];
    if (last?.role === 'model') voice.say(plain(last.text));
});

const voiceStatus = computed(() => {
    if (voice.listening.value) return t('noor_shell.listening', 'Listening… I’ll send it when you stop');
    if (voice.transcribing.value) return t('noor_shell.transcribing', 'Writing down what you said…');
    return voiceError.value;
});

// The page's quick starts, on the welcome message.
const quick = computed(() => [
    { label: t('noor_shell.quick.find', 'Find a property'), run: () => { draft.value = ''; nextTick(() => inputEl.value?.focus()); } },
    { label: t('noor_shell.quick.tour', 'Show me around'), run: () => { close(); guide.startTour(t('assistant_guide.tour_intro', 'Let me show you around.')); } },
    { label: t('noor_shell.quick.mortgage', 'Mortgage calculator'), run: () => send(t('noor_shell.quick.mortgage_ask', 'Take me to the mortgage calculator')) },
    { label: t('noor_shell.quick.example', '2-bed in Dubai Marina'), run: () => send(t('noor_shell.quick.example_ask', '2 bed apartment in Dubai Marina')) },
]);

// --- What the replies look like
function formatReply(text) {
    const escaped = String(text || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    const inline = (line) => line
        .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
        .replace(/\b(?:AED|USD|EUR|GBP|INR|SAR)\s?\d[\d,.]*(?:\s?(?:M|K|million|thousand))?\b/g, '<span class="noor__money">$&</span>');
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
        if (line) html += `<p>${inline(line)}</p>`;
    }
    return inList ? `${html}</ul>` : html;
}
const plain = (text) => String(text || '').replace(/\*\*(.+?)\*\*/g, '$1').replace(/^\s*[-*•]\s+/gm, '');

const price = (p) => (p.price_value ? `${selectedCurrency.value.code} ${Math.round(p.price_value * selectedCurrency.value.rate).toLocaleString('en-US')}` : p.price);

function seeAll(m) {
    showOnListing(m.listingQuery, { reveal: true });
    if (window.innerWidth < 1100) close();
}
function openProperty(p) {
    router.push(`/property-details/${p.slug}`);
    if (window.innerWidth < 768) close();
}

// The latest search as the visitor's brief.
const BRIEF = {
    bedrooms: (v) => `${v} bed`,
    bathrooms: (v) => `${v} bath`,
    min_price: (v) => `From AED ${Number(v).toLocaleString('en-US')}`,
    max_price: (v) => `Up to AED ${Number(v).toLocaleString('en-US')}`,
    min_sqft: (v) => `${v}+ sq.ft`,
};
const brief = computed(() => {
    const last = [...messages.value].reverse().find((m) => m.listingQuery);
    if (!last) return [];
    return Object.entries(last.listingQuery)
        .filter(([, v]) => v !== '' && v !== null)
        .map(([k, v]) => (BRIEF[k] ? BRIEF[k](v) : String(v).replace(/_/g, ' ')));
});

// --- Details form (after the free question)
const detailsForm = reactive({ name: '', email: '', phone: '', phone_country_code: '+971' });
const detailsBusy = ref(false);
const detailsError = ref(null);
async function submitDetails() {
    if (detailsBusy.value) return;
    const problem = (!detailsForm.name.trim() && t('chat_widget.details_form.name_required'))
        || contactError({ ...detailsForm, emailRequired: true, phoneRequired: true });
    if (problem) { detailsError.value = problem; return; }
    detailsBusy.value = true;
    detailsError.value = null;
    try {
        const recaptcha_token = await getRecaptchaToken('ai_chatbot_start');
        await startChat({ ...detailsForm, recaptcha_token });
    } catch (error) {
        detailsError.value = responseError(error, t('chat_widget.enquiry_form.generic_error'));
    } finally {
        detailsBusy.value = false;
    }
}

// --- Keep the newest message in view
watch([() => messages.value.length, loading, detailsPrompt], () => nextTick(() => {
    const el = threadEl.value;
    if (el) el.scrollTop = el.scrollHeight;
}));

// --- The panel pushes the website aside (wide screens).
// The site header keeps its full width; the panel opens just below it.
function measureHeader() {
    const head = document.querySelector('.mw-header');
    const bottom = head ? Math.max(0, Math.round(head.getBoundingClientRect().bottom)) : 0;
    document.documentElement.style.setProperty('--noor-top', `${bottom}px`);
}
let headerTick = 0;
function onHeaderMove() {
    cancelAnimationFrame(headerTick);
    headerTick = requestAnimationFrame(measureHeader);
}
function syncPush() {
    const pushed = isOpen.value && !embedded.value;
    document.documentElement.classList.toggle('noor-pushed', pushed);
    if (pushed) {
        measureHeader();
        window.addEventListener('scroll', onHeaderMove, { passive: true });
        window.addEventListener('resize', onHeaderMove);
    } else {
        window.removeEventListener('scroll', onHeaderMove);
        window.removeEventListener('resize', onHeaderMove);
    }
}
watch([isOpen, embedded], syncPush);

// --- Header tools: chat language, light / dark, delete the conversation.
const langOpen = ref(false);
const langEl = ref(null);
const langMenuEl = ref(null);
/** Keeps the language menu inside the visible panel (short or narrow screens): less height, and moved in where it would stick out. */
function fitLangMenu() {
    const menu = langMenuEl.value;
    if (!menu) return;
    menu.style.cssText = '';
    const gap = 6;
    const panel = menu.closest('.noor__surface').getBoundingClientRect();
    const box = langEl.value.getBoundingClientRect();
    const bottom = Math.min(panel.bottom, window.innerHeight) - gap;
    let top = box.bottom + 8;
    // Hardly any room under the button: it opens over the header instead, so a few languages always show.
    if (bottom - top < 130) {
        top = Math.max(panel.top + gap, bottom - 130);
        menu.style.top = `${top - box.top}px`;
    }
    if (menu.offsetHeight > bottom - top) menu.style.maxHeight = `${bottom - top}px`;
    const outside = panel.left - (box.right - menu.offsetWidth);
    if (outside > 0) menu.style.right = `${-(outside + gap)}px`;
}
watch(langOpen, (open) => {
    if (open) nextTick(fitLangMenu);
    window[open ? 'addEventListener' : 'removeEventListener']('resize', fitLangMenu);
});
function pickLanguage(code) {
    chooseLanguage(code);
    langOpen.value = false;
}
function onDocClick(e) {
    if (langOpen.value && !langEl.value?.contains(e.target)) langOpen.value = false;
}

// Same saved preference as the old corner chat, so a visitor's choice carries over. Only the panel changes.
const THEME_KEY = 'mw-chatbot-theme';
const theme = ref((() => { try { return localStorage.getItem(THEME_KEY) || 'light'; } catch { return 'light'; } })());
function toggleTheme() {
    theme.value = theme.value === 'dark' ? 'light' : 'dark';
    try { localStorage.setItem(THEME_KEY, theme.value); } catch { /* private mode */ }
}

// Delete asks once (a small bar under the header), then clears the conversation.
const confirmDelete = ref(false);
function deleteChat() {
    voice.abort();
    clearMessages();
    draft.value = '';
    confirmDelete.value = false;
}
watch(isOpen, (o) => { if (!o) { confirmDelete.value = false; langOpen.value = false; } });

// Escape closes the language menu / delete question first, then the panel.
function onKey(e) {
    if (e.key !== 'Escape') return;
    if (langOpen.value) { langOpen.value = false; return; }
    if (confirmDelete.value) { confirmDelete.value = false; return; }
    escaping = true;
    if (isOpen.value) close();
    escaping = false;
}

// --- Walking robot: walks up and down beside the dock, stops at Ask / Talk / Tour, points at each one
// (the button glows) and says what it is for; now and then hides behind the dock and peeks out.
// Hover: it waves; click: opens the chat. It is always there (no way to hide it).
try { sessionStorage.removeItem('mw-noor-walker-off'); localStorage.removeItem('mw-noor-walker-off'); } catch { /* private mode */ }
let looping = false;
const dockEl = ref(null);
const walker = reactive({
    x: 0, y: 0, ms: 0, ready: false, walking: false, talking: false, pointing: false, peeking: false,
    text: '', hover: false, spot: '', at: { key: 'ask', mode: 'in' },
});
const BOT_W = 58;
const BOT_H = 82;
// Drawing order: legs behind the body, arms over it, head on top.
const botParts = ['legL', 'legR', 'body', 'armL', 'armR', 'head'];
const walkerStops = computed(() => [
    { key: 'ask', lines: [
        t('noor_shell.walker.ask1', 'This is Ask. Type anything: homes, prices, areas. Try me!'),
        t('noor_shell.walker.ask2', 'Want a 2-bed in Dubai Marina? Tap Ask and just type it.'),
    ] },
    { key: 'talk', lines: [
        t('noor_shell.walker.talk1', 'Too busy to type? Tap Talk and just speak to me.'),
        t('noor_shell.walker.talk2', 'Talk lets you ask out loud, and I answer back!'),
    ] },
    { key: 'tour', lines: [
        t('noor_shell.walker.tour1', 'New here? Tap Tour and I’ll show you around.'),
        t('noor_shell.walker.tour2', 'One tap on Tour and I walk you through the whole site.'),
    ] },
]);
const peekLines = computed(() => [
    t('noor_shell.walker.peek1', 'Peek-a-boo! I’m {name}.'),
    t('noor_shell.walker.peek2', 'Did you find me? Click me and let’s chat!'),
    t('noor_shell.walker.peek3', 'Shh… I’m hiding. Ask me anything!'),
].map((l) => l.replace('{name}', botName)));
const reduceMotion = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
let walkerAlive = true;
let typing = null;
const sleep = (ms) => new Promise((r) => { window.setTimeout(r, ms); });

function sayLine(text) {
    window.clearInterval(typing);
    if (reduceMotion) { walker.text = text; walker.talking = false; return; }
    let n = 0;
    walker.text = '';
    walker.talking = true;
    typing = window.setInterval(() => {
        n += 1;
        walker.text = text.slice(0, n);
        if (n >= text.length) { window.clearInterval(typing); walker.talking = false; }
    }, 36);
}
// Where the robot stands for a button: 'out' beside it, 'in' fully behind the dock, 'peek' half out.
function spotFor(key, mode = 'out') {
    const dock = dockEl.value;
    if (!dock) return null;
    const d = dock.getBoundingClientRect();
    const btn = dock.querySelector(`.noor__dock-btn--${key}`);
    const b = btn ? btn.getBoundingClientRect() : d;
    const y = Math.round(b.top + b.height / 2 - BOT_H * 0.6);
    const x = mode === 'in' ? Math.round(d.left + 10)
        : mode === 'peek' ? Math.round(d.left - BOT_W * 0.58)
        : Math.round(d.left - BOT_W - 12);
    return { x, y };
}
async function moveTo(key, mode = 'out') {
    const p = spotFor(key, mode);
    if (!p) return;
    const dist = Math.hypot(p.x - walker.x, p.y - walker.y);
    walker.ms = reduceMotion || !walker.ready ? 0 : Math.max(450, Math.round(dist * (mode === 'out' ? 11 : 7)));
    walker.walking = walker.ms > 0 && mode === 'out';
    walker.x = p.x;
    walker.y = p.y;
    walker.at = { key, mode };
    walker.ready = true;
    await sleep(walker.ms);
    walker.walking = false;
}
function onWalkerResize() {
    const p = spotFor(walker.at.key, walker.at.mode);
    if (!p) return;
    walker.ms = 0;
    walker.x = p.x;
    walker.y = p.y;
}
async function walkLoop() {
    if (looping) return;
    looping = true;
    try { await walkRounds(); } finally { looping = false; }
}
async function walkRounds() {
    await sleep(1200);
    let round = 0;
    while (walkerAlive) {
        if (isOpen.value || !dockEl.value) { await sleep(800); continue; }
        const stops = walkerStops.value.filter((st) => dockEl.value?.querySelector(`.noor__dock-btn--${st.key}`));
        if (!walker.ready) {                       // first appearance: peeks out from behind Ask
            await moveTo(stops[0].key, 'in');
            await sleep(500);
            await moveTo(stops[0].key, 'peek');
            walker.peeking = true;
            if (!walker.hover) sayLine(peekLines.value[0]);
            await sleep(3200);
            walker.peeking = false;
        }
        for (const st of stops) {
            if (!walkerAlive || isOpen.value) break;
            walker.text = '';
            await moveTo(st.key, 'out');
            walker.pointing = true;
            walker.spot = st.key;
            if (!walker.hover) sayLine(st.lines[round % st.lines.length]);
            await sleep(4600);
            walker.pointing = false;
            walker.spot = '';
        }
        if (!walkerAlive || isOpen.value || !stops.length) continue;
        // Hide behind a button, then peek out.
        const hideAt = stops[Math.floor(Math.random() * stops.length)].key;
        walker.text = '';
        await moveTo(hideAt, 'in');
        await sleep(1800);
        await moveTo(hideAt, 'peek');
        walker.peeking = true;
        if (!walker.hover) sayLine(peekLines.value[(round % (peekLines.value.length - 1)) + 1]);
        await sleep(3800);
        walker.peeking = false;
        round += 1;
    }
}
function walkerEnter() {
    walker.hover = true;
    sayLine(t('noor_shell.walker.staring', 'Why are you staring at me? Click me and let’s chat!'));
}
function walkerLeave() { walker.hover = false; }
onMounted(() => {
    walkLoop();
    window.addEventListener('resize', onWalkerResize);
    document.addEventListener('keydown', onKey);
    document.addEventListener('click', onDocClick);
    syncPush();
});
onBeforeUnmount(() => {
    walkerAlive = false;
    window.removeEventListener('resize', onWalkerResize);
    window.removeEventListener('resize', fitLangMenu);
    window.clearInterval(typing);
    document.removeEventListener('keydown', onKey);
    document.removeEventListener('click', onDocClick);
    document.documentElement.classList.remove('noor-pushed');
    window.removeEventListener('scroll', onHeaderMove);
    window.removeEventListener('resize', onHeaderMove);
    voice.abort();
});
</script>

<template>
    <div class="noor noor--dock noor--concierge" :class="{ 'is-open': isOpen }">
        <!-- Edge dock: Ask / Talk / Tour on the right edge. Ask and Talk open the split-screen panel. -->
    <!-- Walking robot: walks beside the dock, explains each button, hides behind it and peeks out. -->
        <div v-if="!isOpen" v-show="walker.ready" class="noor__walker" :style="{ transform: `translate(${walker.x}px, ${walker.y}px)`, transitionDuration: `${walker.ms}ms` }">
            <transition name="noor-say">
                <div v-if="walker.text" class="noor__say" role="status">
                    <span>{{ walker.text }}</span>
                </div>
            </transition>
            <button type="button" class="noor__bot" :class="{ 'is-walking': walker.walking, 'is-talking': walker.talking, 'is-waving': walker.hover, 'is-pointing': walker.pointing && !walker.hover, 'is-peeking': walker.peeking }"
                    :aria-label="t('noor_shell.open', 'Ask {name}').replace('{name}', botName)" @click="openChat()" @mouseenter="walkerEnter" @mouseleave="walkerLeave" @focus="walkerEnter" @blur="walkerLeave">
                <span class="noor__bot-shadow" aria-hidden="true"></span>
                <!-- The robot is cut into parts (public/frontend/assets/images/noor/bot/) so its legs, arms, head,
                     eyes and mouth can move separately. -->
                <span class="noor__bot-fig" aria-hidden="true">
                    <img v-for="part in botParts" :key="part" :class="['noor__bot-part', `noor__bot-part--${part}`]" :src="`/frontend/assets/images/noor/bot/${part}.png`" alt="" draggable="false">
                    <span class="noor__bot-face">
                        <i class="noor__bot-lid noor__bot-lid--l"></i><i class="noor__bot-lid noor__bot-lid--r"></i>
                        <i class="noor__bot-mouth"></i>
                    </span>
                </span>
            </button>
        </div>
        <div v-if="!isOpen" ref="dockEl" class="noor__dock" role="toolbar" :aria-label="t('noor_shell.region', '{name}, AI assistant').replace('{name}', botName)">
            <span class="noor__dock-avatar" aria-hidden="true">
                <svg viewBox="0 0 48 48" width="22" height="22" fill="none"><line x1="24" y1="6.5" x2="24" y2="12" stroke="#244373" stroke-width="2.4" stroke-linecap="round" /><circle class="noor__dock-antenna" cx="24" cy="5" r="3.2" fill="#c1263f" /><rect x="8.5" y="12" width="31" height="26" rx="10" fill="#244373" /><rect x="12.5" y="16.5" width="23" height="15" rx="7.5" fill="#0f1d36" /><g class="noor__dock-eyes"><ellipse cx="19" cy="23.5" rx="2.6" ry="3" fill="#7fe3ff" /><ellipse cx="29" cy="23.5" rx="2.6" ry="3" fill="#7fe3ff" /></g></svg>
                <i class="noor__dock-online"></i>
            </span>
            <button type="button" class="noor__dock-btn noor__dock-btn--ask" :class="{ 'is-pointed': walker.spot === 'ask' }" @click="openChat()">
                <span class="noor__dock-ic"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="#fff" d="M20 2H4c-1.1 0-1.99.9-1.99 2L2 22l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zM6 9h12v2H6V9zm8 5H6v-2h8v2zm4-6H6V6h12v2z" /></svg></span>
                <span class="noor__dock-lbl">{{ t('noor_shell.dock.ask', 'Ask') }}</span>
                <span class="noor__dock-tip">{{ t('noor_shell.dock.ask_tip', 'Ask {name} anything').replace('{name}', botName) }}</span>
            </button>
            <button v-if="voice.supported" type="button" class="noor__dock-btn noor__dock-btn--talk" :class="{ 'is-pointed': walker.spot === 'talk' }" @click="openChat({ listen: true })">
                <span class="noor__dock-ic"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="#fff" d="M12 14c1.66 0 2.99-1.34 2.99-3L15 5c0-1.66-1.34-3-3-3S9 3.34 9 5v6c0 1.66 1.34 3 3 3zm5.3-3c0 3-2.54 5.1-5.3 5.1S6.7 14 6.7 11H5c0 3.41 2.72 6.23 6 6.72V21h2v-3.28c3.28-.48 6-3.3 6-6.72h-1.7z" /></svg></span>
                <span class="noor__dock-lbl">{{ t('noor_shell.dock.talk', 'Talk') }}</span>
                <span class="noor__dock-tip">{{ t('noor_shell.dock.talk_tip', 'Talk to {name}').replace('{name}', botName) }}</span>
            </button>
            <button type="button" class="noor__dock-btn noor__dock-btn--tour" :class="{ 'is-pointed': walker.spot === 'tour' }" @click="guide.startTour(t('assistant_guide.tour_intro', 'Let me show you around.'))">
                <span class="noor__dock-ic"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="#fff" d="M12 10.9c-.61 0-1.1.49-1.1 1.1s.49 1.1 1.1 1.1c.61 0 1.1-.49 1.1-1.1s-.49-1.1-1.1-1.1zM12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm2.19 12.19L6 18l3.81-8.19L18 6l-3.81 8.19z" /></svg></span>
                <span class="noor__dock-lbl">{{ t('noor_shell.dock.tour', 'Tour') }}</span>
                <span class="noor__dock-tip">{{ t('noor_shell.quick.tour', 'Show me around') }}</span>
            </button>
        </div>

        <!-- The assistant itself -->
        <!-- Moved into a page element while embedded (e.g. the home banner card); wrapped in .noor so its styles still apply. -->
        <Teleport :to="embedTarget || 'body'" :disabled="!embedded">
        <div :class="embedded ? 'noor noor--concierge noor--embed' : 'noor__home'">
        <section v-if="isOpen" ref="surfaceEl" class="noor__surface" :class="{ 'is-dark': theme === 'dark', 'is-embedded': embedded }" role="dialog" :aria-label="t('noor_shell.region', '{name}, AI assistant').replace('{name}', botName)">
            <div class="noor__head">
                <span class="noor__avatar" aria-hidden="true">
                    <svg viewBox="0 0 48 48" width="26" height="26" fill="none"><line x1="24" y1="6.5" x2="24" y2="12" stroke="#fff" stroke-width="2.4" stroke-linecap="round" /><circle cx="24" cy="5" r="3.2" fill="#fff" /><rect x="8.5" y="12" width="31" height="26" rx="10" fill="#fff" /><rect x="12.5" y="16.5" width="23" height="15" rx="7.5" fill="#244373" /><ellipse cx="19" cy="23" rx="2.6" ry="3" fill="#7fe3ff" /><ellipse cx="29" cy="23" rx="2.6" ry="3" fill="#7fe3ff" /></svg>
                </span>
                <div class="noor__who">
                    <strong>{{ botName }}</strong>
                    <span>{{ loading ? t('noor_shell.thinking', 'Thinking…') : t('noor_shell.status', 'AI assistant · online') }}</span>
                </div>
                <!-- Header tools (Material icons, drawn in solid white so the site's styles can't fade them). -->
                <div v-if="languages.length" ref="langEl" class="noor__lang">
                    <button type="button" class="noor__icon-btn noor__lang-btn" :class="{ 'is-on': langOpen }" :title="t('chat_widget.language.change_aria', 'Change chat language')" :aria-label="t('chat_widget.language.change_aria', 'Change chat language')" aria-haspopup="listbox" :aria-expanded="langOpen ? 'true' : 'false'" @click.stop="langOpen = !langOpen">
                        <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="#fff" d="M11.99 2C6.47 2 2 6.48 2 12s4.47 10 9.99 10C17.52 22 22 17.52 22 12S17.52 2 11.99 2zm6.93 6h-2.95c-.32-1.25-.78-2.45-1.38-3.56 1.84.63 3.37 1.91 4.33 3.56zM12 4.04c.83 1.2 1.48 2.53 1.91 3.96h-3.82c.43-1.43 1.08-2.76 1.91-3.96zM4.26 14C4.1 13.36 4 12.69 4 12s.1-1.36.26-2h3.38c-.08.66-.14 1.32-.14 2 0 .68.06 1.34.14 2H4.26zm.82 2h2.95c.32 1.25.78 2.45 1.38 3.56-1.84-.63-3.37-1.9-4.33-3.56zm2.95-8H5.08c.96-1.66 2.49-2.93 4.33-3.56C8.81 5.55 8.35 6.75 8.03 8zM12 19.96c-.83-1.2-1.48-2.53-1.91-3.96h3.82c-.43 1.43-1.08 2.76-1.91 3.96zM14.34 14H9.66c-.09-.66-.16-1.32-.16-2 0-.68.07-1.35.16-2h4.68c.09.65.16 1.32.16 2 0 .68-.07 1.34-.16 2zm.25 5.56c.6-1.11 1.06-2.31 1.38-3.56h2.95c-.96 1.65-2.49 2.93-4.33 3.56zM16.36 14c.08-.66.14-1.32.14-2 0-.68-.06-1.34-.14-2h3.38c.16.64.26 1.31.26 2s-.1 1.36-.26 2h-3.38z" /></svg>
                        <span class="noor__lang-code">{{ (currentLanguage?.code || 'en').toUpperCase() }}</span>
                    </button>
                    <div v-if="langOpen" ref="langMenuEl" class="noor__lang-menu">
                        <p class="noor__lang-title">{{ t('chat_widget.language.title', 'Chat language') }}</p>
                        <ul role="listbox" :aria-label="t('chat_widget.language.title', 'Chat language')">
                            <li v-for="l in languages" :key="l.code" role="option" :aria-selected="l.code === currentLanguage?.code ? 'true' : 'false'">
                                <button type="button" class="noor__lang-opt" :class="{ 'is-current': l.code === currentLanguage?.code }" :lang="l.code" @click="pickLanguage(l.code)">
                                    <span><strong :dir="l.dir">{{ l.native }}</strong><small>{{ l.name }}</small></span>
                                    <svg v-if="l.code === currentLanguage?.code" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z" /></svg>
                                </button>
                            </li>
                        </ul>
                    </div>
                </div>
                <button type="button" class="noor__icon-btn" :title="theme === 'dark' ? t('chat_widget.theme_switch_light', 'Switch to light mode') : t('chat_widget.theme_switch_dark', 'Switch to dark mode')" :aria-label="theme === 'dark' ? t('chat_widget.theme_switch_light', 'Switch to light mode') : t('chat_widget.theme_switch_dark', 'Switch to dark mode')" @click="toggleTheme">
                    <svg v-if="theme === 'dark'" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="#fff" d="M12 7c-2.76 0-5 2.24-5 5s2.24 5 5 5 5-2.24 5-5-2.24-5-5-5zM2 13h2c.55 0 1-.45 1-1s-.45-1-1-1H2c-.55 0-1 .45-1 1s.45 1 1 1zm18 0h2c.55 0 1-.45 1-1s-.45-1-1-1h-2c-.55 0-1 .45-1 1s.45 1 1 1zM11 2v2c0 .55.45 1 1 1s1-.45 1-1V2c0-.55-.45-1-1-1s-1 .45-1 1zm0 18v2c0 .55.45 1 1 1s1-.45 1-1v-2c0-.55-.45-1-1-1s-1 .45-1 1zM5.99 4.58c-.39-.39-1.03-.39-1.41 0-.39.39-.39 1.03 0 1.41l1.06 1.06c.39.39 1.03.39 1.41 0s.39-1.03 0-1.41L5.99 4.58zm12.37 12.37c-.39-.39-1.03-.39-1.41 0-.39.39-.39 1.03 0 1.41l1.06 1.06c.39.39 1.03.39 1.41 0 .39-.39.39-1.03 0-1.41l-1.06-1.06zm1.06-10.96c.39-.39.39-1.03 0-1.41-.39-.39-1.03-.39-1.41 0l-1.06 1.06c-.39.39-.39 1.03 0 1.41s1.03.39 1.41 0l1.06-1.06zM7.05 18.36c.39-.39.39-1.03 0-1.41-.39-.39-1.03-.39-1.41 0l-1.06 1.06c-.39.39-.39 1.03 0 1.41s1.03.39 1.41 0l1.06-1.06z" /></svg>
                    <svg v-else viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="#fff" d="M12 3c-4.97 0-9 4.03-9 9s4.03 9 9 9 9-4.03 9-9c0-.46-.04-.92-.1-1.36-.98 1.37-2.58 2.26-4.4 2.26-2.98 0-5.4-2.42-5.4-5.4 0-1.81.89-3.42 2.26-4.4-.44-.06-.9-.1-1.36-.1z" /></svg>
                </button>
                <button type="button" class="noor__icon-btn" :class="{ 'is-on': confirmDelete }" :title="t('chat_widget.clear_conversation_aria', 'Clear conversation')" :aria-label="t('chat_widget.clear_conversation_aria', 'Clear conversation')" @click="confirmDelete = !confirmDelete">
                    <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="#fff" d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM8 9h8v10H8V9zm7.5-5l-1-1h-5l-1 1H5v2h14V4h-3.5z" /></svg>
                </button>
                <button type="button" class="noor__icon-btn" :title="t('noor_shell.close', 'Close')" :aria-label="t('noor_shell.close', 'Close')" @click="close">
                    <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="#fff" d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z" /></svg>
                </button>
            </div>

            <!-- Delete: asked once before the conversation is cleared. -->
            <div v-if="confirmDelete" class="noor__confirm" role="alertdialog" :aria-label="t('noor_shell.delete_q', 'Delete this conversation?')">
                <span>{{ t('noor_shell.delete_q', 'Delete this conversation?') }}</span>
                <button type="button" class="noor__confirm-no" @click="confirmDelete = false">{{ t('noor_shell.cancel', 'Cancel') }}</button>
                <button type="button" class="noor__confirm-yes" @click="deleteChat">{{ t('noor_shell.delete', 'Delete') }}</button>
            </div>

            <div v-if="brief.length" class="noor__brief">
                <span class="noor__brief-title">{{ t('noor_shell.brief', 'Your brief') }}</span>
                <span v-for="b in brief" :key="b" class="noor__chip">{{ b }}</span>
            </div>

            <div ref="threadEl" class="noor__thread" aria-live="polite">
                <template v-for="(m, i) in messages" :key="i">
                    <p v-if="m.role === 'user'" class="noor__msg noor__msg--me" dir="auto">{{ m.text }}</p>
                    <div v-else class="noor__msg noor__msg--ai">
                        <div class="noor__text" dir="auto" v-html="formatReply(m.text)"></div>
                        <div v-if="m.welcome" class="noor__quick">
                            <button v-for="q in quick" :key="q.label" type="button" class="noor__chip noor__chip--btn" @click="q.run">{{ q.label }}</button>
                        </div>
                        <div v-if="m.properties && m.properties.length" class="noor__cards">
                            <article v-for="p in m.properties" :key="p.id" class="noor__card" v-track-impression="p.id">
                                <button type="button" class="noor__card-photo" :aria-label="p.name" @click="openProperty(p)">
                                    <img :src="p.image" :alt="p.name" loading="lazy">
                                    <span v-if="p.match && p.match.score !== null" class="noor__match">{{ t('chat_widget.card.match', '{score}% match').replace('{score}', p.match.score) }}</span>
                                </button>
                                <div class="noor__card-body">
                                    <strong class="noor__card-price">{{ price(p) }}</strong>
                                    <span class="noor__card-name">{{ p.name }}</span>
                                    <span class="noor__card-meta">{{ p.location }}</span>
                                    <span class="noor__card-meta">{{ p.beds }} bed · {{ p.baths }} bath<template v-if="p.area"> · {{ p.area }}</template></span>
                                </div>
                            </article>
                        </div>
                        <button v-if="m.listingQuery && m.total" type="button" class="noor__see-all" @click="seeAll(m)">
                            {{ m.applied ? t('noor_shell.see_results', 'See the results on the page') : t('noor_shell.see_all', 'See all {n} on the page').replace('{n}', m.total) }} →
                        </button>
                    </div>
                </template>
                <div v-if="loading" class="noor__msg noor__msg--ai noor__typing" role="status" :aria-label="t('noor_shell.thinking', 'Thinking…')"><i></i><i></i><i></i></div>
            </div>

            <form v-if="detailsPrompt && !loading" class="noor__details" novalidate @submit.prevent="submitDetails">
                <strong>{{ t('noor_shell.details_title', 'Share your details to keep chatting') }}</strong>
                <input v-model="detailsForm.name" type="text" :placeholder="t('chat_widget.details_form.name_placeholder', 'Your name')" :aria-label="t('chat_widget.details_form.name_placeholder', 'Your name')">
                <input v-model="detailsForm.email" type="email" :placeholder="t('chat_widget.details_form.email_placeholder', 'Email address')" :aria-label="t('chat_widget.details_form.email_placeholder', 'Email address')">
                <PhoneInput v-model="detailsForm.phone" v-model:country-code="detailsForm.phone_country_code" :placeholder="t('chat_widget.details_form.phone_placeholder', 'Phone number')" />
                <p v-if="detailsError" class="noor__error">{{ detailsError }}</p>
                <button type="submit" class="noor__primary" :disabled="detailsBusy">{{ t('noor_shell.details_submit', 'Continue chatting') }}</button>
            </form>

            <p v-if="voiceStatus" class="noor__voice" :class="{ 'is-error': voiceError && !voice.listening.value }" role="status">
                <span v-if="voice.listening.value" class="noor__wave" aria-hidden="true"><i></i><i></i><i></i><i></i></span>{{ voiceStatus }}
            </p>

            <form class="noor__composer" @submit.prevent="send()">
                <span class="noor__spark noor__spark--in" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="18" height="18"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z" fill="currentColor" /></svg>
                </span>
                <input ref="inputEl" v-model="draft" type="text" class="noor__input" dir="auto" maxlength="1000"
                       :disabled="detailsPrompt" :placeholder="t('noor_shell.placeholder', 'Ask {name} anything…').replace('{name}', botName)" :aria-label="t('noor_shell.placeholder', 'Ask {name} anything…').replace('{name}', botName)">
                <button v-if="voice.supported" type="button" class="noor__mic" :class="{ 'is-on': voice.listening.value }" :disabled="loading || voice.transcribing.value || detailsPrompt"
                        :aria-label="voice.listening.value ? t('assistant_spot.mic_stop', 'Stop listening') : t('assistant_spot.mic', 'Speak your question')" @click="toggleMic">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3" fill="currentColor" /><path d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21" stroke="currentColor" stroke-width="2" stroke-linecap="round" /></svg>
                </button>
                <button type="submit" class="noor__send" :disabled="!draft.trim() || loading || detailsPrompt" :aria-label="t('noor_shell.send', 'Send')">
                    <svg viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true"><path d="M4 12l16-8-6 16-2.5-6.5L4 12z" fill="currentColor" /></svg>
                </button>
            </form>
        </section>
        </div>
        </Teleport>
    </div>
</template>

<style>
/* ---------- Embedded: the panel fills a page element (home banner card) ---------- */
.noor__home { display: contents; }
.noor.noor--embed { position: absolute !important; inset: 0; z-index: 30; }
.noor.noor--embed .noor__surface { position: absolute; inset: 0; width: auto; height: auto; max-height: none; border-radius: 24px; overflow: hidden; background: #f6f7fa; box-shadow: 0 30px 70px rgba(8, 16, 32, 0.4); animation: noorEmbedIn 0.6s cubic-bezier(0.2, 0.9, 0.3, 1.05); }
.noor.noor--embed .noor__surface.is-dark { background: #0d1524; }
.noor.noor--embed .noor__head { background: linear-gradient(135deg, #c1263f, #244373); border-bottom: 0; }
.noor.noor--embed .noor__who strong { color: #fff; }
.noor.noor--embed .noor__who span { color: #bff5d6; }
.noor.noor--embed .noor__icon-btn { background: rgba(255, 255, 255, 0.16); }
.noor.noor--embed .noor__icon-btn:hover { background: rgba(255, 255, 255, 0.28); }
@keyframes noorEmbedIn {
    0% { opacity: 0; transform: perspective(1600px) rotateY(70deg) scale(0.94); filter: blur(4px); }
    60% { opacity: 1; filter: blur(0); }
    100% { opacity: 1; transform: none; }
}
/* contents arrive just after the flip */
.noor.noor--embed .noor__head, .noor.noor--embed .noor__thread, .noor.noor--embed .noor__composer { animation: noorEmbedRise 0.5s 0.25s both ease-out; }
.noor.noor--embed .noor__thread { animation-delay: 0.35s; }
.noor.noor--embed .noor__composer { animation-delay: 0.45s; }
@keyframes noorEmbedRise { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: none; } }
@media (prefers-reduced-motion: reduce) { .noor.noor--embed .noor__surface, .noor.noor--embed .noor__head, .noor.noor--embed .noor__thread, .noor.noor--embed .noor__composer { animation: none; } }

/* ---------- Shared parts ---------- */
.noor { --noor-red: #c1263f; --noor-navy: #244373; --noor-ink: #141415; --noor-muted: #5b6170; font-family: "Plus Jakarta Sans", sans-serif; }
.noor__spark { display: inline-flex; align-items: center; justify-content: center; color: #ffd36e; }
@keyframes noorPulse { 0% { box-shadow: 0 0 0 0 rgba(62, 224, 127, 0.7); } 100% { box-shadow: 0 0 0 8px rgba(62, 224, 127, 0); } }

.noor__surface { position: fixed; z-index: 3975; display: flex; flex-direction: column; background: #fff; color: var(--noor-ink); box-shadow: 0 24px 70px rgba(16, 22, 44, 0.35); animation: noorIn 0.3s cubic-bezier(0.2, 0.9, 0.3, 1.2); }
@keyframes noorIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: none; } }
.noor__head { display: flex; align-items: center; gap: 10px; padding: 12px 14px; border-bottom: 1px solid #eef0f4; }
.noor__avatar { width: 38px; height: 38px; flex-shrink: 0; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; background: linear-gradient(135deg, var(--noor-red), var(--noor-navy)); }
.noor__who { display: flex; flex-direction: column; flex: 1; min-width: 0; line-height: 1.25; }
.noor__who strong { font-size: 15px; }
.noor__who span { font-size: 12px; color: #1f8a4c; }
.noor__icon-btn { height: 34px; min-width: 34px; padding: 0 8px; border: 0; border-radius: 10px; background: #f1f3f7; color: var(--noor-navy); cursor: pointer; display: inline-flex; align-items: center; justify-content: center; }
.noor__icon-btn:hover { background: #e4e8ef; }
.noor__icon-btn--text { font: 600 12px "Plus Jakarta Sans", sans-serif; }

.noor__brief { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; padding: 12px 16px; background: #f6f7fa; border-bottom: 1px solid #eef0f4; }
.noor__brief-title { width: 100%; font-size: 11px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--noor-muted); }
.noor__chip { padding: 6px 12px; border-radius: 999px; background: #eef1f6; color: var(--noor-navy); font: 600 13px "Plus Jakarta Sans", sans-serif; text-transform: capitalize; }
.noor__chip--btn { border: 1px solid #dfe3ea; background: #fff; cursor: pointer; text-transform: none; }
.noor__chip--btn:hover { border-color: var(--noor-navy); }

.noor__thread { flex: 1; min-height: 0; overflow-y: auto; padding: 14px 16px; display: flex; flex-direction: column; gap: 10px; }
.noor__msg { margin: 0; max-width: 100%; font-size: 14.5px; line-height: 1.55; }
.noor .noor__msg--me { opacity: 1; align-self: flex-end; max-width: 85%; padding: 9px 14px; border-radius: 16px 16px 4px 16px; background: var(--noor-navy); color: #fff; }
.noor__msg--ai { align-self: stretch; }
.noor__text p, .noor__text li, .noor__msg, .noor__who strong, .noor__details strong { color: inherit; }
.noor__text p { margin: 0 0 6px; font-size: inherit; line-height: inherit; }
.noor__text ul { margin: 4px 0 6px; padding-inline-start: 18px; }
.noor__money { font-weight: 700; color: var(--noor-red); white-space: nowrap; }
.noor__quick { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
.noor__cards { display: flex; gap: 12px; overflow-x: auto; padding: 4px 2px 8px; margin-top: 6px; scroll-snap-type: x mandatory; }
.noor__card { flex: 0 0 210px; scroll-snap-align: start; border: 1px solid #e6e9ef; border-radius: 14px; overflow: hidden; background: #fff; }
.noor__card-photo { position: relative; display: block; width: 100%; height: 120px; padding: 0; border: 0; cursor: pointer; background: #dfe4ec; }
.noor__card-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
.noor__match { position: absolute; top: 8px; inset-inline-start: 8px; padding: 3px 8px; border-radius: 999px; background: var(--noor-red); color: #fff; font-size: 11px; font-weight: 700; }
.noor__card-body { display: flex; flex-direction: column; gap: 2px; padding: 10px 12px; }
.noor__card-price { font-size: 15px; font-weight: 800; }
.noor__card-name { font-size: 13px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.noor__card-meta { font-size: 12px; color: var(--noor-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.noor__see-all { margin-top: 4px; padding: 0; border: 0; background: none; color: var(--noor-navy); font: 700 13px "Plus Jakarta Sans", sans-serif; cursor: pointer; }
.noor__see-all:hover { color: var(--noor-red); }
.noor__typing { display: inline-flex; gap: 5px; padding: 6px 0; }
.noor__typing i { width: 7px; height: 7px; border-radius: 50%; background: #8a91a2; animation: noorDot 1s infinite ease-in-out; }
.noor__typing i:nth-child(2) { animation-delay: 0.15s; }
.noor__typing i:nth-child(3) { animation-delay: 0.3s; }
@keyframes noorDot { 0%, 80%, 100% { opacity: 0.3; transform: translateY(0); } 40% { opacity: 1; transform: translateY(-3px); } }

.noor__details { display: flex; flex-direction: column; gap: 8px; padding: 12px 16px; border-top: 1px solid #eef0f4; background: #fafbfd; }
.noor__details input { height: 40px; padding: 0 12px; border: 1px solid #dfe3ea; border-radius: 10px; font: 400 14px "Plus Jakarta Sans", sans-serif; }
.noor__error { margin: 0; color: var(--noor-red); font-size: 13px; }
.noor__primary { height: 42px; border: 0; border-radius: 10px; background: linear-gradient(135deg, var(--noor-red), var(--noor-navy)); color: #fff; font: 700 14px "Plus Jakarta Sans", sans-serif; cursor: pointer; }

.noor__voice { display: flex; align-items: center; gap: 8px; margin: 0; padding: 6px 16px; font-size: 13px; color: var(--noor-navy); }
.noor__voice.is-error { color: var(--noor-red); }
.noor__wave { display: inline-flex; align-items: center; gap: 2px; height: 14px; }
.noor__wave i { width: 3px; height: 100%; border-radius: 2px; background: var(--noor-red); animation: noorWave 0.9s ease-in-out infinite; }
.noor__wave i:nth-child(2) { animation-delay: 0.15s; }
.noor__wave i:nth-child(3) { animation-delay: 0.3s; }
.noor__wave i:nth-child(4) { animation-delay: 0.45s; }
@keyframes noorWave { 0%, 100% { transform: scaleY(0.3); } 50% { transform: scaleY(1); } }

.noor__composer { display: flex; align-items: center; gap: 8px; padding: 10px 12px 12px; border-top: 1px solid #eef0f4; }
.noor__spark--in { display: none; }
.noor__input { flex: 1; min-width: 0; height: 44px; padding: 0 14px; border: 1px solid #dfe3ea; border-radius: 12px; font: 400 15px "Plus Jakarta Sans", sans-serif; color: var(--noor-ink); outline: none; background: #fff; }
.noor__input:focus { border-color: var(--noor-navy); box-shadow: 0 0 0 3px rgba(36, 67, 115, 0.12); }
.noor__mic, .noor__send { width: 44px; height: 44px; flex-shrink: 0; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; cursor: pointer; }
.noor__mic { border: 1px solid #dfe3ea; background: #fff; color: var(--noor-navy); }
.noor__mic.is-on { border-color: transparent; background: var(--noor-red); color: #fff; animation: noorMic 1.2s ease-out infinite; }
@keyframes noorMic { 0% { box-shadow: 0 0 0 0 rgba(193, 38, 63, 0.55); } 100% { box-shadow: 0 0 0 12px rgba(193, 38, 63, 0); } }
.noor__send { border: 0; background: linear-gradient(135deg, var(--noor-red), var(--noor-navy)); color: #fff; }
.noor__mic:disabled, .noor__send:disabled { opacity: 0.45; cursor: default; }

/* ---------- Split-screen panel: full height on the right, the site moves aside ---------- */
.noor--concierge .noor__surface { top: 0; right: 0; bottom: 0; width: min(480px, 100vw); border-radius: 0; background: #f6f7fa; animation-name: noorInRight; }
@keyframes noorInRight { from { transform: translateX(30px); opacity: 0; } to { transform: none; opacity: 1; } }
.noor--concierge .noor__head { padding: 18px 20px; background: var(--noor-navy); color: #fff; border: 0; }
.noor--concierge .noor__who span { color: rgba(255, 255, 255, 0.75); }
.noor--concierge .noor__avatar { background: var(--noor-red); }
.noor--concierge .noor__icon-btn { background: rgba(255, 255, 255, 0.15); color: #fff; }
.noor--concierge .noor__thread { padding: 16px 20px; }
.noor--concierge .noor__msg--ai { padding: 14px; border-radius: 14px; background: #fff; }
.noor--concierge .noor__card { flex-basis: 190px; }
.noor--concierge .noor__composer { background: #fff; padding: 14px 20px 18px; }
@media (min-width: 1100px) {
    html.noor-pushed body { margin-right: 480px; transition: margin-right 0.3s ease; }
    html.noor-pushed .noor--concierge .noor__surface:not(.is-embedded) { top: var(--noor-top, 0px); transition: top 0.2s ease; }
}

@keyframes noorInUp { from { transform: translateY(40px); opacity: 0; } to { transform: none; opacity: 1; } }
@keyframes noorFloat { 50% { transform: translateY(-4px); } }

/* ---------- Edge dock: Ask / Talk / Tour on the right edge; Ask and Talk open the split screen ----------
   Everything here sets its own colour, weight and opacity: the site's global button/span/svg styles
   otherwise fade the labels and icons. */
.noor__dock {
    position: fixed; right: 0; top: 50%; z-index: 3970; transform: translateY(-50%);
    display: flex; flex-direction: column; align-items: center; gap: 7px; padding: 10px 7px 8px;
    border-radius: 22px 0 0 22px; border: 1px solid rgba(255, 255, 255, 0.1); border-right: 0;
    background: linear-gradient(180deg, rgba(23, 42, 74, 0.96), rgba(12, 24, 46, 0.96));
    backdrop-filter: blur(14px); -webkit-backdrop-filter: blur(14px);
    box-shadow: -10px 16px 40px rgba(8, 16, 34, 0.35), inset 1px 1px 0 rgba(255, 255, 255, 0.08);
    animation: noorDockIn 0.7s cubic-bezier(0.2, 0.9, 0.3, 1.15) both;
}
@keyframes noorDockIn { from { opacity: 0; transform: translate(40px, -50%); } to { opacity: 1; transform: translateY(-50%); } }

.noor__dock-avatar { position: relative; width: 36px; height: 36px; margin-bottom: 2px; border-radius: 50%; display: grid; place-items: center; background: #fff; box-shadow: 0 0 0 3px rgba(255, 255, 255, 0.12); animation: noorFloat 3.2s ease-in-out infinite; }
.noor__dock-avatar svg { display: block; overflow: visible; }
.noor__dock-eyes { transform-box: fill-box; transform-origin: center; animation: noorBlink 4.5s infinite; }
@keyframes noorBlink { 0%, 46%, 50%, 100% { transform: scaleY(1); } 48% { transform: scaleY(0.1); } }
.noor__dock-antenna { animation: noorAntenna 2s ease-in-out infinite; }
@keyframes noorAntenna { 50% { fill: #ffd36e; } }
.noor__dock-online { position: absolute; right: -1px; bottom: 0; width: 10px; height: 10px; border-radius: 50%; background: #3ee07f; border: 2px solid #12284a; animation: noorPulse 1.8s ease-out infinite; }

.noor .noor__dock-btn {
    position: relative; width: 48px; height: 50px; padding: 0; border: 0; border-radius: 14px;
    display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 3px;
    background: rgba(255, 255, 255, 0.07); color: #fff; opacity: 1; cursor: pointer;
    transition: background 0.25s, transform 0.25s;
    animation: noorDockBtn 0.5s cubic-bezier(0.2, 0.9, 0.3, 1.3) backwards;
}
.noor .noor__dock-btn:nth-of-type(1) { animation-delay: 0.25s; }
.noor .noor__dock-btn:nth-of-type(2) { animation-delay: 0.35s; }
.noor .noor__dock-btn:nth-of-type(3) { animation-delay: 0.45s; }
@keyframes noorDockBtn { from { opacity: 0; transform: translateX(14px) scale(0.85); } to { opacity: 1; transform: none; } }
.noor .noor__dock-btn:hover { background: rgba(255, 255, 255, 0.16); transform: translateX(-3px); }
.noor .noor__dock-btn:focus-visible { outline: 2px solid #7fe3ff; outline-offset: 2px; }
.noor .noor__dock-ic { display: grid; place-items: center; color: #fff; opacity: 1; }
.noor .noor__dock-ic svg { display: block; opacity: 1; }
.noor .noor__dock-lbl { font: 700 10px/1 "Plus Jakarta Sans", sans-serif; letter-spacing: 0.01em; color: rgba(255, 255, 255, 0.88); opacity: 1; }

/* Walking robot beside the dock: picture parts in public/frontend/assets/images/noor/bot/ (174 x 245 each,
   stacked); the pivots below are the shoulders, neck and hips in that picture, as percentages. */
.noor__walker { position: fixed; left: 0; top: 0; z-index: 3965; width: 58px; height: 82px; transition-property: transform; transition-timing-function: ease-in-out; pointer-events: none; }
.noor .noor__bot { position: relative; display: block; width: 58px; height: 82px; padding: 0; border: 0; background: none; cursor: pointer; pointer-events: auto; opacity: 1; }
.noor .noor__bot:focus-visible { outline: 2px solid #7fe3ff; outline-offset: 4px; border-radius: 14px; }
.noor__bot-shadow { position: absolute; left: 50%; bottom: -3px; width: 40px; height: 7px; margin-left: -20px; border-radius: 50%; background: radial-gradient(rgba(8, 16, 34, 0.35), transparent 70%); animation: noorShadow 2.6s ease-in-out infinite; }
.noor__bot-fig { position: absolute; inset: 0; display: block; transform-origin: 50% 100%; filter: drop-shadow(0 0 0.6px rgba(14, 30, 70, 0.85)) drop-shadow(0 0 5px rgba(127, 211, 255, 0.45)) drop-shadow(0 4px 6px rgba(8, 16, 34, 0.28)); animation: noorFloat2 2.6s ease-in-out infinite; transition: transform 0.35s ease; }
.noor .noor__bot-part { position: absolute; left: 0; top: 0; width: 100%; height: 100%; max-width: none; opacity: 1; user-select: none; -webkit-user-drag: none; transition: transform 0.35s ease; }
.noor__bot-part--armL { transform-origin: 23.9% 58.8%; animation: noorArmIdleL 3s ease-in-out infinite; }
.noor__bot-part--armR { transform-origin: 76.4% 58.8%; animation: noorArmIdleR 3s ease-in-out infinite; }
.noor__bot-part--head, .noor__bot-face { transform-origin: 50% 44.5%; animation: noorLook2 6s ease-in-out infinite; }
.noor__bot-face { position: absolute; inset: 0; display: block; pointer-events: none; }
@keyframes noorArmIdleL { 0%, 100% { transform: rotate(0); } 50% { transform: rotate(-5deg); } }
@keyframes noorArmIdleR { 0%, 100% { transform: rotate(0); } 50% { transform: rotate(5deg); } }
@keyframes noorLook2 { 0%, 35%, 100% { transform: rotate(0); } 45%, 55% { transform: rotate(-4deg); } 65%, 75% { transform: rotate(4deg); } }
@keyframes noorFloat2 { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-2px); } }
@keyframes noorShadow { 0%, 100% { transform: scaleX(1); opacity: 1; } 50% { transform: scaleX(0.82); opacity: 0.7; } }
/* Eyes blink (eyelids close over them); a small screen mouth that moves while it talks. */
.noor__bot-lid { position: absolute; top: 17.3%; width: 17.3%; height: 12.3%; border-radius: 50%; background: linear-gradient(#141a22, #05070b); transform: scaleY(0); transform-origin: 50% 0; animation: noorBlink3 4.4s infinite; }
.noor__bot-lid--l { left: 17.3%; }
.noor__bot-lid--r { left: 64.7%; top: 17.6%; width: 16.5%; height: 11.7%; }
@keyframes noorBlink3 { 0%, 91%, 100% { transform: scaleY(0); } 94%, 96% { transform: scaleY(1); } }
.noor__bot-mouth { position: absolute; left: 50.6%; top: 38.2%; width: 9.4%; height: 2.2%; margin-left: -4.7%; border-radius: 2px 2px 50% 50% / 2px 2px 100% 100%; background: #0b0f16; box-shadow: inset 0 -1px 0 rgba(127, 227, 255, 0.7); opacity: 0; transform-origin: 50% 0; transition: opacity 0.15s; }
/* Walking: legs step (each lifts in turn), arms swing, head bobs. */
.noor__bot.is-walking .noor__bot-fig { animation: noorBob2 0.25s ease-in-out infinite alternate; }
.noor__bot.is-walking .noor__bot-part--legL { animation: noorStepL 0.5s ease-in-out infinite; }
.noor__bot.is-walking .noor__bot-part--legR { animation: noorStepL 0.5s ease-in-out -0.25s infinite; }
.noor__bot.is-walking .noor__bot-part--armL { animation: noorSwingL 0.5s ease-in-out infinite; }
.noor__bot.is-walking .noor__bot-part--armR { animation: noorSwingL 0.5s ease-in-out -0.25s infinite; }
.noor__bot.is-walking .noor__bot-shadow { animation: noorShadow 0.25s ease-in-out infinite; }
@keyframes noorBob2 { from { transform: translateY(0); } to { transform: translateY(-2px); } }
@keyframes noorStepL { 0%, 50%, 100% { transform: translateY(0); } 25% { transform: translateY(-6%); } }
@keyframes noorSwingL { 0%, 100% { transform: rotate(-14deg); } 50% { transform: rotate(14deg); } }
/* Talking: mouth opens and closes while the words type out. */
.noor__bot.is-talking .noor__bot-mouth { opacity: 1; animation: noorMouth 0.2s ease-in-out infinite alternate; }
@keyframes noorMouth { from { transform: scaleY(0.6); } to { transform: scaleY(2.4); } }
/* Hovered: waves hello with the right hand. */
.noor__bot.is-waving .noor__bot-part--armR { animation: noorHello 0.5s ease-in-out infinite alternate; }
.noor__bot.is-waving .noor__bot-part--head, .noor__bot.is-waving .noor__bot-face { animation: none; transform: rotate(-5deg); }
@keyframes noorHello { from { transform: rotate(-80deg); } to { transform: rotate(-50deg); } }
/* Pointing at a button: right arm raised towards it, head turned; the button glows. */
.noor__bot.is-pointing .noor__bot-part--armR { animation: noorPoint 0.9s ease-in-out infinite alternate; }
.noor__bot.is-pointing .noor__bot-part--head, .noor__bot.is-pointing .noor__bot-face { animation: none; transform: rotate(5deg); }
@keyframes noorPoint { from { transform: rotate(-58deg); } to { transform: rotate(-66deg); } }
.noor .noor__dock-btn.is-pointed { box-shadow: 0 0 0 3px rgba(255, 211, 110, 0.95), 0 0 24px rgba(255, 211, 110, 0.55); animation: noorPointed 0.9s ease-in-out infinite alternate; }
@keyframes noorPointed { from { box-shadow: 0 0 0 2px rgba(255, 211, 110, 0.9), 0 0 12px rgba(255, 211, 110, 0.35); } to { box-shadow: 0 0 0 4px rgba(255, 211, 110, 1), 0 0 28px rgba(255, 211, 110, 0.6); } }
/* Peeking out from behind the dock: leans out, left hand waves a little, eyes wide open. */
.noor .noor__bot.is-peeking .noor__bot-fig { animation: none; transform: rotate(-12deg); }
.noor__bot.is-peeking .noor__bot-part--armL { animation: noorPeekWave 0.45s ease-in-out infinite alternate; }
.noor__bot.is-peeking .noor__bot-lid { animation: none; }
@keyframes noorPeekWave { from { transform: rotate(20deg); } to { transform: rotate(40deg); } }
/* Speech bubble above the robot. */
.noor__say { position: absolute; right: calc(50% - 16px); bottom: calc(100% + 6px); width: max-content; max-width: 220px; padding: 9px 26px 9px 12px; border-radius: 14px 14px 4px 14px; background: #fff; box-shadow: 0 10px 26px rgba(8, 16, 34, 0.25); pointer-events: auto; transform-origin: bottom right; }
.noor .noor__say span { display: block; min-height: 1.35em; font: 700 13px/1.35 "Plus Jakarta Sans", sans-serif; color: #12284a; opacity: 1; }
.noor__say::after { content: ""; position: absolute; right: 10px; bottom: -6px; width: 12px; height: 12px; background: #fff; transform: rotate(45deg); border-radius: 2px; }
.noor-say-enter-active { transition: opacity 0.2s, transform 0.25s cubic-bezier(0.2, 0.9, 0.3, 1.4); }
.noor-say-leave-active { transition: opacity 0.15s, transform 0.15s; }
.noor-say-enter-from, .noor-say-leave-to { opacity: 0; transform: scale(0.85) translateY(6px); }
@media (max-width: 640px) { .noor__walker { display: none; } }

/* Dock icons are drawn white; hover tints them. */
.noor .noor__dock-btn--talk:hover .noor__dock-ic svg path { fill: #7fe3ff; }
.noor .noor__dock-btn--tour:hover .noor__dock-ic svg path { fill: #ffd36e; }

/* Ask: the main way in — solid red, a ring that keeps rippling out, the icon gives a little hop. */
.noor .noor__dock-btn--ask { background: linear-gradient(150deg, #d63452, #a81c34); box-shadow: 0 8px 18px rgba(193, 38, 63, 0.45); }
.noor .noor__dock-btn--ask:hover { background: linear-gradient(150deg, #e2405e, #b21f39); }
.noor .noor__dock-btn--ask .noor__dock-lbl { color: #fff; }
.noor .noor__dock-btn--ask::after { content: ""; position: absolute; inset: 0; border-radius: inherit; border: 2px solid rgba(255, 107, 129, 0.8); animation: noorRing 2.4s ease-out infinite; pointer-events: none; }
@keyframes noorRing { from { transform: scale(1); opacity: 0.9; } to { transform: scale(1.35); opacity: 0; } }
.noor .noor__dock-btn--ask .noor__dock-ic { animation: noorHop 3.6s ease-in-out infinite; }
@keyframes noorHop { 0%, 80%, 100% { transform: translateY(0); } 86% { transform: translateY(-4px) rotate(-6deg); } 92% { transform: translateY(0) rotate(3deg); } }

/* Talk: sound waves spread from the mic on hover. */
.noor .noor__dock-btn--talk .noor__dock-ic { position: relative; }
.noor .noor__dock-btn--talk .noor__dock-ic::before,
.noor .noor__dock-btn--talk .noor__dock-ic::after { content: ""; position: absolute; inset: -4px; border-radius: 50%; border: 2px solid rgba(127, 227, 255, 0.7); opacity: 0; }
.noor .noor__dock-btn--talk:hover .noor__dock-ic::before { animation: noorRing 1.2s ease-out infinite; }
.noor .noor__dock-btn--talk:hover .noor__dock-ic::after { animation: noorRing 1.2s ease-out 0.4s infinite; }
.noor .noor__dock-btn--talk:hover .noor__dock-ic { color: #7fe3ff; }

/* Tour: the compass swings now and then, and spins on hover. */
.noor .noor__dock-btn--tour .noor__dock-ic { animation: noorSwing 5s ease-in-out infinite; }
@keyframes noorSwing { 0%, 70%, 100% { transform: rotate(0); } 78% { transform: rotate(-25deg); } 88% { transform: rotate(15deg); } }
.noor .noor__dock-btn--tour:hover .noor__dock-ic { animation: spin360 1s ease-in-out; color: #ffd36e; }
@keyframes spin360 { to { transform: rotate(360deg); } }

/* Hover label slides out to the left of each button. */
.noor .noor__dock-tip {
    position: absolute; right: calc(100% + 14px); top: 50%; transform: translate(8px, -50%);
    padding: 8px 12px; border-radius: 10px; background: #fff; color: #12284a; opacity: 0; pointer-events: none;
    font: 700 13px/1.2 "Plus Jakarta Sans", sans-serif; white-space: nowrap;
    box-shadow: 0 10px 24px rgba(8, 16, 34, 0.25); transition: opacity 0.2s, transform 0.25s;
}
.noor .noor__dock-tip::after { content: ""; position: absolute; right: -5px; top: 50%; width: 10px; height: 10px; margin-top: -5px; background: #fff; transform: rotate(45deg); border-radius: 2px; }
.noor .noor__dock-btn:hover .noor__dock-tip, .noor .noor__dock-btn:focus-visible .noor__dock-tip { opacity: 1; transform: translate(0, -50%); }

/* The split-screen panel: keep header and bubbles crisp,
   and let the messages slide in. */
.noor--concierge .noor__head { background: linear-gradient(135deg, #244373, #12284a); }
.noor--concierge .noor__who strong { color: #fff; font-weight: 800; opacity: 1; }
.noor--concierge .noor__who span { opacity: 1; }
.noor--concierge .noor__avatar { box-shadow: 0 0 0 3px rgba(255, 255, 255, 0.18); }
.noor--concierge .noor__icon-btn, .noor--concierge .noor__icon-btn svg { color: #fff; opacity: 1; }
.noor--concierge .noor__icon-btn:hover { background: rgba(255, 255, 255, 0.28); }
.noor--concierge .noor__msg { animation: noorMsgIn 0.35s ease-out both; }
@keyframes noorMsgIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
.noor--dock .noor__surface { animation: noorInRight 0.4s cubic-bezier(0.2, 0.9, 0.3, 1.1); }

/* ---------- Header tools: language, light / dark, delete, close ---------- */
.noor--concierge .noor__head { gap: 8px; }
.noor .noor__head .noor__icon-btn {
    height: 36px; min-width: 36px; padding: 0 8px; gap: 4px; border: 1px solid rgba(255, 255, 255, 0.22); border-radius: 10px;
    background: rgba(255, 255, 255, 0.12); color: #fff; opacity: 1; filter: none; transition: background 0.2s, transform 0.2s;
}
.noor .noor__head .noor__icon-btn:hover, .noor .noor__head .noor__icon-btn.is-on { background: rgba(255, 255, 255, 0.26); transform: translateY(-1px); }
.noor .noor__head .noor__icon-btn svg { display: block; opacity: 1; filter: none; }
.noor .noor__head .noor__icon-btn svg path { fill: #fff; }
.noor .noor__head .noor__icon-btn:focus-visible { outline: 2px solid #7fe3ff; outline-offset: 2px; }
.noor .noor__lang-code { font: 800 12px/1 "Plus Jakarta Sans", sans-serif; color: #fff; opacity: 1; }
/* The header (and its language menu) must sit above the thread and composer: their entry
   animations give them their own layers, which would otherwise paint over the open menu. */
.noor .noor__head { position: relative; z-index: 20; }
.noor__lang { position: relative; }
.noor__lang-menu { position: absolute; right: 0; top: calc(100% + 8px); z-index: 5; width: 220px; max-height: min(360px, 60vh); overflow-y: auto; padding: 6px; border-radius: 14px; background: #fff; color: var(--noor-ink); box-shadow: 0 18px 44px rgba(16, 22, 44, 0.3); animation: noorMsgIn 0.2s ease-out; }
.noor .noor__lang-title { margin: 4px 8px 6px; font: 700 11px "Plus Jakarta Sans", sans-serif; letter-spacing: 0.04em; color: var(--noor-muted); }
.noor__lang-menu ul { margin: 0; padding: 0; list-style: none; }
.noor .noor__lang-opt { display: flex; align-items: center; justify-content: space-between; gap: 8px; width: 100%; padding: 8px 10px; border: 0; border-radius: 10px; background: none; color: var(--noor-ink); cursor: pointer; text-align: start; }
.noor .noor__lang-opt:hover { background: #f1f3f7; }
.noor .noor__lang-opt.is-current { background: #eef2f9; color: var(--noor-navy); }
.noor .noor__lang-opt span { display: flex; flex-direction: column; line-height: 1.25; }
.noor .noor__lang-opt strong { font: 700 14px "Plus Jakarta Sans", sans-serif; color: inherit; }
.noor .noor__lang-opt small { font: 500 12px "Plus Jakarta Sans", sans-serif; color: var(--noor-muted); }

.noor__confirm { display: flex; align-items: center; gap: 8px; padding: 10px 20px; background: #fff3f5; border-bottom: 1px solid #f6d4db; animation: noorMsgIn 0.2s ease-out; }
.noor .noor__confirm span { flex: 1; font: 600 14px "Plus Jakarta Sans", sans-serif; color: #7a1427; }
.noor .noor__confirm button { height: 34px; padding: 0 14px; border-radius: 9px; font: 700 13px "Plus Jakarta Sans", sans-serif; cursor: pointer; }
.noor .noor__confirm-no { border: 1px solid #dfe3ea; background: #fff; color: var(--noor-ink); }
.noor .noor__confirm-yes { border: 0; background: var(--noor-red); color: #fff; }

/* ---------- Dark mode: only the panel changes ---------- */
/* Composer buttons: icons drawn in a fixed colour so they never fade; an empty box only dims send a little. */
.noor .noor__mic, .noor .noor__send, .noor .noor__mic svg, .noor .noor__send svg { opacity: 1; filter: none; }
.noor .noor__mic svg rect { fill: var(--noor-navy); }
.noor .noor__mic svg path { stroke: var(--noor-navy); }
.noor .noor__mic.is-on svg rect, .noor .is-dark .noor__mic svg rect { fill: #fff; }
.noor .noor__mic.is-on svg path, .noor .is-dark .noor__mic svg path { stroke: #fff; }
.noor .noor__send svg path { fill: #fff; }
.noor .noor__send:disabled { opacity: 0.7; }
.noor .noor__mic:disabled { opacity: 0.6; }
.noor .is-dark .noor__mic { border-color: #3a4b6b; }
/* Reply text: set on the paragraphs themselves, or the site's own p / li / span styles make it grey. */
.noor .noor__msg--ai, .noor .noor__text, .noor .noor__text p, .noor .noor__text li, .noor .noor__text strong { color: #1d2433; opacity: 1; font-weight: 500; }
.noor .noor__text strong { font-weight: 700; }
.noor .is-dark .noor__msg--ai, .noor .is-dark .noor__text, .noor .is-dark .noor__text p, .noor .is-dark .noor__text li, .noor .is-dark .noor__text strong { color: #ffffff; }
.noor .noor__text .noor__money { color: var(--noor-red); }
.noor .is-dark .noor__text .noor__money { color: #ff8fa3; }
.noor .noor__surface.is-dark { background: #0d1524; color: #e6ebf5; }
.noor .is-dark .noor__msg--ai { background: #172236; color: #e6ebf5; }
.noor .is-dark .noor__brief { background: #111b2d; border-color: #1f2b42; }
.noor .is-dark .noor__brief-title { color: #93a1ba; }
.noor .is-dark .noor__chip { background: #1d2a42; color: #cfe0ff; }
.noor .is-dark .noor__chip--btn { background: transparent; border-color: #2c3b58; color: #e6ebf5; }
.noor .is-dark .noor__chip--btn:hover { border-color: #7fe3ff; }
.noor .is-dark .noor__money { color: #ff8fa3; }
.noor .is-dark .noor__see-all { color: #7fe3ff; }
.noor .is-dark .noor__card { background: #111b2d; border-color: #24324d; }
.noor .is-dark .noor__card-price, .noor .is-dark .noor__card-name { color: #fff; }
.noor .is-dark .noor__card-meta { color: #93a1ba; }
.noor .is-dark .noor__typing i { background: #93a1ba; }
.noor .is-dark .noor__voice { color: #cfe0ff; }
.noor .is-dark .noor__composer { background: #0d1524; border-color: #1f2b42; }
.noor .is-dark .noor__input { background: #172236; border-color: #2c3b58; color: #fff; }
.noor .is-dark .noor__input::placeholder { color: #8090ab; }
.noor .is-dark .noor__input:focus { border-color: #7fe3ff; box-shadow: 0 0 0 3px rgba(127, 227, 255, 0.15); }
.noor .is-dark .noor__mic { background: #172236; border-color: #2c3b58; color: #fff; }
.noor .is-dark .noor__details { background: #111b2d; border-color: #1f2b42; }
.noor .is-dark .noor__details strong { color: #fff; }
.noor .is-dark .noor__details input { background: #172236; border-color: #2c3b58; color: #fff; }
.noor .is-dark .noor__confirm { background: #2a1420; border-color: #4a2032; }
.noor .is-dark .noor__confirm span { color: #ffc2cf; }
.noor .is-dark .noor__confirm-no { background: transparent; border-color: #2c3b58; color: #e6ebf5; }

/* ---------- Phones: the panel opens as a sheet from the bottom ---------- */
@media (max-width: 640px) {
    .noor .noor__surface { left: 0; right: 0; top: auto; bottom: 0; width: 100%; max-height: 85vh; height: auto; border-radius: 22px 22px 0 0; animation-name: noorInUp; }
}
@media (prefers-reduced-motion: reduce) {
    .noor__surface, .noor__mic.is-on,
    .noor__dock, .noor__dock *, .noor__dock *::before, .noor__dock *::after, .noor__msg,
    .noor__walker, .noor__walker * { animation: none !important; transition: none !important; }
}
</style>
