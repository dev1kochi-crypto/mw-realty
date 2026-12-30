<template>
    <div class="crm-ai" :class="{ 'is-open': open }">
        <!-- Launcher: a round button with the AI robot; a small message pops up beside it with a tip. -->
        <template v-if="!open">
            <transition name="crm-ai-tip">
                <button v-if="!collapsed" type="button" class="crm-ai-tip" @click="toggle(true)" @mouseenter="collapsed = false" @mouseleave="collapse(800)">
                    <span class="crm-ai-tip-name">CRM Assistant</span>
                    <span class="crm-ai-tip-text">{{ hint }}</span>
                </button>
            </transition>
            <button type="button" class="crm-ai-launcher" aria-label="Open the CRM assistant" title="Ask the assistant"
                    @click="toggle(true)" @mouseenter="collapsed = false" @mouseleave="collapse(800)" @focus="collapsed = false" @blur="collapse(0)">
                <CrmBotIcon :size="34" animated sparkle />
                <span class="crm-ai-online" aria-hidden="true"></span>
            </button>
        </template>

        <!-- Panel -->
        <section v-else class="crm-ai-panel" role="dialog" aria-label="CRM assistant">
            <header class="crm-ai-head">
                <span class="crm-ai-head-avatar"><CrmBotIcon :size="26" /><i class="crm-ai-head-dot" aria-hidden="true"></i></span>
                <div class="flex-grow-1 min-w-0">
                    <div class="crm-ai-head-title">CRM Assistant <span class="crm-ai-badge">AI</span></div>
                    <div class="crm-ai-head-sub">Knows every screen · type or talk</div>
                </div>
                <button type="button" class="crm-ai-icon-btn" title="New chat" aria-label="New chat" @click="reset"><i class="fas fa-rotate-left"></i></button>
                <button type="button" class="crm-ai-icon-btn" title="Close" aria-label="Close" @click="toggle(false)"><i class="fas fa-xmark"></i></button>
            </header>

            <div ref="scroller" class="crm-ai-body">
                <div v-if="!messages.length" class="crm-ai-welcome">
                    <div class="crm-ai-welcome-title">Hi {{ firstName }}! 👋</div>
                    <p>Ask how anything works, or tell me where to go — I'll open the screen and show you what to click.</p>
                    <div class="crm-ai-tiles">
                        <button v-for="tile in tiles" :key="tile.text" type="button" class="crm-ai-tile" :style="{ '--tone': tile.tone }" @click="send(tile.text)">
                            <span class="crm-ai-tile-icon"><i class="fas" :class="tile.icon"></i></span><span>{{ tile.text }}</span>
                        </button>
                    </div>
                </div>

                <div v-for="(m, i) in messages" :key="i" class="crm-ai-row" :class="m.role === 'user' ? 'is-user' : 'is-bot'">
                    <span v-if="m.role !== 'user'" class="crm-ai-avatar"><CrmBotIcon :size="18" /></span>
                    <div class="crm-ai-msg">
                        <div class="crm-ai-bubble" v-html="format(m.text)"></div>
                        <button v-if="m.navigate" type="button" class="crm-ai-go" @click="go(m.navigate)">
                            <span class="crm-ai-go-icon"><i class="fas" :class="m.navigate.help ? 'fa-circle-play' : 'fa-arrow-right'"></i></span>
                            <span>{{ m.navigate.title }}<template v-if="m.navigate.help"> · show me how</template></span>
                        </button>
                    </div>
                </div>
                <div v-if="thinking" class="crm-ai-row is-bot">
                    <span class="crm-ai-avatar"><CrmBotIcon :size="18" /></span>
                    <div class="crm-ai-msg"><div class="crm-ai-bubble crm-ai-typing"><span></span><span></span><span></span></div></div>
                </div>
            </div>

            <div v-if="messages.length && !thinking" class="crm-ai-chips">
                <button v-for="tile in pageChips" :key="tile.text" type="button" class="crm-ai-chip" @click="send(tile.text)"><i class="fas fa-lightbulb"></i>{{ tile.text }}</button>
            </div>

            <form class="crm-ai-input" @submit.prevent="send()">
                <div class="crm-ai-field">
                    <button v-if="voiceSupported" type="button" class="crm-ai-mic" :class="{ 'is-live': listening }" :title="listening ? 'Stop' : 'Speak'" :aria-label="listening ? 'Stop' : 'Speak'" @click="toggleVoice">
                        <i class="fas" :class="listening ? 'fa-stop' : 'fa-microphone'"></i>
                    </button>
                    <input ref="field" v-model="draft" type="text" maxlength="1000" :placeholder="listening ? 'Listening…' : 'Ask anything, e.g. how do I add a lead?'" :disabled="thinking">
                </div>
                <button type="submit" class="crm-ai-send" :disabled="!draft.trim() || thinking" aria-label="Send"><i class="fas fa-paper-plane"></i></button>
            </form>
        </section>

        <HelpTour v-if="tour" :guide="tour" @close="tour = null" />
    </div>
</template>

<script setup>
/**
 * The CRM's AI assistant (POST /api/crm/assistant → CrmAssistant): how-to answers from the Help Desk
 * guides, and opening the right screen (optionally with its help tour). Typed or spoken (Grok speech
 * to text, like the website chat). The chat is kept for the browser tab (sessionStorage).
 */
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import http from '../api/http';
import { useSession } from '../composables/useSession';
import { useCrmAssistant } from '../composables/useCrmAssistant';
import { useVoiceRecorder } from '../../composables/useVoiceRecorder';
import HelpTour from './HelpTour.vue';
import CrmBotIcon from './CrmBotIcon.vue';

const STORE = 'crm-ai-chat';
const route = useRoute();
const router = useRouter();
const { user } = useSession();

const saved = JSON.parse(sessionStorage.getItem(STORE) || '{}');
const { open } = useCrmAssistant();
open.value = !!saved.open;
const messages = ref(Array.isArray(saved.messages) ? saved.messages : []);
const draft = ref('');
const thinking = ref(false);
const tour = ref(null);
const scroller = ref(null);
const field = ref(null);

// The launcher shows its label briefly, then shrinks to a small round button so it doesn't cover
// page controls (pagination, table actions) in the corner; hovering opens the label again.
const collapsed = ref(false);
let collapseTimer = null;
function collapse(delay = 5000) {
    clearTimeout(collapseTimer);
    collapseTimer = setTimeout(() => { collapsed.value = true; }, delay);
}
collapse();
watch(() => route.fullPath, () => { if (!open.value) collapse(0); });
onBeforeUnmount(() => clearTimeout(collapseTimer));

const firstName = computed(() => (user.value?.name || '').split(' ')[0] || 'there');

const GENERAL = [
    { text: 'How do I add a new property?', icon: 'fa-building', tone: '#6d5dfc' },
    { text: 'Show me my leads', icon: 'fa-address-book', tone: '#2fa4ff' },
    { text: 'How do follow-ups work?', icon: 'fa-bell', tone: '#f59e0b' },
    { text: 'Where do I set my watermark?', icon: 'fa-stamp', tone: '#10b981' },
];
// Suggestions for the screen they're on (by route meta.nav).
const BY_NAV = {
    dashboard: ['What do these dashboard numbers mean?', 'Show me my leads'],
    leads: ['How do I import leads?', 'How do I assign a lead to an agent?'],
    'follow-ups': ['How do I schedule a follow-up?'],
    properties: ['How do I add a new property?', 'How do I make a cinematic walkthrough?', 'How do I crop photos?'],
    commercial: ['How do I add a commercial listing?'],
    plans: ['Which plan should I pick?'],
    credits: ['What are credits used for?'],
};
const tiles = computed(() => {
    const extra = (BY_NAV[route.meta.nav] || []).map((text) => ({ text, icon: 'fa-lightbulb', tone: '#e2556b' }));
    return [...extra, ...GENERAL].filter((t, i, all) => all.findIndex((x) => x.text === t.text) === i).slice(0, 4);
});
const pageChips = computed(() => tiles.value.slice(0, 3));
const hint = computed(() => tiles.value[0]?.text || 'How do I…?');

watch([open, messages], () => {
    sessionStorage.setItem(STORE, JSON.stringify({ open: open.value, messages: messages.value.slice(-30) }));
}, { deep: true });

function toggle(state) {
    open.value = state;
    if (state) nextTick(() => { field.value?.focus(); scrollDown(); });
}
function reset() {
    stopVoice();
    messages.value = [];
    draft.value = '';
}
function scrollDown() {
    nextTick(() => { if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight; });
}

/** The app's own screens without URL parameters — the server keeps only those on the account's menu. */
function appRoutes() {
    return router.getRoutes()
        .filter((r) => r.name && r.meta?.nav && !r.path.includes(':'))
        .map((r) => ({ name: String(r.name), title: r.meta.title || String(r.name), nav: r.meta.nav, help: r.meta.help || null }));
}

async function send(text = null) {
    const message = (text ?? draft.value).trim();
    if (!message || thinking.value) return;
    draft.value = '';
    const history = messages.value.slice(-10).map((m) => ({ role: m.role, text: m.text }));
    messages.value.push({ role: 'user', text: message });
    thinking.value = true;
    scrollDown();
    try {
        const { data } = await http.post('/assistant', {
            message,
            history,
            page: { name: route.name ? String(route.name) : null, title: route.meta.title || document.title, help: route.meta.help || null },
            routes: appRoutes(),
        });
        messages.value.push({ role: 'model', text: data.reply, navigate: data.navigate || null });
        if (data.navigate) go(data.navigate);
    } catch (e) {
        const msg = e.response?.status === 429 ? 'Too many questions in a row — please wait a minute.' : "Sorry, I couldn't answer just now. Please try again.";
        messages.value.push({ role: 'model', text: msg });
    } finally {
        thinking.value = false;
        scrollDown();
    }
}

async function go(nav) {
    if (nav.route) {
        if (route.name !== nav.route) await router.push({ name: nav.route }).catch(() => {});
        if (nav.help) {
            http.get(`/help/${nav.help}`).then((res) => { tour.value = res.data; }).catch(() => {});
        }
        if (window.innerWidth < 768) open.value = false; // let them see the screen
    } else if (nav.url) {
        window.location.href = nav.url;
    }
}

/** Escaped text with **bold**, `code`, line breaks and simple lists. */
function format(text) {
    const esc = String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const lines = esc.split(/\n/);
    let html = '';
    let list = null;
    for (const raw of lines) {
        const line = raw.trim();
        const item = line.match(/^(?:[-*•]|(\d+)[.)])\s+(.*)$/);
        if (item) {
            const tag = item[1] ? 'ol' : 'ul';
            if (list !== tag) { if (list) html += `</${list}>`; html += `<${tag}>`; list = tag; }
            html += `<li>${item[2]}</li>`;
            continue;
        }
        if (list) { html += `</${list}>`; list = null; }
        if (line) html += `<p>${line}</p>`;
    }
    if (list) html += `</${list}>`;
    return html.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>').replace(/`([^`]+)`/g, '<code>$1</code>');
}

// Voice: record → Grok speech to text (POST /chatbot/transcribe on the site) → send.
const recorder = useVoiceRecorder();
const voiceSupported = recorder.supported;
const listening = ref(false);
let voiceTurn = 0; // goes up on every start and stopVoice(), so a question said before closing is never sent
async function toggleVoice() {
    if (listening.value) { recorder.stop(); return; }
    const mine = ++voiceTurn;
    listening.value = true;
    try {
        const { blob, error } = await recorder.record();
        if (mine !== voiceTurn) return;
        if (error || !blob) {
            if (error === 'not-allowed') messages.value.push({ role: 'model', text: 'Please allow the microphone in your browser to talk to me.' });
            return;
        }
        const text = await recorder.transcribe(blob, 'en', (url, form) => http.post(window.location.origin + url, form));
        if (text && mine === voiceTurn) send(text);
    } catch {
        if (mine === voiceTurn) messages.value.push({ role: 'model', text: "I couldn't hear that — please try again or type your question." });
    } finally {
        if (mine === voiceTurn) listening.value = false;
    }
}
/** Closing the panel or starting a new chat: the mic goes off and what was said is dropped. */
function stopVoice() {
    voiceTurn++;
    recorder.abort();
    listening.value = false;
}
watch(open, (isOpen) => { if (!isOpen) stopVoice(); });
onBeforeUnmount(stopVoice);
</script>

<style scoped>
.crm-ai { position: fixed; right: 18px; bottom: 18px; z-index: 1040; font-family: inherit; }

/* Launcher */
.crm-ai-launcher { position: relative; width: 56px; height: 56px; border: 0; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: radial-gradient(circle at 30% 25%, #8f84ff 0%, #5b4ff5 45%, #2a7dff 100%); box-shadow: 0 12px 28px rgba(20, 28, 60, .32); transition: transform .2s ease, box-shadow .2s ease; animation: crm-ai-in .5s ease both; }
.crm-ai-launcher::before { content: ''; position: absolute; inset: -3px; border-radius: 50%; padding: 3px; background: conic-gradient(from 0deg, transparent 0 55%, #ffd36e 70%, #7fe3ff 85%, transparent 100%); -webkit-mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0); -webkit-mask-composite: xor; mask-composite: exclude; animation: crm-ai-spin 3.2s linear infinite; pointer-events: none; }
.crm-ai-launcher:hover { transform: translateY(-2px); box-shadow: 0 16px 34px rgba(20, 28, 60, .4); }
.crm-ai-online { position: absolute; top: 2px; right: 2px; width: 12px; height: 12px; border-radius: 50%; background: #22c55e; border: 2px solid #fff; animation: crm-ai-online 2s ease-out infinite; }

/* Tip: a small chat message beside the launcher */
.crm-ai-tip { position: absolute; right: 68px; bottom: 6px; display: flex; flex-direction: column; align-items: flex-start; gap: 1px; width: max-content; max-width: 260px; padding: .5rem .8rem; border: 0; border-radius: 14px 14px 4px 14px; background: #fff; text-align: left; box-shadow: 0 10px 26px rgba(20, 28, 60, .16), 0 0 0 1px rgba(79, 70, 229, .06); }
.crm-ai-tip::after { content: ''; position: absolute; right: -5px; bottom: 9px; width: 10px; height: 10px; background: #fff; transform: rotate(45deg); border-radius: 2px; }
.crm-ai-tip-name { font-size: .66rem; font-weight: 800; letter-spacing: .02em; background: linear-gradient(90deg, #5b4ff5, #2fa4ff); -webkit-background-clip: text; background-clip: text; color: transparent; }
.crm-ai-tip-text { font-size: .8rem; font-weight: 600; color: #1f2340; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 240px; }
.crm-ai-tip:hover .crm-ai-tip-text { color: #6d5dfc; }
.crm-ai-tip-enter-active { transition: opacity .25s ease, transform .35s cubic-bezier(.2, .9, .3, 1.3); transform-origin: right bottom; }
.crm-ai-tip-leave-active { transition: opacity .2s ease, transform .2s ease; transform-origin: right bottom; }
.crm-ai-tip-enter-from, .crm-ai-tip-leave-to { opacity: 0; transform: translateX(8px) scale(.92); }

/* Panel */
.crm-ai-panel { width: 380px; max-width: calc(100vw - 24px); height: min(600px, calc(100vh - 100px)); display: flex; flex-direction: column; background: #f6f7fb; border-radius: 22px; box-shadow: 0 26px 64px rgba(20, 28, 60, .28); overflow: hidden; animation: crm-ai-pop .28s cubic-bezier(.2, .9, .3, 1.2) both; }
.crm-ai-head { position: relative; display: flex; align-items: center; gap: .7rem; padding: .9rem 1rem; color: #fff; background: linear-gradient(120deg, #4f46e5 0%, #4f6bff 55%, #2fa4ff 100%); }
.crm-ai-head-avatar { position: relative; width: 40px; height: 40px; flex: none; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: rgba(255, 255, 255, .16); box-shadow: inset 0 0 0 1.5px rgba(255, 255, 255, .35); }
.crm-ai-head-dot { position: absolute; right: 0; bottom: 1px; width: 11px; height: 11px; border-radius: 50%; background: #22c55e; border: 2px solid #4f5df0; }
.crm-ai-head-title { font-weight: 800; font-size: .95rem; display: flex; align-items: center; gap: .4rem; }
.crm-ai-badge { font-size: .58rem; font-weight: 800; padding: .08rem .38rem; border-radius: 6px; background: rgba(255, 255, 255, .22); letter-spacing: .04em; }
.crm-ai-head-sub { font-size: .72rem; opacity: .82; }
.crm-ai-icon-btn { border: 0; background: rgba(255, 255, 255, .14); color: #fff; width: 30px; height: 30px; border-radius: 50%; font-size: .78rem; flex: none; }
.crm-ai-icon-btn:hover { background: rgba(255, 255, 255, .28); }

.crm-ai-body { flex: 1; overflow-y: auto; padding: 1rem .9rem; display: flex; flex-direction: column; gap: .7rem; }
.crm-ai-welcome { padding: .9rem; border-radius: 16px; background: #fff; box-shadow: 0 6px 20px rgba(31, 35, 64, .06); animation: crm-ai-in .35s ease both; }
.crm-ai-welcome-title { font-size: 1.05rem; font-weight: 800; background: linear-gradient(90deg, #5b4ff5, #2fa4ff); -webkit-background-clip: text; background-clip: text; color: transparent; }
.crm-ai-welcome p { font-size: .8rem; color: #5b6070; margin: .2rem 0 .75rem; }
.crm-ai-tiles { display: grid; grid-template-columns: 1fr 1fr; gap: .45rem; }
.crm-ai-tile { display: flex; align-items: center; gap: .5rem; padding: .5rem .6rem; border: 1px solid #edf0f5; border-radius: 12px; background: #fafbfd; text-align: left; font-size: .74rem; font-weight: 700; color: #1f2340; line-height: 1.25; transition: transform .15s, box-shadow .15s, border-color .15s; }
.crm-ai-tile-icon { width: 26px; height: 26px; flex: none; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-size: .72rem; color: var(--tone); background: color-mix(in srgb, var(--tone) 13%, #fff); }
.crm-ai-tile:hover { transform: translateY(-2px); border-color: transparent; box-shadow: 0 8px 18px rgba(31, 35, 64, .1); }

.crm-ai-row { display: flex; align-items: flex-end; gap: .45rem; max-width: 92%; animation: crm-ai-in .25s ease both; }
.crm-ai-row.is-user { align-self: flex-end; }
.crm-ai-avatar { width: 26px; height: 26px; flex: none; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, #6d5dfc, #2fa4ff); }
.crm-ai-msg { display: flex; flex-direction: column; align-items: flex-start; min-width: 0; }
.crm-ai-row.is-user .crm-ai-msg { align-items: flex-end; }
.crm-ai-bubble { padding: .6rem .85rem; border-radius: 16px; font-size: .83rem; line-height: 1.5; }
.crm-ai-row.is-bot .crm-ai-bubble { background: #fff; color: #2a2d3a; border-bottom-left-radius: 5px; box-shadow: 0 2px 10px rgba(31, 35, 64, .06); }
.crm-ai-row.is-user .crm-ai-bubble { background: linear-gradient(120deg, #6d5dfc, #3b8bff); color: #fff; border-bottom-right-radius: 5px; }
.crm-ai-bubble :deep(p) { margin: 0 0 .35rem; }
.crm-ai-bubble :deep(p:last-child) { margin-bottom: 0; }
.crm-ai-bubble :deep(ol), .crm-ai-bubble :deep(ul) { margin: .2rem 0 .35rem; padding-left: 1.15rem; }
.crm-ai-bubble :deep(li) { margin-bottom: .15rem; }
.crm-ai-bubble :deep(strong) { color: #4b3fd6; }
.crm-ai-row.is-user .crm-ai-bubble :deep(strong) { color: #fff; }
.crm-ai-bubble :deep(code) { padding: 0 .3rem; border-radius: 5px; background: #f1f3f8; font-size: .78rem; }
.crm-ai-go { display: inline-flex; align-items: center; gap: .45rem; margin-top: .4rem; padding: .3rem .75rem .3rem .3rem; border: 1px solid #e1defb; border-radius: 999px; background: linear-gradient(90deg, #f3f1ff, #eef7ff); color: #1f2340; font-size: .75rem; font-weight: 700; transition: transform .15s, box-shadow .15s; }
.crm-ai-go-icon { width: 22px; height: 22px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: .62rem; color: #fff; background: linear-gradient(135deg, #6d5dfc, #2fa4ff); }
.crm-ai-go:hover { transform: translateY(-1px); box-shadow: 0 6px 14px rgba(109, 93, 252, .16); }
.crm-ai-typing { display: inline-flex; gap: 4px; padding: .75rem .9rem; }
.crm-ai-typing span { width: 7px; height: 7px; border-radius: 50%; background: #a5a1f5; animation: crm-ai-bounce 1s infinite; }
.crm-ai-typing span:nth-child(2) { animation-delay: .15s; }
.crm-ai-typing span:nth-child(3) { animation-delay: .3s; }

.crm-ai-chips { display: flex; gap: .4rem; overflow-x: auto; padding: .55rem .9rem .1rem; scrollbar-width: none; border-top: 1px solid #eceef5; background: #fff; }
.crm-ai-chip { flex: none; display: inline-flex; align-items: center; gap: .35rem; border: 1px solid #ececf4; background: #f7f8fc; color: #2a2d3a; border-radius: 999px; padding: .3rem .7rem; font-size: .72rem; font-weight: 600; }
.crm-ai-chip i { color: #e0a72c; font-size: .66rem; }
.crm-ai-chip:hover { border-color: #6d5dfc; color: #6d5dfc; background: #f4f2ff; }
.crm-ai-input { display: flex; align-items: center; gap: .45rem; padding: .6rem .8rem .8rem; background: #fff; }
.crm-ai-chips + .crm-ai-input { padding-top: .5rem; }
.crm-ai-field { flex: 1; min-width: 0; display: flex; align-items: center; gap: .2rem; padding: .2rem .3rem .2rem .2rem; border: 1px solid #e3e5ee; border-radius: 999px; background: #f7f8fc; transition: border-color .15s, box-shadow .15s; }
.crm-ai-field:focus-within { border-color: #6d5dfc; background: #fff; box-shadow: 0 0 0 3px rgba(109, 93, 252, .12); }
.crm-ai-field input { flex: 1; min-width: 0; border: 0; background: transparent; padding: .45rem .5rem; font-size: .84rem; outline: none; }
.crm-ai-mic { width: 32px; height: 32px; flex: none; border: 0; border-radius: 50%; background: transparent; color: #6b7094; }
.crm-ai-mic:hover { background: #eef0f6; color: #6d5dfc; }
.crm-ai-mic.is-live { background: #6d5dfc; color: #fff; animation: crm-ai-ping 1.2s infinite; }
.crm-ai-send { width: 40px; height: 40px; flex: none; border: 0; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, #6d5dfc, #2fa4ff); color: #fff; box-shadow: 0 6px 14px rgba(109, 93, 252, .25); }
.crm-ai-send:disabled { opacity: .4; box-shadow: none; }

@keyframes crm-ai-spin { to { transform: rotate(360deg); } }
@keyframes crm-ai-online { 0% { box-shadow: 0 0 0 0 rgba(34, 197, 94, .55); } 100% { box-shadow: 0 0 0 8px rgba(34, 197, 94, 0); } }
@keyframes crm-ai-in { from { opacity: 0; transform: translateY(8px); } }
@keyframes crm-ai-pop { from { opacity: 0; transform: translateY(16px) scale(.96); } }
@keyframes crm-ai-bounce { 50% { transform: translateY(-4px); opacity: .6; } }
@keyframes crm-ai-ping { 0% { box-shadow: 0 0 0 0 rgba(109, 93, 252, .5); } 100% { box-shadow: 0 0 0 12px rgba(109, 93, 252, 0); } }
@media (max-width: 575px) { .crm-ai { right: 12px; bottom: 12px; } .crm-ai-tip { display: none; } }
@media (prefers-reduced-motion: reduce) { .crm-ai *, .crm-ai *::before { animation: none !important; } }
</style>
