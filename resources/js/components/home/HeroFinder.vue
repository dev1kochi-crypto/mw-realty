<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import LocationAutocomplete from '../LocationAutocomplete.vue';
import { useStaticText } from '../../composables/useStaticText';

/**
 * The search part of the home banner for every design except "classic" (which keeps its original
 * form in Home.vue). Each design searches its own way:
 *   cinematic — one bar (Buy / Rent + area) with the admin's popular places as one-tap chips
 *   spotlight — AI first: type what you want and Noor answers; plain area search on request
 *   reveal    — one glass bar whose empty box types example areas by itself
 *   shutters  — a fill-in sentence: "I want to [Buy] a [Villa] with [3] bedrooms in [area]"
 *   pins      — a compact bar (the property-type pins on the photo live in Home.vue)
 *   framed    — a labelled bar (Location · Type · Bedrooms · Budget) with pop-up pickers
 *   rise      — a Noor chat card: a typed greeting, quick replies (purpose, type) and a message box
 * Options (tabs, bedrooms, types, price presets, places) all come from the admin via Home.vue.
 * Emits `search` with { tab, location, place, bedrooms, propertyType, min, max },
 * `ask` (optional text for Noor) and `tour`.
 */
const props = defineProps({
    variant: { type: String, required: true },
    tabs: { type: Array, default: () => [] },
    bedroomOptions: { type: Array, default: () => [] },
    typeOptions: { type: Array, default: () => [] },
    pricePresets: { type: Array, default: () => [] },
    places: { type: Array, default: () => [] },
    assistantName: { type: String, default: 'Noor' },
});
const emit = defineEmits(['search', 'ask', 'tour']);
const { t } = useStaticText();

const tabId = (tab) => `${tab.key}:${tab.value}`;
const state = reactive({ tab: 'listing_type:sale', location: '', place: null, bedrooms: '', propertyType: '', budget: -1 });
const budget = computed(() => props.pricePresets[state.budget] || null);
const labelOf = (list, value) => list.find((o) => o.value === value)?.label || '';

function search(extra = {}) {
    emit('search', {
        tab: state.tab,
        location: state.location,
        place: state.place,
        bedrooms: state.bedrooms,
        propertyType: state.propertyType,
        min: budget.value?.min || 0,
        max: budget.value?.max || 0,
        ...extra,
    });
}

// Icon per property type — matched on the admin's value, a house when nothing fits.
const TYPE_ICONS = [
    [/apart|flat|studio|duplex|hotel/, 'M4 21V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16M16 9h2a2 2 0 0 1 2 2v10M2 21h20M8 7h1M11 7h1M8 11h1M11 11h1M8 15h1M11 15h1'],
    [/pent/, 'M3 10l4 3 5-7 5 7 4-3-2 10H5L3 10z'],
    [/town/, 'M2 21V11l5-4 5 4v10M12 21V11l5-4 5 4v10M2 21h20M6 21v-4h2v4M16 21v-4h2v4'],
    [/villa|house|bungalow|mansion/, 'M3 11l9-7 9 7M5 9.5V21h14V9.5M10 21v-6h4v6'],
    [/plot|land/, 'M3 6l6-3 6 3 6-3v15l-6 3-6-3-6 3V6zM9 3v15M15 6v15'],
    [/office|commercial|shop|retail|ware|showroom|floor/, 'M3 8h18v12H3zM8 8V5a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v3M3 13h18'],
];
const typeIcon = (value) => (TYPE_ICONS.find(([re]) => re.test(String(value).toLowerCase())) || [null, 'M3 11l9-7 9 7M5 9.5V21h14V9.5M10 21v-6h4v6'])[1];
const topTypes = computed(() => props.typeOptions.slice(0, 8));

// --- cinematic: Buy / Rent only (first two tabs)
const barTabs = computed(() => props.tabs.slice(0, 2));
const placeChips = computed(() => props.places.filter(Boolean).slice(0, 6));

// --- spotlight: ask Noor
const prompt = ref('');
const manual = ref(false);
const ideas = computed(() => [
    t('home.hero_finder.ai.idea_1', '2-bed apartment with a sea view'),
    t('home.hero_finder.ai.idea_2', 'Family villa with a garden'),
    t('home.hero_finder.ai.idea_3', 'Off-plan project with a payment plan'),
].filter(Boolean));
function askNoor(text = prompt.value) {
    const q = String(text || '').trim();
    emit('ask', q);
    prompt.value = '';
}

// --- reveal: the search box types example searches while it is empty
const examples = computed(() => [
    t('home.hero_finder.reveal.example_1', 'Downtown Dubai'),
    t('home.hero_finder.reveal.example_2', 'Dubai Marina'),
    t('home.hero_finder.reveal.example_3', 'Palm Jumeirah'),
    t('home.hero_finder.reveal.example_4', 'Dubai Hills Estate'),
].filter(Boolean));
const ghost = ref('');
const searchFocused = ref(false);
let ghostTimer = null;
function runGhost(i = 0, pos = 0, deleting = false) {
    const word = examples.value[i % examples.value.length] || '';
    ghost.value = word.slice(0, pos);
    let next;
    if (!deleting && pos < word.length) next = () => runGhost(i, pos + 1, false);
    else if (!deleting) next = () => runGhost(i, pos, true);
    else if (pos > 0) next = () => runGhost(i, pos - 1, true);
    else next = () => runGhost(i + 1, 0, false);
    const wait = !deleting && pos === word.length ? 1600 : deleting ? 35 : 75;
    ghostTimer = setTimeout(next, wait);
}

// --- shutters: the sentence search (native selects, so phones get their own pickers)
const sentenceTabs = computed(() => props.tabs.map((x) => ({ value: tabId(x), label: x.label })));

// --- rise: Noor types a greeting once the building has risen, then the quick replies show
const RISE_START_MS = 2900;
const greeting = computed(() => t('home.hero_finder.rise.greeting', 'Hi, I’m {name}! Buying or renting — and what kind of home are you after?').replace('{name}', props.assistantName));
const typed = ref('');
const typingDone = ref(false);
let typeTimer = null;
onMounted(() => {
    if (props.variant === 'reveal' && examples.value.length) ghostTimer = setTimeout(() => runGhost(), 3400);
    if (props.variant !== 'rise') return;
    const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    if (reduce) { typed.value = greeting.value; typingDone.value = true; return; }
    let i = 0;
    typeTimer = setTimeout(function tick() {
        typed.value = greeting.value.slice(0, ++i);
        if (i < greeting.value.length) typeTimer = setTimeout(tick, 26);
        else typingDone.value = true;
    }, RISE_START_MS + 500);
});
onBeforeUnmount(() => { clearTimeout(typeTimer); clearTimeout(ghostTimer); });

// --- framed: pop-up pickers
const openCell = ref('');
const toggleCell = (name) => { openCell.value = openCell.value === name ? '' : name; };
function closeCells(e) { if (!e.target.closest?.('.hf-cell')) openCell.value = ''; }
document.addEventListener('click', closeCells);
onBeforeUnmount(() => document.removeEventListener('click', closeCells));
</script>

<template>
    <!-- 2. CINEMATIC — one bar + popular places -->
    <div v-if="variant === 'cinematic'" class="hf hf--cinematic">
        <form class="hf-bar" role="search" @submit.prevent="search()">
            <div class="hf-toggle" role="tablist">
                <button v-for="tab in barTabs" :key="tabId(tab)" type="button" role="tab" :aria-selected="state.tab === tabId(tab)" :class="{ 'is-active': state.tab === tabId(tab) }" @click="state.tab = tabId(tab)">{{ tab.label }}</button>
            </div>
            <label class="hf-input hf-input--grow">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <LocationAutocomplete v-model="state.location" :placeholder="t('home.hero_finder.cinematic.placeholder', 'Search a city, community or project…')" @select="state.place = $event" @enter="search()" />
            </label>
            <button type="submit" class="hf-go">{{ t('home.hero.search.submit', 'Search') }}</button>
        </form>
        <div class="hf-under">
            <div v-if="placeChips.length" class="hf-popular">
                <span>{{ t('home.hero_finder.popular', 'Popular:') }}</span>
                <button v-for="name in placeChips" :key="name" type="button" class="hf-glass" @click="search({ location: name, place: null })">{{ name }}</button>
            </div>
            <div class="hf-assist hf-assist--light">
                <button type="button" @click="emit('ask', '')"><b>✦</b> {{ t('home.hero_finder.ask_short', 'Ask {name}').replace('{name}', assistantName) }}</button>
                <button type="button" @click="emit('tour')">▶ {{ t('home.hero.ai.tour', 'Show me around') }}</button>
            </div>
        </div>
    </div>

    <!-- 3. SPOTLIGHT — AI first -->
    <div v-else-if="variant === 'spotlight'" class="hf hf--spotlight">
        <form class="hf-prompt" @submit.prevent="askNoor()">
            <span class="hf-spark" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="20" height="20"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3z" fill="#fff"/></svg>
            </span>
            <input v-model="prompt" type="text" :placeholder="t('home.hero_finder.ai.placeholder', 'Describe your dream home — area, size, budget…')" :aria-label="t('home.hero_finder.ai.placeholder', 'Describe your dream home — area, size, budget…')">
            <button type="submit" class="hf-go">{{ t('home.hero_finder.ask_short', 'Ask {name}').replace('{name}', assistantName) }}</button>
        </form>
        <div class="hf-ideas">
            <button v-for="idea in ideas" :key="idea" type="button" class="hf-glass" @click="askNoor(idea)">“{{ idea }}”</button>
        </div>
        <div class="hf-manual">
            <button type="button" class="hf-link" :aria-expanded="manual" @click="manual = !manual">{{ manual ? t('home.hero_finder.ai.hide_manual', 'Hide area search') : t('home.hero_finder.ai.manual', 'Prefer to search yourself? Search by area') }}</button>
            <button type="button" class="hf-link" @click="emit('tour')">▶ {{ t('home.hero.ai.tour', 'Show me around') }}</button>
        </div>
        <form v-if="manual" class="hf-bar hf-bar--small" role="search" @submit.prevent="search()">
            <div class="hf-toggle">
                <button v-for="tab in barTabs" :key="tabId(tab)" type="button" :class="{ 'is-active': state.tab === tabId(tab) }" @click="state.tab = tabId(tab)">{{ tab.label }}</button>
            </div>
            <label class="hf-input hf-input--grow">
                <LocationAutocomplete v-model="state.location" :placeholder="t('home.hero_finder.where', 'City, community or project')" @select="state.place = $event" @enter="search()" />
            </label>
            <button type="submit" class="hf-go">{{ t('home.hero.search.submit', 'Search') }}</button>
        </form>
    </div>

    <!-- 8. REVEAL — glass bar that types example areas -->
    <div v-else-if="variant === 'reveal'" class="hf hf--reveal">
        <form class="hf-bar hf-bar--glass" role="search" @submit.prevent="search()">
            <div class="hf-toggle">
                <button v-for="tab in barTabs" :key="tabId(tab)" type="button" :class="{ 'is-active': state.tab === tabId(tab) }" @click="state.tab = tabId(tab)">{{ tab.label }}</button>
            </div>
            <label class="hf-input hf-input--grow hf-input--ghost" @focusin="searchFocused = true" @focusout="searchFocused = false">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <LocationAutocomplete v-model="state.location" :placeholder="searchFocused || !ghost ? t('home.hero_finder.where', 'City, community or project') : ''" @select="state.place = $event" @enter="search()" />
                <span v-if="!state.location && !searchFocused && ghost" class="hf-ghost" aria-hidden="true">{{ t('home.hero_finder.reveal.try', 'Try') }} “{{ ghost }}<i></i>”</span>
            </label>
            <button type="submit" class="hf-go">{{ t('home.hero.search.submit', 'Search') }}</button>
        </form>
        <div class="hf-assist hf-assist--light">
            <button type="button" @click="emit('ask', '')"><b>✦</b> {{ t('home.hero_finder.ask', 'Not sure? Ask {name}').replace('{name}', assistantName) }}</button>
            <button type="button" @click="emit('tour')">▶ {{ t('home.hero.ai.tour', 'Show me around') }}</button>
        </div>
    </div>

    <!-- 9. SHUTTERS — fill-in sentence -->
    <form v-else-if="variant === 'shutters'" class="hf hf--shutters hf-card" role="search" @submit.prevent="search()">
        <div class="hf-sentence-main">
        <p class="hf-sentence">
            <span class="hf-w" style="--w: 0">{{ t('home.hero_finder.shutters.i_want', 'I want to') }}</span>
            <label class="hf-pick" style="--w: 1"><select v-model="state.tab" :aria-label="t('home.hero_finder.steps.purpose', 'Purpose')"><option v-for="o in sentenceTabs" :key="o.value" :value="o.value">{{ o.label }}</option></select></label>
            <span class="hf-w" style="--w: 2">{{ t('home.hero_finder.shutters.a', 'a') }}</span>
            <label class="hf-pick" style="--w: 3"><select v-model="state.propertyType" :aria-label="t('home.hero_finder.type', 'Property type')"><option value="">{{ t('home.hero_finder.shutters.any_home', 'home') }}</option><option v-for="o in typeOptions" :key="o.value" :value="o.value">{{ o.label }}</option></select></label>
            <span class="hf-w" style="--w: 4">{{ t('home.hero_finder.shutters.with', 'with') }}</span>
            <label class="hf-pick" style="--w: 5"><select v-model="state.bedrooms" :aria-label="t('home.hero_finder.steps.bedrooms', 'Bedrooms')"><option value="">{{ t('home.hero_finder.shutters.any_beds', 'any') }}</option><option v-for="o in bedroomOptions" :key="o.value" :value="o.value">{{ o.label }}</option></select></label>
            <span class="hf-w" style="--w: 6">{{ t('home.hero_finder.shutters.bedrooms_in', 'bedrooms in') }}</span>
            <label class="hf-pick hf-pick--place" style="--w: 7"><LocationAutocomplete v-model="state.location" :placeholder="t('home.hero_finder.shutters.anywhere', 'anywhere in the UAE')" @select="state.place = $event" @enter="search()" /></label>
            <span class="hf-w" style="--w: 8">{{ t('home.hero_finder.shutters.for', 'for') }}</span>
            <label class="hf-pick" style="--w: 9"><select v-model.number="state.budget" :aria-label="t('home.hero_finder.budget', 'Budget')"><option :value="-1">{{ t('home.hero_finder.shutters.any_budget', 'any budget') }}</option><option v-for="(p, i) in pricePresets" :key="i" :value="i">{{ p.label }}</option></select></label>
        </p>
        <button type="submit" class="hf-go">{{ t('home.hero_finder.show', 'Show homes') }} <span aria-hidden="true">→</span></button>
        </div>
        <div class="hf-sentence-foot">
            <div class="hf-assist">
                <button type="button" @click="emit('ask', '')"><b>✦</b> {{ t('home.hero_finder.ask', 'Not sure? Ask {name}').replace('{name}', assistantName) }}</button>
                <button type="button" @click="emit('tour')">▶ {{ t('home.hero.ai.tour', 'Show me around') }}</button>
            </div>
        </div>
    </form>

    <!-- 10. PINS — compact bar (pins are on the photo) -->
    <div v-else-if="variant === 'pins'" class="hf hf--pins">
        <form class="hf-bar" role="search" @submit.prevent="search()">
            <div class="hf-toggle">
                <button v-for="tab in barTabs" :key="tabId(tab)" type="button" :class="{ 'is-active': state.tab === tabId(tab) }" @click="state.tab = tabId(tab)">{{ tab.label }}</button>
            </div>
            <label class="hf-input hf-input--grow">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                <LocationAutocomplete v-model="state.location" :placeholder="t('home.hero_finder.where', 'City, community or project')" @select="state.place = $event" @enter="search()" />
            </label>
            <button type="submit" class="hf-go">{{ t('home.hero.search.submit', 'Search') }}</button>
        </form>
        <div class="hf-under">
            <p class="hf-hint"><i></i>{{ t('home.hero_finder.pins.hint', 'Or tap a pin on the photo') }}</p>
            <div class="hf-assist hf-assist--light">
                <button type="button" @click="emit('ask', '')"><b>✦</b> {{ t('home.hero_finder.ask_short', 'Ask {name}').replace('{name}', assistantName) }}</button>
                <button type="button" @click="emit('tour')">▶ {{ t('home.hero.ai.tour', 'Show me around') }}</button>
            </div>
        </div>
    </div>

    <!-- 7. RISE — Noor chat card -->
    <div v-else-if="variant === 'rise'" class="hf hf--rise hf-card">
        <div class="hf-chat-head">
            <span class="hf-avatar" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3z" fill="#fff"/></svg></span>
            <div><strong>{{ assistantName }}</strong><small><i></i>{{ t('home.hero_finder.rise.online', 'AI assistant · online') }}</small></div>
        </div>
        <p class="hf-bubble" aria-live="polite">{{ typed }}<span v-if="!typingDone" class="hf-caret"></span></p>
        <Transition name="hf-fade">
            <div v-if="typingDone" class="hf-replies">
                <div class="hf-reply-row">
                    <button v-for="tab in tabs" :key="tabId(tab)" type="button" class="hf-reply" :class="{ 'is-active': state.tab === tabId(tab) }" @click="state.tab = tabId(tab)">{{ tab.label }}</button>
                </div>
                <div class="hf-reply-row">
                    <button v-for="opt in topTypes.slice(0, 6)" :key="opt.value" type="button" class="hf-reply hf-reply--type" @click="search({ propertyType: opt.value })">
                        <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="typeIcon(opt.value)" /></svg>{{ opt.label }} →
                    </button>
                </div>
            </div>
        </Transition>
        <form class="hf-chat-input" @submit.prevent="askNoor()">
            <input v-model="prompt" type="text" :placeholder="t('home.hero_finder.rise.placeholder', 'Or type it — e.g. 3-bed villa in Dubai Hills under 5M')" :aria-label="t('home.hero_finder.rise.placeholder', 'Or type it — e.g. 3-bed villa in Dubai Hills under 5M')">
            <button type="submit" class="hf-send" :aria-label="t('home.hero_finder.ask_short', 'Ask {name}').replace('{name}', assistantName)">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
            </button>
        </form>
        <button type="button" class="hf-link hf-link--dark" @click="emit('tour')">▶ {{ t('home.hero.ai.tour', 'Show me around') }}</button>
    </div>

    <!-- 5. FRAMED — labelled bar with pop-up pickers -->
    <div v-else-if="variant === 'framed'" class="hf hf--framed hf-card">
        <div class="hf-under-tabs" role="tablist">
            <button v-for="tab in tabs" :key="tabId(tab)" type="button" role="tab" :aria-selected="state.tab === tabId(tab)" :class="{ 'is-active': state.tab === tabId(tab) }" @click="state.tab = tabId(tab)">{{ tab.label }}</button>
        </div>
        <form class="hf-lbar" role="search" @submit.prevent="search()">
            <label class="hf-cell hf-cell--grow">
                <small>{{ t('home.hero_finder.location', 'Location') }}</small>
                <LocationAutocomplete v-model="state.location" :placeholder="t('home.hero_finder.where_short', 'Where to?')" @select="state.place = $event" @enter="search()" />
            </label>
            <div class="hf-cell" :class="{ 'is-open': openCell === 'type' }">
                <button type="button" class="hf-cell-btn" :aria-expanded="openCell === 'type'" @click="toggleCell('type')">
                    <small>{{ t('home.hero_finder.type', 'Property type') }}</small>
                    <strong>{{ labelOf(typeOptions, state.propertyType) || t('home.hero_finder.any', 'Any') }}</strong>
                </button>
                <div v-if="openCell === 'type'" class="hf-pop">
                    <button type="button" :class="{ 'is-active': !state.propertyType }" @click="state.propertyType = ''; openCell = ''">{{ t('home.hero_finder.any', 'Any') }}</button>
                    <button v-for="opt in typeOptions" :key="opt.value" type="button" :class="{ 'is-active': state.propertyType === opt.value }" @click="state.propertyType = opt.value; openCell = ''">
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="typeIcon(opt.value)" /></svg>{{ opt.label }}
                    </button>
                </div>
            </div>
            <div class="hf-cell" :class="{ 'is-open': openCell === 'beds' }">
                <button type="button" class="hf-cell-btn" :aria-expanded="openCell === 'beds'" @click="toggleCell('beds')">
                    <small>{{ t('home.hero_finder.steps.bedrooms', 'Bedrooms') }}</small>
                    <strong>{{ labelOf(bedroomOptions, state.bedrooms) || t('home.hero_finder.any', 'Any') }}</strong>
                </button>
                <div v-if="openCell === 'beds'" class="hf-pop hf-pop--pills">
                    <button type="button" :class="{ 'is-active': !state.bedrooms }" @click="state.bedrooms = ''; openCell = ''">{{ t('home.hero_finder.any', 'Any') }}</button>
                    <button v-for="opt in bedroomOptions" :key="opt.value" type="button" :class="{ 'is-active': state.bedrooms === opt.value }" @click="state.bedrooms = opt.value; openCell = ''">{{ opt.label }}</button>
                </div>
            </div>
            <div class="hf-cell" :class="{ 'is-open': openCell === 'budget' }">
                <button type="button" class="hf-cell-btn" :aria-expanded="openCell === 'budget'" @click="toggleCell('budget')">
                    <small>{{ t('home.hero_finder.budget', 'Budget') }}</small>
                    <strong>{{ budget?.label || t('home.hero_finder.any_budget', 'Any budget') }}</strong>
                </button>
                <div v-if="openCell === 'budget'" class="hf-pop">
                    <button type="button" :class="{ 'is-active': state.budget === -1 }" @click="state.budget = -1; openCell = ''">{{ t('home.hero_finder.any_budget', 'Any budget') }}</button>
                    <button v-for="(p, i) in pricePresets" :key="i" type="button" :class="{ 'is-active': state.budget === i }" @click="state.budget = i; openCell = ''">{{ p.label }}</button>
                </div>
            </div>
            <button type="submit" class="hf-go hf-go--round" :aria-label="t('home.hero.search.submit', 'Search')">
                <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <span>{{ t('home.hero.search.submit', 'Search') }}</span>
            </button>
        </form>
        <div class="hf-assist">
            <button type="button" @click="emit('ask', '')"><b>✦</b> {{ t('home.hero_finder.ask', 'Not sure? Ask {name}').replace('{name}', assistantName) }}</button>
            <button type="button" @click="emit('tour')">▶ {{ t('home.hero.ai.tour', 'Show me around') }}</button>
        </div>
    </div>
</template>

<style>
/* Base: everything is drawn here — the banner's legacy white-text rules are undone per element. */
.hf { font-family: "Plus Jakarta Sans", sans-serif; text-align: left; }
.hf, .hf * { box-sizing: border-box; }
.hf button { font-family: inherit; cursor: pointer; }
.mw-hero .hf-card, .mw-hero .hf-card * { color: #141415; }
.hf-card {
    padding: clamp(18px, 2vw, 28px);
    border-radius: 24px;
    background: #fff;
    box-shadow: 0 34px 80px rgba(8, 16, 32, 0.32);
}
.hf-go {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    flex-shrink: 0;
    height: 52px;
    padding: 0 28px;
    border: 0;
    border-radius: 12px;
    background: linear-gradient(90deg, #c82845 0%, #254272 100%);
    font-weight: 700;
    font-size: 15px;
    box-shadow: 0 10px 22px rgba(36, 67, 115, 0.3);
    transition: transform 0.2s ease, filter 0.2s ease;
}
.mw-hero .hf-go, .mw-hero .hf-go * { color: #fff; }
.hf-go:hover { transform: translateY(-1px); filter: brightness(1.06); }
.hf-input {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
    height: 52px;
    padding: 0 16px;
    border: 1px solid #e3e9f0;
    border-radius: 12px;
    background: #f6f8fb;
}
.mw-hero .hf-input svg { color: #6a6f7a; flex-shrink: 0; }
.hf-input--grow { flex: 1 1 auto; }
.hf-input > div, .hf-input .location-autocomplete { flex: 1 1 auto; min-width: 0; position: relative; }
.mw-hero .hf input[type="text"], .mw-hero .hf input:not([type]) {
    width: 100%;
    min-width: 0;
    border: 0;
    outline: 0;
    background: transparent;
    color: #141415;
    font: 500 15px "Plus Jakarta Sans", sans-serif;
}
.hf-assist { display: flex; flex-wrap: wrap; gap: 6px 22px; margin-top: 16px; }
.hf-assist button { padding: 0; border: 0; background: none; font-size: 13.5px; font-weight: 600; }
.mw-hero .hf-assist button { color: #244373; }
.mw-hero .hf-assist b { color: #c82845; }
.hf-assist button:hover { text-decoration: underline; }

/* ---------- cinematic ---------- */
.hf-bar {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px;
    border-radius: 20px;
    background: #fff;
    box-shadow: 0 30px 70px rgba(0, 0, 0, 0.35);
}
.hf-bar .hf-input { border: 0; background: transparent; }
.hf-toggle { display: inline-flex; flex-shrink: 0; padding: 4px; border-radius: 14px; background: #f1f4f8; }
.hf-toggle button { padding: 0 18px; height: 44px; border: 0; border-radius: 11px; background: transparent; font-weight: 700; font-size: 14px; }
.mw-hero .hf-toggle button { color: #35373c; }
.mw-hero .hf-toggle button.is-active { background: #fff; color: #c82845; box-shadow: 0 4px 12px rgba(8, 16, 32, 0.12); }
.hf-go { height: 52px; }
.hf-under { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px 24px; margin-top: 18px; }
.hf-popular { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.hf-popular > span { font-size: 14px; font-weight: 600; opacity: 0.85; }
.hf-glass {
    padding: 7px 14px;
    border: 1px solid rgba(255, 255, 255, 0.4);
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.14);
    backdrop-filter: blur(10px);
    -webkit-backdrop-filter: blur(10px);
    font-size: 13px;
    font-weight: 600;
    transition: background 0.2s ease;
}
.mw-hero .hf-glass { color: #fff; }
.hf-glass:hover { background: rgba(255, 255, 255, 0.3); }
.hf-assist--light { margin-top: 0; }
.mw-hero .hf-assist--light button, .mw-hero .hf-assist--light b { color: #fff; }

/* ---------- spotlight ---------- */
.hf--spotlight { max-width: 880px; margin: 0 auto; text-align: center; }
.hf-prompt {
    position: relative;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 8px 8px 8px 10px;
    border-radius: 999px;
    background: #fff;
    box-shadow: 0 24px 60px rgba(0, 0, 0, 0.38), 0 0 0 6px rgba(255, 255, 255, 0.14);
}
.hf-spark {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    width: 48px;
    height: 48px;
    border-radius: 50%;
    background: linear-gradient(135deg, #c82845, #244373);
    animation: hfPulse 2.4s ease-in-out infinite;
}
@keyframes hfPulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(200, 40, 69, 0.35); }
    50% { box-shadow: 0 0 0 8px rgba(200, 40, 69, 0); }
}
.hf-prompt input { flex: 1 1 auto; height: 52px; font-size: 16px !important; }
.hf-prompt .hf-go { border-radius: 999px; height: 56px; padding: 0 30px; }
.hf-ideas { display: flex; flex-wrap: wrap; justify-content: center; gap: 8px; margin-top: 18px; }
.hf-manual { display: flex; flex-wrap: wrap; justify-content: center; gap: 8px 26px; margin-top: 16px; }
.hf-link { padding: 0; border: 0; background: none; font-size: 14px; font-weight: 600; text-decoration: underline; text-underline-offset: 4px; }
.mw-hero .hf-link { color: rgba(255, 255, 255, 0.9); }
.hf-bar--small { max-width: 720px; margin: 14px auto 0; }

/* ---------- reveal ---------- */
.hf--reveal { max-width: 900px; }
.hf-bar--glass { background: rgba(255, 255, 255, 0.96); }
.hf-input--ghost { position: relative; }
.hf-ghost { position: absolute; left: 46px; top: 50%; transform: translateY(-50%); pointer-events: none; font-size: 15px; white-space: nowrap; }
.mw-hero .hf-ghost { color: #8a909b; }
.hf-ghost i { display: inline-block; width: 2px; height: 1em; margin: 0 1px; vertical-align: -2px; background: #c82845; animation: hfBlink 0.8s steps(2) infinite; }

/* ---------- shutters: a white card — the fill-in sentence with soft pill blanks, the button beside it, help links in a footer strip ---------- */
.hf--shutters { max-width: 820px; margin: 0 auto; padding: 0 !important; overflow: hidden; border-radius: 20px; border-top: 3px solid transparent; background: linear-gradient(#fff, #fff) padding-box, linear-gradient(90deg, #c82845, #e0a35b, #244373) border-box; }
.hf-sentence-main { display: flex; align-items: center; gap: 18px; padding: 20px 22px; }
.mw-hero .hf-sentence, .hf-sentence { flex: 1 1 auto; display: flex; flex-wrap: wrap; align-items: center; gap: 8px 7px; margin: 0; font-size: clamp(15px, 1.05vw, 17px); font-weight: 500; line-height: 1.4; }
/* a site-wide `* { font-size }` rule would shrink the words — they follow the sentence's size */
.mw-hero .hf-sentence > *, .mw-hero .hf-pick > * { font-size: inherit; }
.mw-hero .hf--shutters .hf-w { color: #475467; }
.hf-w, .hf-pick { animation: hfWord 0.6s cubic-bezier(0.2, 0.9, 0.3, 1.1) calc(2.2s + var(--w) * 0.09s) both; }
@keyframes hfWord { from { opacity: 0; transform: translateY(14px); filter: blur(4px); } to { opacity: 1; transform: none; filter: none; } }
.hf-pick { position: relative; display: inline-flex; align-items: center; }
.mw-hero .hf-pick select, .hf-pick select {
    appearance: none;
    -webkit-appearance: none;
    height: 34px;
    padding: 0 28px 0 12px;
    border: 1px solid #e3e9f0;
    border-radius: 999px;
    background: #f3f6fa url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' width='12' height='12' fill='none' stroke='%23c82845' stroke-width='2.8'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E") no-repeat right 10px center;
    font: inherit;
    font-size: inherit;
    font-weight: 700;
    line-height: 1;
    cursor: pointer;
    transition: border-color 0.2s ease, background-color 0.2s ease;
}
.mw-hero .hf-pick select { color: #244373; }
.mw-hero .hf-pick select option { color: #141415; background: #fff; }
.hf-pick select:hover, .hf-pick select:focus { outline: 0; border-color: #c82845; background-color: #fff; }
.hf-pick--place { min-width: 200px; flex: 1 1 200px; }
.hf-pick--place .mw-loc { width: 100%; }
.mw-hero .hf-pick--place input::placeholder { color: #8fa0b8; }
.mw-hero .hf-pick--place input { height: 34px; padding: 0 14px; border: 1px solid #e3e9f0 !important; border-radius: 999px; background: #f3f6fa; font: 700 clamp(15px, 1.05vw, 17px) "Plus Jakarta Sans", sans-serif !important; color: #244373 !important; }
.mw-hero .hf-pick--place input:focus { outline: 0; border-color: #c82845 !important; background: #fff; }
.hf-sentence-main .hf-go { flex-shrink: 0; align-self: stretch; min-height: 76px; height: auto; padding: 0 22px; border-radius: 16px; font-size: 14px; flex-direction: column; gap: 2px; animation: hfWord 0.6s cubic-bezier(0.2, 0.9, 0.3, 1.1) 3.2s both; }
.hf-sentence-main .hf-go span { font-size: 18px; line-height: 1; }
.hf-sentence-foot { display: flex; align-items: center; padding: 10px 22px; border-top: 1px solid #eef1f5; background: #f8fafc; }
.hf-sentence-foot .hf-assist { margin: 0; }
.hf-sentence-foot .hf-assist button { font-size: 12.5px; }

/* ---------- pins ---------- */
.hf--pins { max-width: 640px; }
.hf-hint { display: flex; align-items: center; gap: 8px; margin: 0; font-size: 14px; font-weight: 600; }
.mw-hero .hf-hint { color: #fff; }
.hf-hint i { width: 10px; height: 10px; border-radius: 50%; background: #ff5a75; box-shadow: 0 0 0 4px rgba(255, 90, 117, 0.3); }

/* ---------- framed ---------- */
.hf--framed { max-width: 1120px; margin: 0 auto; }
.hf-under-tabs { display: flex; flex-wrap: wrap; gap: 26px; margin-bottom: 14px; }
.hf-under-tabs button { padding: 4px 2px 10px; border: 0; border-bottom: 2px solid transparent; background: none; font-size: 15px; font-weight: 600; }
.mw-hero .hf-under-tabs button { color: #6a6f7a; }
.mw-hero .hf-under-tabs button.is-active { border-color: #c82845; color: #141415; }
.hf-lbar {
    display: flex;
    align-items: stretch;
    padding: 6px;
    border: 1px solid #e3e9f0;
    border-radius: 999px;
    background: #fff;
    box-shadow: 0 8px 24px rgba(8, 16, 32, 0.08);
}
.hf-cell { position: relative; display: flex; flex-direction: column; justify-content: center; flex: 1 1 0; min-width: 0; padding: 8px 22px; border-radius: 999px; transition: background 0.2s ease; }
.hf-cell + .hf-cell::before { content: ""; position: absolute; left: 0; top: 22%; bottom: 22%; width: 1px; background: #e6ebf1; }
.hf-cell--grow { flex: 1.5 1 0; }
.hf-cell:hover, .hf-cell.is-open { background: #f3f6fa; }
.hf-cell small { display: block; font-size: 12px; font-weight: 700; letter-spacing: 0.02em; }
.hf-cell strong { display: block; overflow: hidden; font-size: 14.5px; font-weight: 500; text-overflow: ellipsis; white-space: nowrap; }
.mw-hero .hf-cell strong { color: #6a6f7a; }
.hf-cell input { height: 24px; font-size: 14.5px !important; }
.hf-cell-btn { display: block; width: 100%; padding: 0; border: 0; background: none; text-align: left; }
.hf-pop {
    position: absolute;
    z-index: 30;
    left: 0;
    top: calc(100% + 10px);
    display: flex;
    flex-direction: column;
    min-width: 230px;
    max-height: 300px;
    overflow: auto;
    padding: 6px;
    border-radius: 16px;
    background: #fff;
    box-shadow: 0 20px 50px rgba(8, 16, 32, 0.22);
}
.hf-pop button { display: flex; align-items: center; gap: 8px; padding: 10px 12px; border: 0; border-radius: 10px; background: none; font-size: 14px; text-align: left; }
.hf-pop button:hover { background: #f3f6fa; }
.mw-hero .hf-pop button.is-active, .mw-hero .hf-pop button.is-active * { background: #244373; color: #fff; }
.hf-pop--pills { flex-direction: row; flex-wrap: wrap; min-width: 260px; gap: 6px; }
.hf-pop--pills button { justify-content: center; min-width: 48px; border: 1px solid #e3e9f0; border-radius: 999px; }
.hf-go--round { height: auto; min-height: 56px; padding: 0 26px; border-radius: 999px; }

/* ---------- rise ---------- */
.hf--rise { max-width: 640px; }
.hf--rise .hf-bubble { font-size: 16px; }
.hf-chat-head { display: flex; align-items: center; gap: 12px; padding-bottom: 14px; border-bottom: 1px solid #eef1f5; }
.hf-avatar { display: inline-flex; align-items: center; justify-content: center; width: 42px; height: 42px; border-radius: 50%; background: linear-gradient(135deg, #c82845, #244373); box-shadow: 0 6px 16px rgba(200, 40, 69, 0.35); }
.hf-chat-head strong { display: block; font-size: 16px; }
.hf-chat-head small { display: flex; align-items: center; gap: 6px; font-size: 12px; }
.mw-hero .hf-chat-head small { color: #6a6f7a; }
.hf-chat-head small i { width: 7px; height: 7px; border-radius: 50%; background: #22c55e; }
.hf-bubble { min-height: 52px; margin: 16px 0 0; padding: 14px 16px; border-radius: 4px 18px 18px 18px; background: #f1f4f9; font-size: 15px; line-height: 1.5; }
.hf-caret { display: inline-block; width: 2px; height: 1em; margin-left: 2px; vertical-align: -2px; background: #c82845; animation: hfBlink 0.8s steps(2) infinite; }
@keyframes hfBlink { 50% { opacity: 0; } }
.hf-replies { display: flex; flex-direction: column; gap: 8px; margin-top: 12px; }
.hf-reply-row { display: flex; flex-wrap: wrap; gap: 6px; }
.hf-reply { display: inline-flex; align-items: center; gap: 6px; padding: 7px 13px; border: 1px solid #d9e1ec; border-radius: 999px; background: #fff; font-size: 13px; font-weight: 600; transition: border-color 0.2s ease, transform 0.15s ease; }
.mw-hero .hf-reply { color: #244373; }
.hf-reply:hover { transform: translateY(-1px); border-color: #244373; }
.mw-hero .hf-reply.is-active { border-color: #244373; background: #244373; color: #fff; }
.mw-hero .hf-reply--type svg { color: #c82845; }
.hf-chat-input { display: flex; align-items: center; gap: 8px; margin-top: 16px; padding: 6px 6px 6px 16px; border: 1px solid #e3e9f0; border-radius: 999px; background: #f6f8fb; }
.hf-chat-input input { flex: 1 1 auto; height: 40px; font-size: 14px !important; }
.hf-send { display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; width: 42px; height: 42px; border: 0; border-radius: 50%; background: linear-gradient(135deg, #c82845, #244373); }
.mw-hero .hf-send { color: #fff; }
.hf-link--dark { margin-top: 12px; font-size: 13px; }
.mw-hero .hf-link--dark { color: #244373; }
.hf-fade-enter-active { transition: opacity 0.35s ease, transform 0.35s ease; }
.hf-fade-enter-from { opacity: 0; transform: translateY(8px); }

/* ---------- phones: the banner panel is white ---------- */
@media (max-width: 767px) {
    .hf-card { padding: 0; border-radius: 0; box-shadow: none; }
    .hf-bar { flex-wrap: wrap; }
    .hf-bar .hf-go { flex: 1 1 100%; }
    .mw-hero .hf-hint { color: #244373; }
    .mw-hero .hf-sentence { font-size: 15px; }
    .mw-hero .hf-pick--place input { font-size: 15px !important; }
    .hf-sentence-main { flex-direction: column; align-items: stretch; padding: 0; }
    .hf-sentence-main .hf-go { min-height: 48px; flex-direction: row; }
    .hf--shutters { border-top: 0; border-radius: 0; background: none; }
    .hf-sentence-foot { padding: 12px 0 0; background: none; }
    .hf-ghost { left: 44px; font-size: 14px; }
    .hf-bar { box-shadow: 0 10px 30px rgba(8, 16, 32, 0.12); border: 1px solid #e3e9f0; }
    .hf-toggle { flex: 1 1 100%; }
    .hf-toggle button { flex: 1 1 0; }
    .hf-bar .hf-input { flex: 1 1 100%; border: 1px solid #e3e9f0; background: #f6f8fb; }
    .mw-hero .hf-glass { border-color: #e3e9f0; background: #f3f6fa; color: #141415; backdrop-filter: none; }
    .mw-hero .hf-assist--light button { color: #244373; }
    .mw-hero .hf-assist--light b { color: #c82845; }
    .hf-prompt { flex-wrap: wrap; border-radius: 22px; border: 1px solid #e3e9f0; box-shadow: 0 10px 30px rgba(8, 16, 32, 0.12); }
    .hf-prompt input { flex: 1 1 calc(100% - 60px); }
    .hf-prompt .hf-go { flex: 1 1 100%; }
    .mw-hero .hf-link { color: #244373; }
    .hf-lbar { flex-direction: column; border-radius: 20px; }
    .hf-cell { padding: 10px 14px; border-radius: 12px; }
    .hf-cell + .hf-cell::before { left: 14px; right: 14px; top: 0; bottom: auto; width: auto; height: 1px; }
    .hf-go--round { margin-top: 6px; border-radius: 14px; }
    .hf-pop { left: 0; right: 0; min-width: 0; }
    .hf-under-tabs { gap: 18px; }
}
@media (prefers-reduced-motion: reduce) {
    .hf-spark, .hf-w, .hf-pick { animation: none; }
}
</style>
