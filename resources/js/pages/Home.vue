<script setup>
import CardVideoBadge from '../components/CardVideoBadge.vue';
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useHomePage } from '../composables/useHomePage';
import { useSearchFilters, quickSelect } from '../composables/useSearchFilters';
import LocationAutocomplete from '../components/LocationAutocomplete.vue';
import HeroFinder from '../components/home/HeroFinder.vue';
import { useWishlist } from '../composables/useWishlist';
import CompareToggle from '../components/compare/CompareToggle.vue';
import { useStaticText } from '../composables/useStaticText';
import { useChatbot } from '../composables/useChatbot';
import { useGuide } from '../composables/useGuide';
import { useChatEmbed } from '../composables/useChatEmbed';
import { useCurrency } from '../composables/useCurrency';
import { useLanguages } from '../composables/useLanguages';
import { useRecaptcha } from '../composables/useRecaptcha';
import AdBlock from '../components/AdBlock.vue';
import PhoneInput from '../components/PhoneInput.vue';
import { cloudinaryUrl } from '../utils/cloudinary';
import { contactError as findContactProblem } from '../composables/useContactValidation';
import '../../css/home-hero-designs.css';

// One fetch for the whole page (see routes/api.php -> Api\HomeController) instead of a
// request per section — every section below just reads its own slice of `homePage.value`.
const { homePage, homeLoaded } = useHomePage();
// The sections further down render one task after the top ones: one /api/home reply otherwise
// builds the whole page (and its sliders) in a single long main-thread block on phones.
const restReady = ref(false);
watch(homeLoaded, (loaded) => {
    if (loaded) setTimeout(() => { restReady.value = true; }, 0);
}, { immediate: true });
const { isWishlisted, toggleWishlist } = useWishlist();
// What the Compare button on a home card adds: slug, name and the card's first photo.
function compareItem(card) {
    const first = card.image || card.images?.[0];
    const image = !first || card.image || card.isAbsoluteImage ? first : `/frontend/assets/images/home/${first}`;
    return { slug: card.slug, name: card.name, image };
}
const { t } = useStaticText();
// Prices arrive in AED (price_value) and are shown in the visitor's chosen currency.
const { formatPrice, formatCompact, presetLabel } = useCurrency();
const router = useRouter();
const { selectedLanguage } = useLanguages();
const { getRecaptchaToken } = useRecaptcha();

// "Get in touch" section form — saved as an Enquiry (same endpoint as the /contact page), then
// the visitor lands on the thank-you page.
const contactForm = reactive({ name: '', email: '', phone: '', phone_country_code: '+971', interest: '', message: '' });
const contactSubmitting = ref(false);
const contactError = ref(null);

async function submitContactForm() {
    if (contactSubmitting.value) return;
    contactSubmitting.value = true;
    contactError.value = null;
    const problem = findContactProblem({ ...contactForm, phoneRequired: true });
    if (problem) {
        contactError.value = problem;
        contactSubmitting.value = false;
        return;
    }
    try {
        const recaptcha_token = await getRecaptchaToken('home_contact');
        await window.axios.post('/api/contact', { ...contactForm, source: 'home', recaptcha_token });
        router.push({ path: '/thank-you', state: { thankYou: { type: 'enquiry', name: contactForm.name.trim().split(/\s+/)[0] || '' } } });
    } catch (error) {
        const fieldErrors = error.response?.data?.errors;
        contactError.value = fieldErrors ? Object.values(fieldErrors).flat()[0] : (error.response?.data?.message || t('contact_page.generic_error'));
        contactSubmitting.value = false;
    }
}

const banner = computed(() => homePage.value?.banner || null);
// Cards show at ~400px wide — ask Cloudinary for that size, not the full-width default.
const cardImage = (url) => cloudinaryUrl(url, 800);
const brands = computed(() => homePage.value?.brands || []);
const developments = computed(() => homePage.value?.developments || null);
const premiumProperties = computed(() => homePage.value?.premiumProperties || null);
const luxuryProject = computed(() => homePage.value?.luxury || null);
const whyChooseUsSection = computed(() => homePage.value?.whyChooseUs || null);
const realtyProperty = computed(() => homePage.value?.realty || null);
const communitiesSection = computed(() => homePage.value?.communities || null);
const findPropertiesSection = computed(() => homePage.value?.findProperties || null);
const postPropertySection = computed(() => homePage.value?.postProperty || null);
const popularPlacesSection = computed(() => homePage.value?.popularPlaces || null);
const testimonialsSection = computed(() => homePage.value?.testimonials || null);
const contactInfo = computed(() => homePage.value?.contact || null);

// Phones get a lighter poster (the LCP image) — welcome.blade.php preloads the same file per width.
const heroPoster = window.innerWidth < 768 ? '/frontend/assets/images/home/hero-bg-mobile.jpg' : '/frontend/assets/images/home/hero-bg.jpg';
// Banner design: the switch on the banner itself (remembered in this browser); ?hero=<design> opens one.
const HERO_DESIGNS = [
    { key: 'classic', label: 'Classic' },
    { key: 'cinematic', label: 'Cinematic' },
    { key: 'spotlight', label: 'Spotlight' },
    { key: 'framed', label: 'Framed' },
    { key: 'rise', label: 'Rise (animated)' },
    { key: 'reveal', label: 'Skyline reveal (animated)' },
    { key: 'shutters', label: 'Shutters (animated)' },
    { key: 'pins', label: 'Pin drop (animated)' },
];
const HERO_DESIGN_KEY = 'mw-hero-design';
const isHeroDesign = (key) => HERO_DESIGNS.some((d) => d.key === key);
const heroDesign = ref((() => {
    const asked = new URLSearchParams(window.location.search).get('hero');
    if (isHeroDesign(asked)) return asked;
    try { const saved = localStorage.getItem(HERO_DESIGN_KEY); if (isHeroDesign(saved)) return saved; } catch { /* private mode */ }
    return 'classic';
})());
const designMenuOpen = ref(false);
function pickHeroDesign(key) {
    heroDesign.value = key;
    designMenuOpen.value = false;
    slideIndex.value = 0;
    try { localStorage.setItem(HERO_DESIGN_KEY, key); } catch { /* private mode */ }
    // Back to classic: its dropdowns + price slider are new elements — bind them again.
    if (key === 'classic') refreshLegacyScripts();
}
// A click anywhere else closes the design menu.
function closeDesignMenu(e) { if (!e.target.closest?.('.mw-hero__designs')) designMenuOpen.value = false; }
document.addEventListener('click', closeDesignMenu);
onBeforeUnmount(() => document.removeEventListener('click', closeDesignMenu));
const heroDesignLabel = computed(() => HERO_DESIGNS.find((d) => d.key === heroDesign.value)?.label);
const heroUsesSlides = computed(() => heroDesign.value !== 'classic');
// Each new design has its own photos (public/frontend/assets/images/home/hero; phones get the -m size).
// Classic keeps the CMS banner video.
const HERO_IMG = '/frontend/assets/images/home/hero/';
const heroPhoto = (name) => `${HERO_IMG}${name}${window.innerWidth < 768 ? '-m' : ''}.webp`;
const HERO_PHOTOS = {
    cinematic: [['villa-burj-dusk', 1], ['villa-pool-skyline', 2], ['villa-waterfront-night', 3], ['villa-community-dusk', 4]],
    spotlight: [['villa-sea-sunset']],
    framed: [['living-room-skyline']],
    rise: [['apartment-building']],
    shutters: [['villa-garden-day']],
    pins: [['community-lake']],
};
// Skyline reveal: the Dubai skyline time-lapse, seen through the letters first.
const REVEAL_VIDEO = '/frontend/assets/video/31956-389724705.mp4';
const REVEAL_POSTER = heroPhoto('villa-burj-dusk');
// Cinematic: every photo brings its own headline (CMS › static texts, home.hero_copy.cinematic.slide_N_*).
const CINEMATIC_COPY = {
    1: ['Villas with a *Burj Khalifa* view', 'Private pools, palm gardens and the city skyline at sunset.'],
    2: ['Wake up to the *skyline*', 'Waterfront homes minutes from Downtown Dubai.'],
    3: ['Life on the *waterfront*', 'Infinity pools and sea views across the UAE.'],
    4: ['Communities made for *family life*', 'Green streets, parks and schools close to home.'],
};
const heroSlides = computed(() => (HERO_PHOTOS[heroDesign.value] || []).map(([name, extra]) => {
    const slide = { key: name, image: heroPhoto(name), alt: '' };
    if (heroDesign.value === 'cinematic') {
        slide.line_1 = t(`home.hero_copy.cinematic.slide_${extra}_title`, CINEMATIC_COPY[extra][0]);
        slide.line_2 = t(`home.hero_copy.cinematic.slide_${extra}_sub`, CINEMATIC_COPY[extra][1]);
    }
    return slide;
}));
// Animated designs (rise, reveal, shutters, pins) play an intro; "Play again" replays it.
const ANIMATED = ['rise', 'reveal', 'shutters', 'pins'];
const RISE_FLOORS = 14;
const SHUTTER_PANELS = 9;
const introRun = ref(0);
// Pin drop: one pin per property type (the admin's list), over the community photo.
// A type whose name matches a building in the photo sits on that building; any other type takes a free spot.
const PIN_PLACES = [
    { match: /pent/i, at: [88, 22] },        // top of the tower, right
    { match: /apart|flat/i, at: [84, 50] },  // the tower, right
    { match: /town/i, at: [47, 60] },        // the townhouse row
    { match: /villa/i, at: [60, 65] },       // the larger house at the end of the row
];
const PIN_FREE_SPOTS = [[72, 44], [92, 66], [44, 50]];
const heroPins = computed(() => {
    const places = PIN_PLACES.map((p) => ({ ...p, used: false }));
    const free = [...PIN_FREE_SPOTS];
    const pins = [];
    for (const o of propertyTypeOptions.value) {
        if (pins.length >= 5) break;
        const place = places.find((p) => !p.used && p.match.test(`${o.label} ${o.value}`));
        let at = null;
        if (place) { place.used = true; at = place.at; } else if (free.length) at = free.shift();
        if (at) pins.push({ ...o, x: at[0], y: at[1] });
    }
    return pins;
});
function pinSearch(pin) {
    runHeroSearch({ tab: 'listing_type:sale', location: '', place: null, bedrooms: '', propertyType: pin.value, min: 0, max: 0 });
}
// Pin drop: the photo + pins lean with the pointer (a light 3D tilt).
const tilt = reactive({ x: 0, y: 0 });
function onHeroMove(e) {
    if (heroDesign.value !== 'pins' || reducedMotionPref) return;
    const r = e.currentTarget.getBoundingClientRect();
    tilt.x = ((e.clientX - r.left) / r.width - 0.5) * 2;
    tilt.y = ((e.clientY - r.top) / r.height - 0.5) * 2;
}
const reducedMotionPref = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
const SLIDE_MS = 7000;
const slideIndex = ref(0);
const slideRun = ref(0); // bumps on every change, restarting the progress bar
const slidePaused = ref(false);
const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
const heroSlideNav = computed(() => heroDesign.value === 'cinematic' && heroSlides.value.length > 1);
function goSlide(i) {
    const n = heroSlides.value.length;
    if (!n) return;
    slideIndex.value = (i + n) % n;
    slideRun.value++;
    restartSlideTimer();
}
let slideTimer = null;
function restartSlideTimer() {
    clearTimeout(slideTimer);
    if (!heroSlideNav.value || reducedMotion) return;
    slideTimer = setTimeout(() => {
        if (slideHeld.value || document.hidden) restartSlideTimer();
        else goSlide(slideIndex.value + 1);
    }, SLIDE_MS);
}
watch(heroSlideNav, restartSlideTimer, { immediate: true });
watch(() => heroSlides.value.length, () => { if (slideIndex.value >= heroSlides.value.length) slideIndex.value = 0; });
onBeforeUnmount(() => clearTimeout(slideTimer));
const activeSlide = computed(() => heroSlides.value[slideIndex.value] || null);
// Banner text per design. Classic + cinematic use the CMS banner lines (cinematic: each slide's own);
// the others have their own copy (CMS › static texts, home.hero_copy.*). *Words* in stars are highlighted.
const emParts = (text) => String(text || '').split(/(\*[^*]+\*)/).filter(Boolean).map((x) => (/^\*[^*]+\*$/.test(x) ? { em: true, text: x.slice(1, -1) } : { text: x }));
const heroCopy = computed(() => {
    const d = heroDesign.value;
    if (d === 'classic') return { eyebrow: '', title: emParts(heroLine1.value), sub: heroLine2.value };
    if (d === 'cinematic') {
        return { eyebrow: t('home.hero_copy.cinematic.eyebrow', 'Featured in the UAE'), title: emParts(activeSlide.value?.line_1), sub: activeSlide.value?.line_2 };
    }
    const COPY = {
        spotlight: ['AI property search', 'Just say *what you want*.', 'Tell {name} in your own words — area, size, budget — and get homes that match.'],
        framed: ['Buy · Rent · Invest', 'Live where *you love*', 'Every listing across the UAE, searched in one place.'],
        rise: ['AI home finder', 'Watch your *next home* take shape', 'Tell {name} what you need and get matching homes in seconds.'],
        reveal: ['Dubai, live', 'The city that *never stops* rising', 'Find your place in it — search any area, or just ask {name}.'],
        shutters: ['Open the door', 'Your new home is *one sentence* away', 'Fill in the blanks and we’ll show you every match.'],
        pins: ['Explore communities', 'Pick a pin, *find your street*', 'Tap a pin to browse that home type, or search any area in the UAE.'],
    }[d];
    const tx = (k, i) => t(`home.hero_copy.${d}.${k}`, COPY[i]).replace('{name}', assistantName);
    return { eyebrow: tx('eyebrow', 0), title: emParts(tx('title', 1)), sub: tx('sub', 2) };
});
// Cinematic: each slide brings its own banner's headline.
const heroLine1 = computed(() => banner.value?.line_1 || 'Your Trusted Partner in');
const heroLine2 = computed(() => banner.value?.line_2 || 'Finding the Best Properties');
// Wait for /api/home before picking a video — starting the bundled fallback first downloads two videos.
const heroVideoUrl = computed(() => (homeLoaded.value ? banner.value?.video_url || '/frontend/assets/video/banner.mp4' : ''));
// The video starts empty (poster only) and its first <source> loads by itself — re-creating the
// element then would repaint the hero late. Only a later URL change (language switch) re-mounts it.
const heroVideoKey = ref(0);
watch(heroVideoUrl, (url, previous) => {
    if (previous) heroVideoKey.value++;
});
// The card under the search: the AI assistant is live — ask it (opens the chat) or let it show you around.
const assistantName = window.MW_CHATBOT_NAME || 'Noor';
// Banner AI line: {name} = the assistant's name; words wrapped in *stars* (set in CMS static texts) are highlighted.
const heroAiParts = computed(() => {
    const text = t('home.hero.ai.text', 'Your *dream home* is one message away — just ask {name}');
    // One token per word (highlighted phrases stay whole) so each can animate in turn; spaces kept between.
    const tokens = [];
    text.split(/(\*[^*]+\*|\{name\})/).filter(Boolean).forEach((s) => {
        if (s === '{name}') tokens.push({ kind: 'name', text: assistantName });
        else if (/^\*[^*]+\*$/.test(s)) tokens.push({ kind: 'hl', text: s.slice(1, -1) });
        else s.split(/(\s+)/).filter(Boolean).forEach((w) => tokens.push({ kind: /^\s+$/.test(w) ? 'space' : 'text', text: w }));
    });
    let i = 0;
    return tokens.map((tk) => (tk.kind === 'space' ? tk : { ...tk, i: i++ }));
});
const { open: openAssistant, isOpen: assistantOpen, sendMessage: sendToAssistant } = useChatbot();
const { startTour } = useGuide();
// "Ask AI" turns the banner card into the chat (the same Noor conversation, moved into the card);
// the chat's close button brings the banner back. Phones open the usual chat panel.
const { embedTarget, embedIn, unembed } = useChatEmbed();
const heroChatEl = ref(null);
const heroChatting = computed(() => assistantOpen.value && !!heroChatEl.value && embedTarget.value === heroChatEl.value);
// The slider waits while the pointer is on the banner or the chat is open in it.
const slideHeld = computed(() => slidePaused.value || heroChatting.value);
// Let go: the current slide gets a fresh full turn (its bar restarts too).
watch(slideHeld, (held) => {
    if (held) return;
    slideRun.value++;
    restartSlideTimer();
});
// The banner flips back in when the chat closes.
const heroBack = ref(false);
let heroBackTimer = null;
watch(heroChatting, (on, was) => {
    if (on || !was) return;
    heroBack.value = true;
    clearTimeout(heroBackTimer);
    heroBackTimer = setTimeout(() => { heroBack.value = false; }, 650);
});
function askAssistant() {
    if (window.innerWidth >= 768 && heroChatEl.value) embedIn(heroChatEl.value);
    openAssistant();
}
// Banner designs' "Ask Noor": open the chat in the banner, then send what the visitor typed (if anything).
function askWith(text) {
    askAssistant();
    if (text) nextTick(() => sendToAssistant(text));
}
// Leaving the home page while chatting: the chat carries on in its usual panel.
onBeforeUnmount(() => { if (embedTarget.value === heroChatEl.value) unembed(); });
function assistantTour() {
    startTour(t('assistant_guide.tour_intro', 'Let me show you around.'));
}

// --- Hero search ---
// The banner search has a fixed layout (4 tabs, 4 fields). Only labels and option VALUES come from
// Admin › Filters › Search Filters › Home: dropdown options, tab labels and the price slider's range.
// Until they load (or if a list is empty), each field works on the defaults below.
const { byKey: heroFilter, options: heroOptions } = useSearchFilters('home');
const adminLabel = (key, value, fallback) => heroOptions(key).find((o) => o.value === value)?.label || fallback;
const heroTabs = computed(() => [
    { key: 'listing_type', value: 'sale', label: adminLabel('listing_type', 'sale', t('home.hero.tabs.buy')) },
    { key: 'listing_type', value: 'rent', label: adminLabel('listing_type', 'rent', t('home.hero.tabs.rent')) },
    { key: 'completion_status', value: 'ready', label: adminLabel('completion_status', 'ready', t('home.hero.tabs.ready')) },
    { key: 'completion_status', value: 'off_plan', label: adminLabel('completion_status', 'off_plan', t('home.hero.tabs.off_plan')) },
]);
const DEFAULT_BEDROOMS = ['1', '2', '3', '4', '5+'].map((v) => ({ value: v, label: v }));
const DEFAULT_TYPES = ['apartment', 'villa', 'penthouse', 'townhouse', 'plot', 'office'].map((v) => ({ value: v, label: t(`home.property_types.${v}`) }));
const bedroomOptions = computed(() => (heroOptions('bedrooms').length ? heroOptions('bedrooms') : DEFAULT_BEDROOMS));
const propertyTypeOptions = computed(() => (heroOptions('property_type').length ? heroOptions('property_type') : DEFAULT_TYPES));
const priceFilter = computed(() => heroFilter('price') || { max: 30000000, step: 50000 });
const priceMax = computed(() => priceFilter.value.max || 30000000);
// Quick-select buttons: the admin's (Search Filters › Home › Price), else the built-in ones.
const pricePresets = computed(() => quickSelect(heroFilter('price'), priceMax.value, [
    [0, 500000, 'under_500k'], [500000, 1000000, '500k_1m'], [1000000, 2000000, '1m_2m'],
    [2000000, 5000000, '2m_5m'], [5000000, 10000000, '5m_10m'], [10000000, Infinity, '10m_plus'],
].map(([min, max, key]) => [min, max, t(`home.price_presets.${key}`)]))
    .map(([min, max, baseLabel, top]) => ({
        min,
        max,
        label: presetLabel(min, max, { top, baseLabel, under: t('home.price_presets.under_word', 'Under') }),
    })));

// The selected tab is stored as "key:value" (not the tab object), so it survives heroTabs being
// rebuilt when the admin labels arrive. "Buy" is selected by default.
// `place` is the picked location suggestion (city / community / address), null for free text.
const heroSearch = reactive({ tab: 'listing_type:sale', location: '', place: null, bedrooms: '', propertyType: '' });
const tabId = (tab) => `${tab.key}:${tab.value}`;
// Every section watcher below fires on the same /api/home reply — run the legacy script.js binding
// (all sliders, dropdowns…) once for that render, not once per section.
let refreshQueued = false;
function refreshLegacyScripts() {
    if (refreshQueued) return;
    refreshQueued = true;
    nextTick(() => {
        refreshQueued = false;
        window.MWRealty && window.MWRealty.refresh();
    });
}
// The lower sections mount a task after their data arrived — bind their sliders then.
watch(restReady, (ready) => {
    if (ready) refreshLegacyScripts();
});

const heroPriceMin = ref(null);
const heroPriceMax = ref(null);
// The hero dropdowns + price slider are wired by the legacy script.js; the fields only render once
// the admin filters arrive, so bind them after that (MWRealty.refresh is idempotent for dropdowns).
watch(priceFilter, () => {
    refreshLegacyScripts();
});
// Nothing picked: the admin's hint text for that filter, else the default wording.
const heroBedroomLabel = computed(() => bedroomOptions.value.find((o) => o.value === heroSearch.bedrooms)?.label || heroFilter('bedrooms')?.placeholder || t('home.hero.search.bedroom_label'));
const heroTypeLabel = computed(() => propertyTypeOptions.value.find((o) => o.value === heroSearch.propertyType)?.label || heroFilter('property_type')?.placeholder || t('home.hero.search.property_type_label'));

/**
 * A picked address opens that property; otherwise opens /properties with the hero's choices as
 * filters (same query keys as the listing page) — a picked city/community filters exactly by it.
 */
function submitHeroSearch() {
    // The price slider lives in a script.js-managed dropdown, so read its thumbs directly.
    runHeroSearch({ ...heroSearch, min: Number(heroPriceMin.value?.value || 0), max: Number(heroPriceMax.value?.value || priceMax.value) });
}
/** Every banner design searches through here: { tab, location, place, bedrooms, propertyType, min, max }. */
function runHeroSearch(c) {
    const place = c.place;
    if (['address', 'property'].includes(place?.type) && place.slug) {
        router.push(`/property-details/${place.slug}`);
        return;
    }
    const query = {};
    const [tabKey, tabValue] = c.tab.split(':');
    query[tabKey] = tabValue;
    if (place && (place.type === 'city' || place.type === 'community')) query[place.type] = place.label;
    else if (String(c.location || '').trim()) query.location = String(c.location).trim();
    if (c.bedrooms) query.bedrooms = c.bedrooms;
    if (c.propertyType) query.property_type = c.propertyType;
    const lo = Number(c.min || 0);
    const hi = Number(c.max || priceMax.value);
    if (lo > 0) query.min_price = String(lo);
    if (hi < priceMax.value) query.max_price = String(hi);
    router.push({ path: '/properties', query });
}

const displayLogos = computed(() => brands.value.map((brand) => ({ src: brand.image_url, alt: brand.alt || '' })));

const projectsEyebrow = computed(() => developments.value?.eyebrow || 'UAE developments');
const projectsTitle = computed(() => developments.value?.title || 'Browse New Projects in the UAE');
const projectsButtonLabel = computed(() => developments.value?.button_name || 'View All Properties');

// City tabs: "All" uses the listings already in /api/home; clicking a city asks the API for that
// city's listings (GET /api/home/new-projects?city=) instead of hiding cards from the first 8.
const activeCity = ref('');
const cityProperties = ref(null);
const cityLoading = ref(false);
let cityRequestId = 0;

const projectFilters = computed(() => {
    const cities = developments.value?.cities || [];
    return [
        { filter: 'all', city: '', label: 'All' },
        ...cities.map((city) => ({ filter: slugify(city), city, label: city })),
    ];
});

function selectProjectCity(city) {
    if (city === activeCity.value) return;
    activeCity.value = city;
    if (!city) {
        cityProperties.value = null;
        return;
    }
    const requestId = ++cityRequestId;
    cityLoading.value = true;
    const lang = selectedLanguage.value?.code;
    window.axios.get('/api/home/new-projects', { params: { city, lang } }).then((res) => {
        if (requestId === cityRequestId) cityProperties.value = res.data?.properties || [];
    }).catch(() => {
        if (requestId === cityRequestId) cityProperties.value = [];
    }).finally(() => {
        if (requestId === cityRequestId) cityLoading.value = false;
    });
}

// A language switch reloads /api/home — drop back to "All" so the cards match the new language.
watch(developments, () => {
    cityRequestId++;
    activeCity.value = '';
    cityProperties.value = null;
    cityLoading.value = false;
});

const projectCards = computed(() => {
    const properties = (activeCity.value ? cityProperties.value : developments.value?.properties) || [];
    return properties.map((p) => ({
        id: p.id,
        slug: p.slug,
        images: (p.images || []).map(cardImage),
        images_count: p.images_count,
        isAbsoluteImage: true,
        name: p.name,
        location: p.location,
        beds: p.beds ?? '—',
        baths: p.baths ?? '—',
        area: p.area ?? '—',
        type: p.type,
        price: p.price,
        priceValue: p.price_value,
    }));
});

// Nothing to show until real listings exist — no lorem-ipsum placeholder cards on a live site.
// Based on the "All" listings, so a city tab with no results keeps the section (and its tabs) visible.
const showDevelopments = computed(() => (developments.value?.properties || []).length > 0);

// "View All Properties" carries the chosen city over to the listing page.
const projectsViewAllLink = computed(() => (activeCity.value ? { path: '/properties', query: { location: activeCity.value } } : '/properties'));

function slugify(value) {
    return String(value).toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/(^-|-$)/g, '');
}

// The project cards' photo gallery slider (and the mobile slick carousel) are wired up by the
// legacy assets/js/script.js, which only scans the DOM once — whenever the cards change, the
// freshly rendered elements need that binding run again (window.MWRealty.refresh is idempotent).
// This watcher runs before Vue patches the DOM, so the mobile carousel is torn down first —
// slick moves the cards into its own wrappers, which Vue can't patch.
watch(projectCards, () => {
    const $ = window.jQuery;
    const $slider = $ && $('[data-projects-slider]');
    if ($slider && $slider.hasClass('slick-initialized')) $slider.slick('unslick');
    refreshLegacyScripts();
});

const premiumEyebrow = computed(() => premiumProperties.value?.eyebrow || 'Exclusive selection');
const premiumTitle = computed(() => premiumProperties.value?.title || 'Premium Properties');
const premiumDescription = computed(() => premiumProperties.value?.description || 'A highlight of exclusive listings from our premium customers — featured homes selected for exceptional location, quality, and investment value.');
const premiumButtonLabel = computed(() => premiumProperties.value?.button_name || 'View More Details');
const premiumButtonUrl = computed(() => premiumProperties.value?.button_url || '#');

const highlightCards = computed(() => {
    const properties = premiumProperties.value?.properties || [];
    return properties.map((p) => ({
        id: p.id,
        slug: p.slug,
        images: (p.images || []).map(cardImage),
        images_count: p.images_count,
        isAbsoluteImage: true,
        name: p.name,
        location: p.location,
        beds: p.beds,
        baths: p.baths,
        area: p.area,
        price: p.price,
        priceValue: p.price_value,
    }));
});

// Nothing to show until at least one property is marked Featured — no placeholder villas.
const showPremiumProperties = computed(() => highlightCards.value.length > 0);

watch(highlightCards, () => {
    refreshLegacyScripts();
});

const postPropertyEyebrow = computed(() => postPropertySection.value?.eyebrow || 'List with MW Realty');
const postPropertyTitle = computed(() => postPropertySection.value?.title || 'Post your property in 3 simple steps');
const postPropertyDescription = computed(() => postPropertySection.value?.description || '');
const postPropertyButtonText = computed(() => postPropertySection.value?.button_text || 'Start listing');
const postPropertyButtonUrl = computed(() => postPropertySection.value?.button_url || '#contact');
const postPropertyImageUrl = computed(() => postPropertySection.value?.image_url || '/frontend/assets/images/home/post-property.jpg');
const postPropertyImageAlt = computed(() => postPropertySection.value?.image_alt || 'Aerial view of a UAE waterfront residential community');

const postPropertySteps = computed(() => {
    const steps = postPropertySection.value?.steps || [];
    return steps.map((s) => ({
        index: s.index,
        iconSrc: s.icon_url,
        title: s.title,
        text: s.description,
    }));
});

const postPropertyBadge = computed(() => `${postPropertySteps.value.length} easy step${postPropertySteps.value.length === 1 ? '' : 's'}`);

// Nothing to show until the admin has added at least one real step — no placeholder steps.
const showPostProperty = computed(() => postPropertySteps.value.length > 0);

const popularPlacesEyebrow = computed(() => popularPlacesSection.value?.eyebrow || 'In-demand cities');
const popularPlacesTitle = computed(() => popularPlacesSection.value?.title || 'Most Popular Properties Places');

const popularPlaces = computed(() => {
    const places = popularPlacesSection.value?.places || [];
    // Each card opens the listing page filtered to that place (free-text location match, so an
    // admin label like "Sharja" still finds "Sharjah" listings).
    return places.map((p) => ({
        imageSrc: cardImage(p.image_url),
        name: p.name,
        to: { path: '/properties', query: p.name ? { location: p.name } : {} },
    }));
});

// Nothing to show until the admin has added at least one real place — no placeholder cities.
// Popular places' names — the cinematic banner offers them as one-tap searches.
const heroPlaceNames = computed(() => (popularPlacesSection.value?.places || []).map((p) => p.name).filter(Boolean));
const showPopularPlaces = computed(() => popularPlaces.value.length > 0);

watch(popularPlaces, () => {
    refreshLegacyScripts();
});

// --- Luxury Project ---
const luxuryEyebrow = computed(() => luxuryProject.value?.eyebrow || 'Signature collection');
const luxuryTitle = computed(() => luxuryProject.value?.title || 'Luxury Project');
const luxuryDescription = computed(() => luxuryProject.value?.description || '');
const luxuryButtonText = computed(() => luxuryProject.value?.button_text || 'View More Details');
const luxuryButtonUrl = computed(() => luxuryProject.value?.button_url || '#');
const luxuryCards = computed(() => {
    const properties = luxuryProject.value?.properties || [];
    return properties.map((p) => ({
        id: p.id,
        slug: p.slug,
        image: cardImage(p.images?.[0]),
        villa: String(p.type || '').toLowerCase().includes('villa'),
        name: p.name,
        location: p.location,
        stat1: p.stat1,
        stat2: p.stat2,
        area: p.area,
        price: p.price,
        priceValue: p.price_value,
    }));
});
const showLuxury = computed(() => luxuryCards.value.length > 0);

// Luxury / Realty cards open their property's detail page. Handled on the slider container
// (not per card) because slick's infinite mode clones the cards, and clones have no Vue
// listeners — they do keep data-property-slug. The save/contact buttons and links keep their
// own behaviour.
function openPropertyCard(event) {
    if (event.target.closest('button, a')) return;
    const slug = event.target.closest('[data-property-slug]')?.getAttribute('data-property-slug');
    if (slug) router.push(`/property-details/${slug}`);
}

// --- Why Choose Us ---
const whyChooseUsEyebrow = computed(() => whyChooseUsSection.value?.eyebrow || 'The MW advantage');
const whyChooseUsTitle = computed(() => whyChooseUsSection.value?.title || 'Why Choose Us');
const whyChooseUsImage = computed(() => whyChooseUsSection.value?.image_url || '/frontend/assets/images/home/why-choose-us.png');
const whyChooseUsImageAlt = computed(() => whyChooseUsSection.value?.image_alt || 'Luxury residential tower developed by MW Realty');
const whyChooseUsItems = computed(() => (whyChooseUsSection.value?.items || []).map((item) => ({
    icon: item.icon_url,
    title: item.title,
    description: item.description,
})));
const showWhyChooseUs = computed(() => whyChooseUsItems.value.length > 0);

// --- Realty Property ---
const realtyEyebrow = computed(() => realtyProperty.value?.eyebrow || 'On-market homes');
const realtyTitle = computed(() => realtyProperty.value?.title || 'Realty Property');
const realtyDescription = computed(() => realtyProperty.value?.description || '');
const realtyButtonText = computed(() => realtyProperty.value?.button_text || 'View More Details');
const realtyButtonUrl = computed(() => realtyProperty.value?.button_url || '#');
const realtyCards = computed(() => {
    const properties = realtyProperty.value?.properties || [];
    return properties.map((p) => ({
        id: p.id,
        slug: p.slug,
        image: cardImage(p.image),
        name: p.name,
        location: p.location,
        beds: p.beds,
        baths: p.baths,
        area: p.area,
        price: p.price,
        priceValue: p.price_value,
    }));
});
const showRealty = computed(() => realtyCards.value.length > 0);

// --- Communities ---
const communityFilters = computed(() => [
    { filter: 'for-sale', label: t('home.communities_filters.for_sale'), active: true },
    { filter: 'for-rent', label: t('home.communities_filters.for_rent') },
    { filter: 'off-plan', label: t('home.communities_filters.off_plan') },
]);
const communitiesEyebrow = computed(() => communitiesSection.value?.eyebrow || 'Neighbourhood living');
const communitiesTitle = computed(() => communitiesSection.value?.title || 'Popular Properties in Dubai Communities');
const communitiesColumns = computed(() => {
    const items = communitiesSection.value?.items || [];
    const columnCount = 4;
    const columns = Array.from({ length: columnCount }, () => []);
    items.forEach((item, i) => {
        columns[i % columnCount].push({ icon: item.icon_url, name: item.name });
    });
    return columns.filter((col) => col.length);
});
const showCommunities = computed(() => (communitiesSection.value?.items || []).length > 0);

// A community row opens the listing page filtered to that community + the active tab
// (For Sale / For Rent / Off Plan). Handled on the panels wrapper because script.js clones the
// For Sale grid into the For Rent / Off Plan panels, and those clones have no Vue listeners.
const COMMUNITY_TAB_QUERY = {
    'for-sale': { listing_type: 'sale' },
    'for-rent': { listing_type: 'rent' },
    'off-plan': { completion_status: 'off_plan' },
};
function openCommunity(event) {
    const row = event.target.closest('[data-community]');
    if (!row) return;
    event.preventDefault();
    const tab = row.closest('[data-category]')?.getAttribute('data-category');
    router.push({
        path: '/properties',
        query: { ...(COMMUNITY_TAB_QUERY[tab] || COMMUNITY_TAB_QUERY['for-sale']), location: row.getAttribute('data-community') },
    });
}

// --- Find Properties ---
const findPropertiesModifiers = ['penthouse-1', 'villa', 'penthouse-2', 'plot'];
const findPropertiesEyebrow = computed(() => findPropertiesSection.value?.eyebrow || 'Browse by type');
const findPropertiesTitle = computed(() => findPropertiesSection.value?.title || 'Find Properties');
const findPropertiesCards = computed(() => {
    const items = findPropertiesSection.value?.items || [];
    return items.map((item, i) => ({
        modifier: findPropertiesModifiers[i % findPropertiesModifiers.length],
        image: cardImage(item.image_url),
        type: item.title,
        // Each card is a shortcut into the listing page pre-filtered to its property type.
        link: item.property_type ? { path: '/properties', query: { property_type: item.property_type } } : '/properties',
        count: `${item.count} ${item.count === 1 ? 'property' : 'properties'}`,
    }));
});
const showFindProperties = computed(() => findPropertiesCards.value.length > 0);

// --- Testimonials ---
const testimonialsEyebrow = computed(() => testimonialsSection.value?.eyebrow || 'From our clients');
const testimonialsTitle = computed(() => testimonialsSection.value?.title || 'Why Our Clients Trust Us');
const testimonialsDescription = computed(() => testimonialsSection.value?.description || 'Discover what our customers are saying about their experiences.');
const testimonials = computed(() => testimonialsSection.value?.items || []);
const showTestimonials = computed(() => testimonials.value.length > 0);

// The Luxury/Realty/Testimonials sliders are wired up by the legacy assets/js/script.js,
// which only scans the DOM once — once real data replaces the placeholder cards, the freshly
// rendered elements need that binding run again (window.MWRealty.refresh is idempotent).
watch([luxuryCards, realtyCards, testimonials], () => {
    refreshLegacyScripts();
});

// --- Contact ---
const contactEyebrow = computed(() => contactInfo.value?.eyebrow || t('home.contact.eyebrow_default'));
const contactHeading = computed(() => contactInfo.value?.title || t('home.contact.heading_default'));
const contactText = computed(() => contactInfo.value?.description || 'Experience hassle-free property management, expertly handled by professionals who understand your unique requirements.');
const contactAddress = computed(() => contactInfo.value?.address || 'Office No: 703 - Churchill Tower Business Bay - Dubai, UAE');
const contactTollFree = computed(() => contactInfo.value?.toll_free || '800644489');
const contactWhatsapp = computed(() => contactInfo.value?.whatsapp_number || '971585899990');
const contactEmail = computed(() => contactInfo.value?.email || 'info@mightywarnersrealty.com');
</script>

<template>
    <main :style="restReady ? null : { minHeight: '100vh' }">
        <!-- Banner design (CMS › Home Banners › Banner Design; ?hero=<design> previews one): classic is the
             original video + glass card; the others restyle the same title / tabs / search / AI line. -->
        <section class="mw-hero" :class="`mw-hero--${heroDesign}`" @mouseenter="slidePaused = true" @mouseleave="slidePaused = false; tilt.x = 0; tilt.y = 0" @mousemove="onHeroMove">
            <video v-if="!heroUsesSlides" :key="heroVideoKey" class="mw-hero__video" autoplay muted loop playsinline :poster="heroPoster" aria-hidden="true">
                <source v-if="heroVideoUrl" :src="heroVideoUrl" type="video/mp4">
            </video>
            <!-- New designs: their own photos / video and intro animations. -->
            <div v-else :key="ANIMATED.includes(heroDesign) ? `${heroDesign}-${introRun}` : heroDesign" class="mw-hero__media" aria-hidden="true" :style="heroDesign === 'pins' ? { '--tx': tilt.x, '--ty': tilt.y } : null">
                <!-- Rise: a blueprint of the building, then its floors stack up one by one. -->
                <div v-if="heroDesign === 'rise'" class="mw-rise" :style="{ '--floors': RISE_FLOORS }">
                    <img class="mw-rise__blueprint" :src="heroSlides[0].image" alt="">
                    <i class="mw-rise__grid"></i>
                    <img v-for="n in RISE_FLOORS" :key="n" class="mw-rise__floor" :src="heroSlides[0].image" alt="" :style="{ '--f': n - 1 }">
                    <i class="mw-rise__laser"></i>
                    <i class="mw-rise__flash"></i>
                </div>
                <!-- Skyline reveal: the video plays inside giant letters, then the camera flies through them. -->
                <div v-else-if="heroDesign === 'reveal'" class="mw-reveal">
                    <video class="mw-reveal__video" autoplay muted loop playsinline :poster="REVEAL_POSTER"><source :src="REVEAL_VIDEO" type="video/mp4"></video>
                    <div class="mw-reveal__mask"><span>{{ t('home.hero_copy.reveal.mask_word', 'DUBAI') }}</span></div>
                </div>
                <!-- Shutters: the photo opens like window blinds, panel by panel. -->
                <div v-else-if="heroDesign === 'shutters'" class="mw-shutters" :style="{ '--n': SHUTTER_PANELS }">
                    <img class="mw-shutters__base" :src="heroSlides[0].image" alt="">
                    <div v-for="i in SHUTTER_PANELS" :key="i" class="mw-shutters__panel" :style="{ '--i': i - 1 }"><img :src="heroSlides[0].image" alt=""></div>
                    <i class="mw-shutters__sun"></i>
                </div>
                <!-- Pin drop: the photo, leaning with the pointer. -->
                <div v-else-if="heroDesign === 'pins'" class="mw-pinsbg"><img :src="heroSlides[0].image" alt=""></div>
                <template v-else>
                    <div v-for="(slide, i) in heroSlides" :key="slide.key" class="mw-hero__slide" :class="{ 'is-active': i === slideIndex }" :style="{ '--n': i }">
                        <img :src="slide.image" :alt="slide.alt" :loading="i === 0 ? 'eager' : 'lazy'" decoding="async">
                    </div>
                </template>
            </div>
            <!-- Pin drop: one pin per property type; tapping one searches it. -->
            <div v-if="heroDesign === 'pins'" :key="`pins-${introRun}`" class="mw-pins" :style="{ '--tx': tilt.x, '--ty': tilt.y }">
                <button v-for="(pin, i) in heroPins" :key="pin.value" type="button" class="mw-pin" :style="{ left: `${pin.x}%`, top: `${pin.y}%`, '--d': i }" @click="pinSearch(pin)">
                    <span class="mw-pin__label">{{ pin.label }} <b>→</b></span>
                    <i class="mw-pin__dot"></i>
                </button>
            </div>
            <div class="container-ctn mw-hero__inner">
                <div class="mw-hero__stage">
                <!-- The chat (NoorShell) is placed here while it is open from "Ask AI". -->
                <div ref="heroChatEl" class="mw-hero__chat" :class="{ 'is-on': heroChatting }"></div>
                <div class="mw-hero__panel" :class="{ 'is-chatting': heroChatting, 'is-back': heroBack }" :aria-hidden="heroChatting ? 'true' : null">
                    <div class="mw-hero__head" :key="heroDesign === 'cinematic' ? `slide-${slideIndex}` : `head-${heroDesign}-${introRun}`">
                        <p v-if="heroCopy.eyebrow" class="mw-hero__eyebrow"><i aria-hidden="true"></i>{{ heroCopy.eyebrow }}</p>
                        <h1 class="mw-hero__title"><template v-for="(part, k) in heroCopy.title" :key="k"><span v-if="part.em" class="mw-hero__em">{{ part.text }}</span><template v-else>{{ part.text }}</template></template></h1>
                        <p class="mw-hero__subtitle">{{ heroCopy.sub }}</p>
                    </div>

                    <!-- The other designs search their own way (components/home/HeroFinder.vue). -->
                    <HeroFinder v-if="heroDesign !== 'classic'" :key="ANIMATED.includes(heroDesign) ? `${heroDesign}-${introRun}` : heroDesign" :variant="heroDesign" :tabs="heroTabs" :bedroom-options="bedroomOptions" :type-options="propertyTypeOptions" :price-presets="pricePresets" :places="heroPlaceNames" :assistant-name="assistantName" v-ai-guide="{ key: 'home-search', order: 12, label: t('assistant_guide.targets.home_search', 'Then type an area or project, pick bedrooms, budget and property type, and press Search. Or just tell me — I’ll do it for you.') }" @search="runHeroSearch" @ask="askWith" @tour="assistantTour" />
                    <div v-else class="mw-hero__box">
                    <div class="mw-hero__tabs" v-ai-guide="{ key: 'home-tabs', order: 10, label: t('assistant_guide.targets.home_tabs', 'First choose what you want: Buy, Rent, Ready to move in, or Off-Plan (still being built).') }" role="tablist" :aria-label="t('home.hero.tabs_aria_label')">
                        <button v-for="tab in heroTabs" :key="tabId(tab)" type="button" class="mw-hero__tab" :class="{ 'is-active': heroSearch.tab === tabId(tab) }" data-tab role="tab" :aria-selected="heroSearch.tab === tabId(tab)" @click="heroSearch.tab = tabId(tab)">{{ tab.label }}</button>
                    </div>

                    <form class="mw-hero__search" v-ai-guide="{ key: 'home-search', order: 12, label: t('assistant_guide.targets.home_search', 'Then type an area or project, pick bedrooms, budget and property type, and press Search. Or just tell me — I’ll do it for you.') }" id="search" role="search" @submit.prevent="submitHeroSearch">
                        <label class="mw-hero__field">
                            <img src="/frontend/assets/images/icons/location.svg" alt="">
                            <LocationAutocomplete v-model="heroSearch.location" name="location" :placeholder="t('home.hero.search.location_placeholder')" @select="heroSearch.place = $event" @enter="submitHeroSearch" />
                        </label>
                        <div class="mw-hero__field mw-hero__field--select mw-dropdown" data-dropdown data-dropdown-trigger tabindex="0" role="button" aria-haspopup="listbox">
                            <img src="/frontend/assets/images/icons/bed.svg" alt="">
                            <span data-dropdown-label data-dropdown-label-reactive>{{ heroBedroomLabel }}</span>
                            <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" class="mw-hero__field-chevron">
                            <ul class="mw-dropdown__menu" data-dropdown-menu>
                                <li><button type="button" data-dropdown-option :class="{ 'is-selected': !heroSearch.bedrooms }" @click="heroSearch.bedrooms = ''">{{ t('home.hero.search.bedroom_label') }}</button></li>
                                <li v-for="opt in bedroomOptions" :key="opt.value"><button type="button" data-dropdown-option :class="{ 'is-selected': heroSearch.bedrooms === opt.value }" :data-value="opt.value" @click="heroSearch.bedrooms = opt.value">{{ opt.label }}</button></li>
                            </ul>
                        </div>
                        <div class="mw-hero__field mw-hero__field--select mw-hero__price mw-dropdown" data-dropdown>
                            <button type="button" class="mw-hero__price-trigger" data-dropdown-trigger aria-haspopup="dialog">
                                <img src="/frontend/assets/images/icons/tag-price.svg" alt="">
                                <span data-dropdown-label>{{ t('home.hero.search.price_range_label') }}</span>
                                <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" class="mw-hero__field-chevron">
                            </button>
                            <div class="mw-dropdown__menu mw-hero__price-panel" data-dropdown-menu>
                                <div class="mw-hero__price-readout">
                                    <label class="mw-hero__price-input">
                                        <span>{{ t('home.hero.price.min_label') }}</span>
                                        <input type="text" inputmode="decimal" data-price-min-input :aria-label="t('home.hero.price.min_aria')" :value.attr="formatCompact(0)">
                                    </label>
                                    <label class="mw-hero__price-input">
                                        <span>{{ t('home.hero.price.max_label') }}</span>
                                        <input type="text" inputmode="decimal" data-price-max-input :aria-label="t('home.hero.price.max_aria')" :value.attr="formatCompact(priceMax)">
                                    </label>
                                </div>
                                <div class="mw-hero__price-slider" data-price-slider>
                                    <div class="mw-hero__price-track"></div>
                                    <div class="mw-hero__price-fill" data-price-range></div>
                                    <input ref="heroPriceMin" type="range" name="min_price" min="0" :max="priceMax" :step="priceFilter.step || 50000" value="0" data-price-min :aria-label="t('home.hero.price.min_aria')">
                                    <input ref="heroPriceMax" type="range" name="max_price" min="0" :max="priceMax" :step="priceFilter.step || 50000" :value.attr="priceMax" data-price-max :aria-label="t('home.hero.price.max_aria')">
                                </div>
                                <p class="mw-hero__price-presets-title">{{ t('home.hero.price.quick_select') }}</p>
                                <div class="mw-hero__price-presets">
                                    <button v-for="preset in pricePresets" :key="`${preset.min}-${preset.max}`" type="button" data-price-preset :data-min="preset.min" :data-max="preset.max">{{ preset.label }}</button>
                                </div>
                            </div>
                        </div>
                        <div class="mw-hero__field mw-hero__field--select mw-dropdown" data-dropdown data-dropdown-trigger tabindex="0" role="button" aria-haspopup="listbox">
                            <img src="/frontend/assets/images/icons/building.svg" alt="">
                            <span data-dropdown-label data-dropdown-label-reactive>{{ heroTypeLabel }}</span>
                            <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" class="mw-hero__field-chevron">
                            <ul class="mw-dropdown__menu" data-dropdown-menu>
                                <li><button type="button" data-dropdown-option :class="{ 'is-selected': !heroSearch.propertyType }" @click="heroSearch.propertyType = ''">{{ t('home.hero.search.property_type_label') }}</button></li>
                                <li v-for="opt in propertyTypeOptions" :key="opt.value"><button type="button" data-dropdown-option :class="{ 'is-selected': heroSearch.propertyType === opt.value }" @click="heroSearch.propertyType = opt.value">{{ opt.label }}</button></li>
                            </ul>
                        </div>
                        <button type="submit" class="mw-hero__submit">{{ t('home.hero.search.submit') }}</button>
                    </form>

                    <div class="mw-hero__ai" v-ai-guide="{ key: 'home-ai', order: 14, label: t('assistant_guide.targets.home_ai', 'Your AI assistant: ask it anything, or let it show you around the website.') }">
                        <p class="mw-hero__ai-note">
                            <span class="mw-hero__ai-spark" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M10 3.5l1.6 4.4a3 3 0 0 0 1.8 1.8L17.8 11.3l-4.4 1.6a3 3 0 0 0-1.8 1.8L10 19.1l-1.6-4.4a3 3 0 0 0-1.8-1.8L2.2 11.3l4.4-1.6a3 3 0 0 0 1.8-1.8L10 3.5z" fill="#fff"/><path d="M18.5 2.5l.7 1.8a1.3 1.3 0 0 0 .8.8l1.8.7-1.8.7a1.3 1.3 0 0 0-.8.8l-.7 1.8-.7-1.8a1.3 1.3 0 0 0-.8-.8L15.2 5.8l1.8-.7a1.3 1.3 0 0 0 .8-.8l.7-1.8z" fill="#ffd36e"/></svg>
                            </span>
                            <span class="mw-hero__ai-text">
                                <template v-for="(part, k) in heroAiParts" :key="k"><template v-if="part.kind === 'space'">{{ ' ' }}</template><span v-else class="mw-hero__ai-w" :class="{ 'is-name': part.kind === 'name' }" :style="{ '--i': part.i }"><strong v-if="part.kind === 'name'" class="mw-hero__ai-name">{{ part.text }}</strong><span v-else-if="part.kind === 'hl'" class="mw-hero__ai-hl">{{ part.text }}</span><template v-else>{{ part.text }}</template></span></template>
                            </span>
                        </p>
                        <div class="mw-hero__ai-actions">
                            <button type="button" class="mw-hero__ai-ask" @click="askAssistant">
                                <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3z" fill="#fff"/></svg>
                                {{ t('home.hero.ai.ask', 'Ask AI') }}
                            </button>
                            <button type="button" class="mw-hero__guide mw-hero__ai-tour" @click="assistantTour">
                                <span>
                                    <img src="/frontend/assets/images/icons/play.svg" alt="" width="22" height="22">
                                    {{ t('home.hero.ai.tour', 'Show me around') }}
                                </span>
                            </button>
                        </div>
                    </div>
                    </div>
                </div>
                </div>
            </div>
            <button v-if="ANIMATED.includes(heroDesign)" type="button" class="mw-hero__replay" @click="introRun++">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/></svg>
                {{ heroDesign === 'rise' ? t('home.hero_copy.rise.replay', 'Build again') : t('home.hero_copy.replay', 'Play again') }}
            </button>
            <!-- Design switch: try the banner in each of its looks. -->
            <div class="mw-hero__designs" :class="{ 'is-open': designMenuOpen }" @keydown.esc="designMenuOpen = false">
                <button type="button" class="mw-hero__designs-btn" :aria-expanded="designMenuOpen" @click="designMenuOpen = !designMenuOpen">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="2" stroke="currentColor" stroke-width="2"/><rect x="14" y="3" width="7" height="7" rx="2" stroke="currentColor" stroke-width="2"/><rect x="3" y="14" width="7" height="7" rx="2" stroke="currentColor" stroke-width="2"/><rect x="14" y="14" width="7" height="7" rx="2" stroke="currentColor" stroke-width="2"/></svg>
                    <span>{{ heroDesignLabel }}</span>
                </button>
                <div v-if="designMenuOpen" class="mw-hero__designs-menu" role="listbox">
                    <button v-for="(d, i) in HERO_DESIGNS" :key="d.key" type="button" role="option" :aria-selected="heroDesign === d.key" :class="{ 'is-active': heroDesign === d.key }" @click="pickHeroDesign(d.key)">
                        <i>{{ i + 1 }}</i>{{ d.label }}
                    </button>
                </div>
            </div>
            <!-- Slide controls: arrows + one bar per slide that fills while it shows. -->
            <div v-if="heroSlideNav" class="mw-hero__slidenav">
                <button type="button" class="mw-hero__slidearrow" :aria-label="t('home.hero.slider.prev', 'Previous slide')" @click="goSlide(slideIndex - 1)">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><path d="M15 5l-7 7 7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
                <button v-for="(slide, i) in heroSlides" :key="slide.key" type="button" class="mw-hero__slidebar" :class="{ 'is-active': i === slideIndex, 'is-paused': slideHeld }" :aria-label="`${i + 1} / ${heroSlides.length}`" :aria-current="i === slideIndex ? 'true' : null" @click="goSlide(i)">
                    <span class="mw-hero__slidenum">{{ String(i + 1).padStart(2, '0') }}</span>
                    <i :key="i === slideIndex ? `run-${slideRun}` : 'idle'" :style="{ '--slide-ms': `${SLIDE_MS}ms` }"></i>
                </button>
                <button type="button" class="mw-hero__slidearrow" :aria-label="t('home.hero.slider.next', 'Next slide')" @click="goSlide(slideIndex + 1)">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><path d="M9 5l7 7-7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
            </div>
        </section>

        <section class="mw-partners" v-if="displayLogos.length" v-ai-guide="{ key: 'home-partners', order: 20, label: t('assistant_guide.targets.home_partners', 'The developers and partners we work with.') }">
            <div class="mw-partners__slider">
                <div class="mw-partners__track">
                    <div class="mw-partners__group">
                        <div v-for="(logo, index) in displayLogos" :key="'a' + index" class="mw-partners__logo"><img :src="logo.src" :alt="logo.alt"></div>
                    </div>
                    <div class="mw-partners__group" aria-hidden="true">
                        <div v-for="(logo, index) in displayLogos" :key="'b' + index" class="mw-partners__logo"><img :src="logo.src" alt=""></div>
                    </div>
                </div>
            </div>
        </section>

        <section class="mw-projects mw-section" id="projects" v-if="showDevelopments" v-ai-guide="{ key: 'home-projects', order: 22, label: t('assistant_guide.targets.home_projects', 'New projects: pick a city to see the latest developments there.') }">
            <div class="container-ctn">
                <div class="mw-section-head">
                    <p class="mw-eyebrow">{{ projectsEyebrow }}</p>
                    <h2 class="mw-section-title">{{ projectsTitle }}</h2>
                </div>

                <div class="mw-projects__filters">
                    <div class="mw-pill-tabs" role="tablist">
                        <button v-for="f in projectFilters" :key="f.filter" type="button" role="tab" data-tab :class="{ 'is-active': f.city === activeCity }" :aria-selected="f.city === activeCity" :disabled="cityLoading && f.city === activeCity" @click="selectProjectCity(f.city)">{{ f.label }}</button>
                    </div>
                </div>

                <p v-if="activeCity && cityLoading && !cityProperties" class="mw-projects__empty" style="text-align: center; padding: 40px 0;">{{ t('home.projects.loading', 'Loading properties…') }}</p>
                <p v-else-if="activeCity && !cityLoading && !projectCards.length" class="mw-projects__empty" style="text-align: center; padding: 40px 0;">{{ t('home.projects.no_results', 'No properties found in this city yet.') }}</p>

                <div v-else class="mw-projects__grid" id="projects-grid" data-projects-slider :style="cityLoading ? 'opacity: .5;' : ''">
                    <article v-for="card in projectCards" :key="card.id" class="mw-projects__card" v-track-impression="card.id">
                        <div class="mw-projects__media" data-card-gallery role="link" tabindex="0" @click="card.slug && $router.push(`/property-details/${card.slug}`)" @keydown.enter="card.slug && $router.push(`/property-details/${card.slug}`)" :style="card.slug ? 'cursor: pointer;' : ''">
                            <div class="mw-projects__slides" data-gallery-track>
                                <img v-for="(img, i) in card.images" :key="i" :src="card.isAbsoluteImage ? img : `/frontend/assets/images/home/${img}`" :alt="i === 0 ? card.name : ''" class="mw-projects__photo" loading="lazy">
                            </div>
                            <span class="mw-badge mw-badge--success mw-projects__verified">
                                <img src="/frontend/assets/images/icons/verified.svg" alt="" width="18" height="18">
                                {{ t('home.badges.verified') }}
                            </span>
                            <button type="button" class="mw-projects__save" :class="{ 'is-saved': isWishlisted(card.id) }" :aria-label="t('home.aria.save_property')" :aria-pressed="isWishlisted(card.id)" @click.stop="toggleWishlist(card.id)">
                                <img :src="isWishlisted(card.id) ? '/frontend/assets/images/icons/heart-filled.svg' : '/frontend/assets/images/icons/heart.svg'" alt="" width="24" height="24">
                            </button>
                            <CompareToggle v-if="card.slug" :property="compareItem(card)" />
                            <button type="button" class="mw-projects__nav mw-projects__nav--prev" data-gallery-prev :aria-label="t('home.aria.previous_photo')" @click.stop>
                                <img src="/frontend/assets/images/icons/chevron.svg" alt="">
                            </button>
                            <button type="button" class="mw-projects__nav mw-projects__nav--next" data-gallery-next :aria-label="t('home.aria.next_photo')" @click.stop>
                                <img src="/frontend/assets/images/icons/chevron.svg" alt="">
                            </button>
                            <div class="mw-projects__dots" data-gallery-dots></div>
                            <CardVideoBadge v-if="card.walkthrough" :label="t('property_details.walkthrough_title', 'Cinematic walkthrough')" />
                            <span v-if="card.images_count" class="mw-projects__photo-count">
                                <img src="/frontend/assets/images/icons/photo-count.svg" alt="" width="16" height="16">
                                <span data-gallery-count>{{ card.images_count }}</span>
                            </span>
                            <div class="mw-projects__contact">
                                <a href="mailto:info@mightywarnersrealty.com" class="mw-projects__contact-btn mw-projects__contact-btn--email" :aria-label="t('home.contact_card.mail')" @click.stop>
                                    <img src="/frontend/assets/images/icons/email.svg" alt="">
                                    <span>{{ t('home.contact_card.mail') }}</span>
                                </a>
                                <a href="tel:+971585899990" class="mw-projects__contact-btn mw-projects__contact-btn--call" :aria-label="t('home.contact_card.call_us')" @click.stop>
                                    <img src="/frontend/assets/images/icons/phone.svg" alt="">
                                    <span>{{ t('home.contact_card.call_us') }}</span>
                                </a>
                                <a href="https://wa.me/971585899990" class="mw-projects__contact-btn mw-projects__contact-btn--whatsapp" :aria-label="t('home.contact_card.chat_with_us')" @click.stop>
                                    <img src="/frontend/assets/images/icons/whatsapp.svg" alt="">
                                    <span>{{ t('home.contact_card.chat_with_us') }}</span>
                                </a>
                            </div>
                        </div>
                        <div class="mw-projects__body">
                            <h3 class="mw-projects__name"><router-link v-if="card.slug" :to="`/property-details/${card.slug}`">{{ card.name }}</router-link><template v-else>{{ card.name }}</template></h3>
                            <p class="mw-projects__location">
                                <img src="/frontend/assets/images/icons/location.svg" alt="">
                                {{ card.location }}
                            </p>
                            <div class="mw-projects__divider"></div>
                            <div class="mw-projects__stats">
                                <span class="mw-projects__stat"><img src="/frontend/assets/images/icons/bed.svg" alt="">{{ card.beds }}</span>
                                <span class="mw-projects__stat"><img src="/frontend/assets/images/icons/bathroom.svg" alt="">{{ card.baths }}</span>
                                <span class="mw-projects__stat"><img src="/frontend/assets/images/icons/area.svg" alt="">{{ card.area }}</span>
                            </div>
                            <div class="mw-projects__divider"></div>
                            <div class="mw-projects__foot-row">
                                <span class="mw-projects__type">{{ card.type }}</span>
                                <span class="mw-projects__price">{{ formatPrice(card.priceValue, card.price) }}</span>
                            </div>
                        </div>
                    </article>
                </div>

                <div class="mw-projects__actions">
                    <router-link :to="projectsViewAllLink" class="mw-btn mw-btn--solid">
                        {{ projectsButtonLabel }}
                        <img src="/frontend/assets/images/icons/arrow-up-right.svg" alt="" class="mw-projects__view-all-icon">
                    </router-link>
                </div>
            </div>
        </section>

        <section class="mw-highlight mw-section" v-ai-guide="{ key: 'home-premium', order: 30, label: t('assistant_guide.targets.home_premium', 'Premium properties: hand-picked listings worth a look.') }" id="premium-properties" v-if="restReady && showPremiumProperties">
            <div class="container-ctn">
                <div class="mw-highlight__head">
                    <p class="mw-eyebrow">{{ premiumEyebrow }}</p>
                    <h2 class="mw-section-title">{{ premiumTitle }}</h2>
                    <div class="mw-highlight__head-row">
                        <p class="mw-highlight__text">{{ premiumDescription }}</p>
                        <a :href="premiumButtonUrl" class="mw-btn mw-highlight__cta">
                            {{ premiumButtonLabel }}
                            <img src="/frontend/assets/images/icons/luxury-cta-arrow.svg" alt="" width="18" height="18">
                        </a>
                    </div>
                </div>

                <div class="mw-highlight__carousel">
                    <div class="mw-highlight__track" data-highlight-slider>
                        <article v-for="(card, index) in highlightCards" :key="index" class="mw-highlight__card" v-track-impression="card.id">
                            <div class="mw-highlight__media" data-card-gallery role="link" tabindex="0" @click="card.slug && $router.push(`/property-details/${card.slug}`)" @keydown.enter="card.slug && $router.push(`/property-details/${card.slug}`)" :style="card.slug ? 'cursor: pointer;' : ''">
                                <div class="mw-highlight__slides" data-gallery-track>
                                    <img v-for="(img, i) in card.images" :key="i" :src="card.isAbsoluteImage ? img : `/frontend/assets/images/home/${img}`" :alt="i === 0 ? card.name : ''" class="mw-highlight__photo" loading="lazy">
                                </div>
                                <span class="mw-highlight__badge">
                                    <img src="/frontend/assets/images/icons/star.svg" alt="" width="18" height="18">
                                    {{ t('home.badges.premium') }}
                                </span>
                                <button type="button" class="mw-highlight__save" :class="{ 'is-saved': isWishlisted(card.id) }" :aria-label="t('home.aria.save_property')" :aria-pressed="isWishlisted(card.id)" @click.stop="toggleWishlist(card.id)">
                                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                        <path d="M16.696 3C14.652 3 12.887 4.197 12 5.943C11.113 4.197 9.348 3 7.304 3C4.374 3 2 5.457 2 8.481C2 11.505 3.817 14.277 6.165 16.554C8.513 18.831 12 21 12 21C12 21 15.374 18.867 17.835 16.554C20.46 14.088 22 11.514 22 8.481C22 5.448 19.626 3 16.696 3Z" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                </button>
                                <CompareToggle v-if="card.slug" :property="compareItem(card)" />
                                <button type="button" class="mw-highlight__shot mw-highlight__shot--prev" data-gallery-prev :aria-label="t('home.aria.previous_photo')" @click.stop>
                                    <img src="/frontend/assets/images/icons/chevron.svg" alt="">
                                </button>
                                <button type="button" class="mw-highlight__shot mw-highlight__shot--next" data-gallery-next :aria-label="t('home.aria.next_photo')" @click.stop>
                                    <img src="/frontend/assets/images/icons/chevron.svg" alt="">
                                </button>
                                <div class="mw-highlight__dots" data-gallery-dots></div>
                                <span v-if="card.images_count" class="mw-highlight__count">
                                    <img src="/frontend/assets/images/icons/photo-count.svg" alt="" width="16" height="16">
                                    <span data-gallery-count>{{ card.images_count }}</span>
                                </span>
                            </div>
                            <div class="mw-highlight__body">
                                <span class="mw-highlight__price">{{ formatPrice(card.priceValue, card.price) }}</span>
                                <h3 class="mw-highlight__name"><router-link v-if="card.slug" :to="`/property-details/${card.slug}`">{{ card.name }}</router-link><template v-else>{{ card.name }}</template></h3>
                                <p class="mw-highlight__location">
                                    <img src="/frontend/assets/images/icons/location.svg" alt="" width="18" height="18">
                                    {{ card.location }}
                                </p>
                                <div class="mw-highlight__stats">
                                    <span class="mw-highlight__stat"><img src="/frontend/assets/images/icons/bed.svg" alt="" width="18" height="18">{{ card.beds }}</span>
                                    <span class="mw-highlight__stat"><img src="/frontend/assets/images/icons/bathroom.svg" alt="" width="18" height="18">{{ card.baths }}</span>
                                    <span class="mw-highlight__stat"><img src="/frontend/assets/images/icons/area.svg" alt="" width="18" height="18">{{ card.area }}</span>
                                </div>
                                <div class="mw-highlight__contacts">
                                    <a href="mailto:info@mightywarnersrealty.com" :aria-label="t('home.aria.email')" @click.stop><img src="/frontend/assets/images/icons/realty-email.svg" alt="" width="40" height="40"></a>
                                    <a href="tel:+971585899990" :aria-label="t('home.aria.call')" @click.stop><img src="/frontend/assets/images/icons/realty-phone.svg" alt="" width="40" height="40"></a>
                                    <a href="https://wa.me/971585899990" :aria-label="t('home.aria.whatsapp')" @click.stop><img src="/frontend/assets/images/icons/realty-whatsapp.svg" alt="" width="40" height="40"></a>
                                </div>
                            </div>
                        </article>
                    </div>
                    <div class="mw-highlight__nav">
                        <button type="button" data-highlight-prev class="mw-arrow-btn mw-arrow-btn--prev mw-highlight__nav-btn" :aria-label="t('home.aria.previous_premium_property')">
                            <img src="/frontend/assets/images/icons/luxury-nav-arrow.svg" alt="" width="24" height="24">
                        </button>
                        <button type="button" data-highlight-next class="mw-arrow-btn mw-arrow-btn--next mw-highlight__nav-btn" :aria-label="t('home.aria.next_premium_property')">
                            <img src="/frontend/assets/images/icons/luxury-nav-arrow.svg" alt="" width="24" height="24">
                        </button>
                    </div>
                </div>
            </div>
        </section>

        <!-- Admin › Ads, placement "Home" — loaded live so several ads take turns. -->
        <AdBlock placement="home" />

        <section class="mw-post-property mw-section mw-section--alt" v-ai-guide="{ key: 'home-post', order: 40, label: t('assistant_guide.targets.home_post', 'Own a property? List it here to sell or rent it out.') }" id="post-property" v-if="restReady && showPostProperty">
            <div class="container-ctn">
                <div class="mw-post-property__inner">
                    <div class="mw-post-property__intro">
                        <p class="mw-eyebrow">{{ postPropertyEyebrow }}</p>
                        <h2 class="mw-section-title" v-html="postPropertyTitle"></h2>
                        <p class="mw-post-property__text" v-html="postPropertyDescription"></p>
                        <a :href="postPropertyButtonUrl" class="mw-btn mw-btn--solid mw-post-property__cta">
                            {{ postPropertyButtonText }}
                            <img src="/frontend/assets/images/icons/arrow-up-right.svg" alt="" class="mw-post-property__cta-icon">
                        </a>
                    </div>

                    <div class="mw-post-property__media">
                        <img :src="postPropertyImageUrl" :alt="postPropertyImageAlt" class="mw-post-property__photo" loading="lazy">
                        <span class="mw-post-property__media-tag">{{ postPropertyBadge }}</span>
                    </div>

                    <ol class="mw-post-property__steps">
                        <li v-for="step in postPropertySteps" :key="step.index" class="mw-post-property__step">
                            <div class="mw-post-property__card">
                                <span class="mw-post-property__step-index" aria-hidden="true">{{ step.index }}</span>
                                <span class="mw-post-property__step-icon-wrap">
                                    <img :src="step.iconSrc" alt="" class="mw-post-property__step-icon">
                                </span>
                                <div class="mw-post-property__step-body">
                                    <p class="mw-post-property__step-label">{{ t('home.post_property.step_label') }} {{ step.index }}</p>
                                    <h3 class="mw-post-property__step-title">{{ step.title }}</h3>
                                    <p class="mw-post-property__step-text">{{ step.text }}</p>
                                </div>
                            </div>
                        </li>
                    </ol>
                </div>
            </div>
        </section>

        <section class="mw-popular-places mw-section" v-ai-guide="{ key: 'home-places', order: 34, label: t('assistant_guide.targets.home_places', 'Popular places: tap an area to see every property there.') }" id="popular-places" v-if="restReady && showPopularPlaces">
            <div class="container-ctn">
                <div class="mw-popular-places__head">
                    <div class="mw-popular-places__heading">
                        <p class="mw-eyebrow">{{ popularPlacesEyebrow }}</p>
                        <h2 class="mw-section-title">{{ popularPlacesTitle }}</h2>
                    </div>
                    <div class="mw-popular-places__nav">
                        <button type="button" class="mw-arrow-btn mw-arrow-btn--prev mw-popular-places__nav-btn" data-places-prev :aria-label="t('home.aria.previous_places')">
                            <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" width="18" height="18">
                        </button>
                        <button type="button" class="mw-arrow-btn mw-arrow-btn--next mw-popular-places__nav-btn" data-places-next :aria-label="t('home.aria.next_places')">
                            <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" width="18" height="18">
                        </button>
                    </div>
                </div>

                <div class="mw-popular-places__slider" data-places-slider>
                    <a v-for="(place, index) in popularPlaces" :key="index" :href="router.resolve(place.to).href" class="mw-popular-places__card" @click.prevent="router.push(place.to)">
                        <div class="mw-popular-places__media">
                            <img :src="place.imageSrc" :alt="place.name" loading="lazy">
                            <div class="mw-popular-places__foot">
                                <span class="mw-popular-places__name">{{ place.name }}</span>
                                <span class="mw-popular-places__arrow">
                                    <img src="/frontend/assets/images/icons/icon-arrow-right.svg" alt="">
                                </span>
                            </div>
                        </div>
                    </a>
                </div>
            </div>
        </section>

        <section class="mw-luxury mw-section" id="luxury" v-if="restReady && showLuxury" v-ai-guide="{ key: 'home-luxury', order: 36, label: t('assistant_guide.targets.home_luxury', 'Luxury projects: browse them with the arrows and open one for the details.') }">
            <div class="mw-luxury__mark" aria-hidden="true">
                <img src="/frontend/assets/images/home/luxury-logo.png" alt="">
            </div>
            <div class="container-aside">
                <div class="mw-luxury__layout">
                    <div class="mw-luxury__intro">
                        <p class="mw-eyebrow">{{ luxuryEyebrow }}</p>
                        <h2 class="mw-section-title">{{ luxuryTitle }}</h2>
                        <p class="mw-luxury__text" v-if="luxuryDescription" v-html="luxuryDescription"></p>
                        <div class="mw-luxury__actions">
                            <a :href="luxuryButtonUrl" class="mw-btn mw-luxury__cta">
                                {{ luxuryButtonText }}
                                <img src="/frontend/assets/images/icons/luxury-cta-arrow.svg" alt="" width="18" height="18">
                            </a>
                            <div class="mw-luxury__nav">
                                <button type="button" class="mw-arrow-btn mw-arrow-btn--prev mw-luxury__nav-btn" data-luxury-prev :aria-label="t('home.aria.previous_luxury_project')">
                                    <img src="/frontend/assets/images/icons/luxury-nav-arrow.svg" alt="" width="24" height="24">
                                </button>
                                <button type="button" class="mw-arrow-btn mw-arrow-btn--next mw-luxury__nav-btn" data-luxury-next :aria-label="t('home.aria.next_luxury_project')">
                                    <img src="/frontend/assets/images/icons/luxury-nav-arrow.svg" alt="" width="24" height="24">
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="mw-luxury__stage">
                        <div class="mw-luxury__slider" data-luxury-slider @click="openPropertyCard">
                            <article v-for="(card, index) in luxuryCards" :key="index" class="mw-luxury__card" v-track-impression="card.id" :data-property-slug="card.slug" :style="card.slug ? 'cursor: pointer;' : ''">
                                <img :src="card.image" :alt="card.name" class="mw-luxury__photo" :class="{ 'mw-luxury__photo--villa': card.villa }" loading="lazy">
                                <span class="mw-luxury__tag">{{ t('home.hero.tabs.buy') }}</span>
                                <button type="button" class="mw-luxury__save" :class="{ 'is-saved': isWishlisted(card.id) }" :aria-label="t('home.aria.save_property')" :aria-pressed="isWishlisted(card.id)" @click.stop="toggleWishlist(card.id)">
                                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                        <path d="M16.696 3C14.652 3 12.887 4.197 12 5.943C11.113 4.197 9.348 3 7.304 3C4.374 3 2 5.457 2 8.481C2 11.505 3.817 14.277 6.165 16.554C8.513 18.831 12 21 12 21C12 21 15.374 18.867 17.835 16.554C20.46 14.088 22 11.514 22 8.481C22 5.448 19.626 3 16.696 3Z" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                </button>
                                <CompareToggle v-if="card.slug" :property="compareItem(card)" />
                                <div class="mw-luxury__panel">
                                    <h3 class="mw-luxury__name">{{ card.name }}</h3>
                                    <p class="mw-luxury__location">
                                        <img src="/frontend/assets/images/icons/luxury-location.svg" alt="" width="18" height="18">
                                        {{ card.location }}
                                    </p>
                                    <div class="mw-luxury__stats">
                                        <span class="mw-luxury__stat">
                                            <img src="/frontend/assets/images/icons/luxury-home.svg" alt="" width="18" height="18">
                                            {{ card.stat1 }}
                                        </span>
                                        <span class="mw-luxury__stat">
                                            <img src="/frontend/assets/images/icons/luxury-building.svg" alt="" width="18" height="18">
                                            {{ card.stat2 }}
                                        </span>
                                        <span class="mw-luxury__stat">
                                            <img src="/frontend/assets/images/icons/luxury-area.svg" alt="" width="18" height="18">
                                            {{ card.area }}
                                        </span>
                                    </div>
                                    <div class="mw-luxury__foot">
                                        <span class="mw-luxury__price">{{ formatPrice(card.priceValue, card.price) }}</span>
                                        <div class="mw-luxury__contacts">
                                            <a href="mailto:info@mightywarnersrealty.com" class="mw-luxury__contact" :aria-label="t('home.contact_card.mail')">
                                                <img src="/frontend/assets/images/icons/luxury-email.svg" alt="" width="40" height="40">
                                            </a>
                                            <a href="tel:+971585899990" class="mw-luxury__contact" :aria-label="t('home.aria.call')">
                                                <img src="/frontend/assets/images/icons/luxury-phone.svg" alt="" width="40" height="40">
                                            </a>
                                            <a href="https://wa.me/971585899990" class="mw-luxury__contact" :aria-label="t('home.aria.whatsapp')">
                                                <img src="/frontend/assets/images/icons/luxury-whatsapp.svg" alt="" width="40" height="40">
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            </article>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="mw-why-choose-us mw-section" id="why-choose-us" v-if="restReady && showWhyChooseUs" v-ai-guide="{ key: 'home-why', order: 38, label: t('assistant_guide.targets.home_why', 'Why people choose MW Realty.') }">
            <div class="container-ctn">
                <div class="mw-why-choose-us__inner">
                    <div class="mw-why-choose-us__visual">
                        <p class="mw-eyebrow">{{ whyChooseUsEyebrow }}</p>
                        <h2 class="mw-section-title">{{ whyChooseUsTitle }}</h2>
                        <div class="mw-why-choose-us__media">
                            <div class="mw-why-choose-us__media-bg">
                                <img src="/frontend/assets/images/home/why-choose-us-bg.png" alt="" loading="lazy">
                            </div>
                            <img class="mw-why-choose-us__mark" src="/frontend/assets/images/home/luxury-logo.png" alt="" aria-hidden="true">
                            <div class="mw-why-choose-us__media-photo">
                                <img :src="whyChooseUsImage" :alt="whyChooseUsImageAlt" loading="lazy">
                            </div>
                        </div>
                    </div>

                    <div class="mw-why-choose-us__content">
                        <div class="mw-why-choose-us__grid">
                            <div v-for="(item, index) in whyChooseUsItems" :key="index" class="mw-why-choose-us__item">
                                <div class="mw-why-choose-us__item-head">
                                    <img :src="item.icon" alt="" class="mw-why-choose-us__icon">
                                    <h3 class="mw-why-choose-us__title">{{ item.title }}</h3>
                                </div>
                                <p class="mw-why-choose-us__text">{{ item.description }}</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="mw-realty mw-section" id="realty-property" v-if="restReady && showRealty" v-ai-guide="{ key: 'home-realty', order: 42, label: t('assistant_guide.targets.home_realty', 'Featured properties from MW Realty. Tap one to see it.') }">
            <div class="container-ctn">
                <div class="mw-realty__head">
                    <p class="mw-eyebrow">{{ realtyEyebrow }}</p>
                    <h2 class="mw-section-title">{{ realtyTitle }}</h2>
                    <div class="mw-realty__head-row">
                        <p class="mw-realty__text" v-if="realtyDescription" v-html="realtyDescription"></p>
                        <a :href="realtyButtonUrl" class="mw-btn mw-realty__cta">
                            {{ realtyButtonText }}
                            <img src="/frontend/assets/images/icons/luxury-cta-arrow.svg" alt="" width="18" height="18">
                        </a>
                    </div>
                </div>

                <div class="mw-realty__carousel">
                    <div class="mw-realty__track" data-realty-slider @click="openPropertyCard">
                        <article v-for="(card, index) in realtyCards" :key="index" class="mw-realty__card" v-track-impression="card.id" :data-property-slug="card.slug" :style="card.slug ? 'cursor: pointer;' : ''">
                            <div class="mw-realty__media">
                                <img :src="card.image" :alt="card.name" class="mw-realty__photo" loading="lazy">
                                <span class="mw-badge mw-badge--success mw-realty__verified">
                                    <img src="/frontend/assets/images/icons/verified.svg" alt="" width="18" height="18">
                                    {{ t('home.badges.verified') }}
                                </span>
                                <button type="button" class="mw-realty__save" :class="{ 'is-saved': isWishlisted(card.id) }" :aria-label="t('home.aria.save_property')" :aria-pressed="isWishlisted(card.id)" @click.stop="toggleWishlist(card.id)">
                                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                        <path d="M16.696 3C14.652 3 12.887 4.197 12 5.943C11.113 4.197 9.348 3 7.304 3C4.374 3 2 5.457 2 8.481C2 11.505 3.817 14.277 6.165 16.554C8.513 18.831 12 21 12 21C12 21 15.374 18.867 17.835 16.554C20.46 14.088 22 11.514 22 8.481C22 5.448 19.626 3 16.696 3Z" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                </button>
                                <CompareToggle v-if="card.slug" :property="compareItem(card)" />
                            </div>
                            <div class="mw-realty__body">
                                <h3 class="mw-realty__name">{{ card.name }}</h3>
                                <p class="mw-realty__location">
                                    <img src="/frontend/assets/images/icons/location.svg" alt="" width="18" height="18">
                                    {{ card.location }}
                                </p>
                                <div class="mw-realty__divider"></div>
                                <div class="mw-realty__stats">
                                    <span class="mw-realty__stat"><img src="/frontend/assets/images/icons/bed.svg" alt="" width="18" height="18">{{ card.beds }}</span>
                                    <span class="mw-realty__stat"><img src="/frontend/assets/images/icons/bathroom.svg" alt="" width="18" height="18">{{ card.baths }}</span>
                                    <span class="mw-realty__stat"><img src="/frontend/assets/images/icons/area.svg" alt="" width="18" height="18">{{ card.area }}</span>
                                </div>
                                <div class="mw-realty__divider"></div>
                                <div class="mw-realty__foot">
                                    <span class="mw-realty__price">{{ formatPrice(card.priceValue, card.price) }}</span>
                                    <div class="mw-realty__actions">
                                        <a href="mailto:info@mightywarnersrealty.com" :aria-label="t('home.aria.email')"><img src="/frontend/assets/images/icons/realty-email.svg" alt="" width="40" height="40"></a>
                                        <a href="tel:+971585899990" :aria-label="t('home.aria.call')"><img src="/frontend/assets/images/icons/realty-phone.svg" alt="" width="40" height="40"></a>
                                        <a href="https://wa.me/971585899990" :aria-label="t('home.aria.whatsapp')"><img src="/frontend/assets/images/icons/realty-whatsapp.svg" alt="" width="40" height="40"></a>
                                    </div>
                                </div>
                            </div>
                        </article>
                    </div>
                    <div class="mw-realty__nav">
                        <button type="button" data-realty-prev class="mw-arrow-btn mw-arrow-btn--prev mw-realty__nav-btn" :aria-label="t('home.aria.previous_realty_property')">
                            <img src="/frontend/assets/images/icons/luxury-nav-arrow.svg" alt="" width="24" height="24">
                        </button>
                        <button type="button" data-realty-next class="mw-arrow-btn mw-arrow-btn--next mw-realty__nav-btn" :aria-label="t('home.aria.next_realty_property')">
                            <img src="/frontend/assets/images/icons/luxury-nav-arrow.svg" alt="" width="24" height="24">
                        </button>
                    </div>
                </div>
            </div>
        </section>

        <section class="mw-communities mw-section" v-ai-guide="{ key: 'home-communities', order: 44, label: t('assistant_guide.targets.home_communities', 'Communities: compare areas for sale and rent, then open their listings.') }" id="communities" v-if="restReady && showCommunities">
            <div class="container-ctn">
                <div class="mw-section-head">
                    <p class="mw-eyebrow">{{ communitiesEyebrow }}</p>
                    <h2 class="mw-section-title">{{ communitiesTitle }}</h2>
                </div>

                <div class="mw-communities__tabs">
                    <div class="mw-pill-tabs" data-tab-group data-filter-target="#communities-panels">
                        <button v-for="f in communityFilters" :key="f.filter" type="button" :class="{ 'is-active': f.active }" data-tab :data-filter="f.filter">{{ f.label }}</button>
                    </div>
                </div>

                <div id="communities-panels" @click="openCommunity">
                    <div class="mw-communities__grid" data-category="for-sale">
                        <div v-for="(col, ci) in communitiesColumns" :key="ci" class="mw-communities__col">
                            <a v-for="(row, ri) in col" :key="ri" :href="`/properties?listing_type=sale&location=${encodeURIComponent(row.name)}`" :data-community="row.name" class="mw-communities__row" :class="{ 'mw-communities__row--last': ri === col.length - 1 }">
                                <img class="mw-communities__icon" :src="row.icon" alt="" width="24" height="24">
                                <span class="mw-communities__name">{{ row.name }}</span>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="mw-find-properties mw-section mw-section--alt" id="find-properties" v-if="restReady && showFindProperties" v-ai-guide="{ key: 'home-find', order: 46, label: t('assistant_guide.targets.home_find', 'Find properties by type: tap a card to see all of them.') }">
            <div class="container-ctn">
                <div class="mw-section-head">
                    <p class="mw-eyebrow">{{ findPropertiesEyebrow }}</p>
                    <h2 class="mw-section-title">{{ findPropertiesTitle }}</h2>
                </div>

                <div class="mw-find-properties__grid">
                    <router-link v-for="(card, index) in findPropertiesCards" :key="index" :to="card.link" class="mw-find-properties__card" :class="`mw-find-properties__card--${card.modifier}`">
                        <img :src="card.image" :alt="`${card.type} properties`" loading="lazy">
                        <span class="mw-find-properties__label">
                            <span class="mw-find-properties__label-type">{{ card.type }}</span>
                            <span class="mw-find-properties__label-count">{{ card.count }}</span>
                        </span>
                    </router-link>

                    <div class="mw-find-properties__card mw-find-properties__card--tall">
                        <img src="/frontend/assets/images/home/find-tall.jpg" :alt="t('home.find_properties.tall_alt')" loading="lazy">
                        <img class="mw-find-properties__mark" src="/frontend/assets/images/home/find-properties-mark.svg" alt="" aria-hidden="true">
                        <router-link to="/properties" class="mw-find-properties__cta">
                            {{ t('home.find_properties.view_all_static') }}
                            <img src="/frontend/assets/images/icons/find-cta-arrow.svg" alt="" width="18" height="18">
                        </router-link>
                    </div>
                </div>
            </div>
        </section>

        <section class="mw-testimonials mw-section" id="testimonials" v-if="restReady && showTestimonials" v-ai-guide="{ key: 'home-testimonials', order: 48, label: t('assistant_guide.targets.home_testimonials', 'What our clients say about us.') }">
            <div class="container-ctn">
                <div class="mw-testimonials__header">
                    <div class="mw-section-head">
                        <p class="mw-eyebrow">{{ testimonialsEyebrow }}</p>
                        <h2 class="mw-section-title">{{ testimonialsTitle }}</h2>
                        <p class="mw-section-text">{{ testimonialsDescription }}</p>
                    </div>
                    <div class="mw-testimonials__arrows">
                        <button type="button" data-testimonials-prev class="mw-testimonials__arrow mw-testimonials__arrow--prev" :aria-label="t('home.aria.previous_testimonial')">
                            <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" width="24" height="24">
                        </button>
                        <button type="button" data-testimonials-next class="mw-testimonials__arrow mw-testimonials__arrow--next" :aria-label="t('home.aria.next_testimonial')">
                            <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" width="24" height="24">
                        </button>
                    </div>
                </div>

                <div class="mw-testimonials__slider" data-testimonials-slider>
                    <template v-for="(item, index) in testimonials" :key="index">
                        <article v-if="item.type === 'video'" class="mw-testimonials__card mw-testimonials__card--video">
                            <div class="mw-testimonials__media">
                                <img class="mw-testimonials__photo" :src="item.image_url" :alt="item.name" loading="lazy">
                                <video v-if="item.video_url" class="mw-testimonials__video" :poster="item.image_url" preload="none" playsinline>
                                    <source :src="item.video_url">
                                </video>
                                <button type="button" class="mw-testimonials__play" :aria-label="`Play ${item.name}'s video testimonial`">
                                    <img class="mw-testimonials__icon-play" src="/frontend/assets/images/icons/play.svg" alt="" width="24" height="24">
                                    <img class="mw-testimonials__icon-pause" src="/frontend/assets/images/icons/pause.svg" alt="" width="24" height="24">
                                </button>
                            </div>
                            <div class="mw-testimonials__info">
                                <p class="mw-testimonials__name">{{ item.name }}</p>
                                <p class="mw-testimonials__role">{{ item.role }}</p>
                            </div>
                        </article>

                        <article v-else class="mw-testimonials__card mw-testimonials__card--quote">
                            <div class="mw-testimonials__body">
                                <div class="mw-testimonials__stars" :aria-label="`${item.rating || 5} star rating`">
                                    <img v-for="star in (item.rating || 5)" :key="star" src="/frontend/assets/images/icons/star.svg" alt="" width="24" height="24">
                                </div>
                                <img class="mw-testimonials__quote-icon" src="/frontend/assets/images/icons/quote-mark.svg" alt="" width="48" height="48">
                                <p class="mw-testimonials__quote-text">{{ item.content }}</p>
                                <div class="mw-testimonials__author">
                                    <img class="mw-testimonials__avatar" :src="item.image_url" alt="" loading="lazy">
                                    <div class="mw-testimonials__author-info">
                                        <p class="mw-testimonials__name mw-testimonials__name--light">{{ item.name }}</p>
                                        <p class="mw-testimonials__role mw-testimonials__role--light">{{ item.role }}</p>
                                    </div>
                                </div>
                            </div>
                        </article>
                    </template>
                </div>

                <div class="mw-testimonials__nav">
                    <div data-testimonials-dots class="mw-testimonials__dots"></div>
                </div>
            </div>
        </section>

        <!-- Below the sections — shown with them, or it paints under the hero and jumps down. -->
        <section v-if="restReady" class="mw-contact" v-ai-guide="{ key: 'home-contact', order: 50, label: t('assistant_guide.targets.home_contact', 'Need a person? Send us a message here and our team will call you back.') }" id="contact">
            <div class="mw-contact__inner">
                <div class="mw-contact__visual">
                    <div class="mw-contact__photo">
                        <img src="/frontend/assets/images/home/contact-photo.jpg" :alt="t('home.contact.photo_alt')" loading="lazy">
                    </div>

                    <div class="mw-contact__form-card">
                        <form class="mw-contact__form" @submit.prevent="submitContactForm">
                            <HoneyField />
                            <div class="mw-contact__field">
                                <label for="contact-name">{{ t('home.contact.form.name_label') }}</label>
                                <input type="text" id="contact-name" name="name" v-model="contactForm.name" maxlength="255" :placeholder="t('home.contact.form.name_placeholder')" required>
                            </div>

                            <div class="mw-contact__field">
                                <label for="contact-email">{{ t('home.contact.form.email_label') }}</label>
                                <input type="email" id="contact-email" name="email" v-model="contactForm.email" maxlength="255" :placeholder="t('home.contact.form.email_placeholder')" required>
                            </div>

                            <div class="mw-contact__field">
                                <label for="contact-phone">{{ t('home.contact.form.phone_label') }}</label>
                                <PhoneInput id="contact-phone" v-model="contactForm.phone" v-model:country-code="contactForm.phone_country_code" required />
                            </div>

                            <div class="mw-contact__field mw-contact__field--select">
                                <label for="contact-interest">{{ t('home.contact.form.interest_label') }}</label>
                                <div class="mw-contact__select-wrap">
                                    <select id="contact-interest" name="interest" v-model="contactForm.interest" required>
                                        <option value="" selected disabled hidden>{{ t('home.contact.form.interest_select_placeholder') }}</option>
                                        <option value="buy">{{ t('home.contact.form.interest_buy') }}</option>
                                        <option value="rent">{{ t('home.contact.form.interest_rent') }}</option>
                                        <option value="sell">{{ t('home.contact.form.interest_sell') }}</option>
                                        <option value="management">{{ t('home.contact.form.interest_management') }}</option>
                                    </select>
                                    <img class="mw-contact__select-chevron" src="/frontend/assets/images/icons/chevron-down.svg" alt="" width="24" height="24">
                                </div>
                            </div>

                            <div class="mw-contact__field">
                                <label for="contact-message">{{ t('home.contact.form.message_label') }}</label>
                                <textarea id="contact-message" name="message" rows="5" v-model="contactForm.message" maxlength="2000" :placeholder="t('home.contact.form.message_placeholder')"></textarea>
                            </div>

                            <p v-if="contactError" class="mw-form-feedback mw-form-feedback--error" role="alert">{{ contactError }}</p>
                            <button type="submit" class="mw-contact__submit" :disabled="contactSubmitting">{{ contactSubmitting ? t('home.contact.form.sending') : t('home.contact.form.submit') }}</button>
                        </form>
                    </div>
                </div>

                <div class="mw-contact__info">
                    <p class="mw-eyebrow">{{ contactEyebrow }}</p>
                    <h2 class="mw-contact__heading">{{ contactHeading }}</h2>
                    <p class="mw-contact__text">{{ contactText }}</p>

                    <div class="mw-contact__rows">
                        <div class="mw-contact__row">
                            <span class="mw-contact__icon"><img src="/frontend/assets/images/icons/location.svg" alt="" width="24" height="24"></span>
                            <div class="mw-contact__row-body">
                                <p class="mw-contact__row-label">{{ t('home.contact.office_address_label') }}</p>
                                <p class="mw-contact__row-value">{{ contactAddress }}</p>
                            </div>
                        </div>

                        <div class="mw-contact__row">
                            <span class="mw-contact__icon"><img src="/frontend/assets/images/icons/phone.svg" alt="" width="24" height="24"></span>
                            <div class="mw-contact__row-body">
                                <p class="mw-contact__row-label">{{ t('home.contact.toll_free_label') }}</p>
                                <a class="mw-contact__row-value mw-contact__row-value--link mw-contact__row-value--lg" :href="`tel:${contactTollFree}`">{{ contactTollFree }}</a>
                            </div>
                        </div>

                        <div class="mw-contact__row">
                            <span class="mw-contact__icon"><img src="/frontend/assets/images/icons/whatsapp.svg" alt="" width="24" height="24"></span>
                            <div class="mw-contact__row-body">
                                <p class="mw-contact__row-label">{{ t('home.contact.request_callback_label') }}</p>
                                <a class="mw-contact__row-value mw-contact__row-value--link mw-contact__row-value--lg" :href="`https://wa.me/${contactWhatsapp}`" target="_blank" rel="noopener">+{{ contactWhatsapp }}</a>
                            </div>
                        </div>

                        <div class="mw-contact__row">
                            <span class="mw-contact__icon"><img src="/frontend/assets/images/icons/email.svg" alt="" width="24" height="24"></span>
                            <div class="mw-contact__row-body">
                                <p class="mw-contact__row-label">{{ t('home.contact.email_us_label') }}</p>
                                <a class="mw-contact__row-value mw-contact__row-value--link" :href="`mailto:${contactEmail}`">{{ contactEmail }}</a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>
</template>

<style>
/* Hero: the AI assistant line under the search — same place and layout as before, the AI parts lit up. */
.mw-hero__ai {
    position: relative;
    z-index: 1;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px 20px;
    margin: clamp(22px, 2.4vw, 34px) 4px 0;
    white-space: nowrap;
    color: #fff;
    font-family: "Plus Jakarta Sans", sans-serif;
    font-size: 15px;
}
/* The note: a glass pill with a colour-cycling border, shimmering text and a glowing name. */
@property --mw-ai-angle { syntax: '<angle>'; initial-value: 0deg; inherits: false; }
.mw-hero__ai-note {
    position: relative;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin: 0;
    color: #fff;
    animation: mwHeroAiIn 0.8s cubic-bezier(0.2, 0.9, 0.3, 1.1) both;
}
@keyframes mwHeroAiSpin { to { --mw-ai-angle: 360deg; } }
@keyframes mwHeroAiIn {
    from { opacity: 0; transform: translateY(10px); }
    to { opacity: 1; transform: none; }
}
.mw-hero__ai-text {
    font-weight: 500;
    color: rgba(255, 255, 255, 0.92);
    text-shadow: 0 1px 8px rgba(8, 16, 32, 0.35);
}
/* Words: blur-rise in one by one on load, then a gentle wave runs through the line every 7s. */
.mw-hero__ai-w {
    display: inline-block;
    animation:
        mwHeroAiWordIn 0.6s cubic-bezier(0.2, 0.9, 0.3, 1.1) calc(0.3s + var(--i) * 0.07s) both,
        mwHeroAiWave 7s ease-in-out calc(2.2s + var(--i) * 0.09s) infinite;
}
@keyframes mwHeroAiWordIn {
    from { opacity: 0; transform: translateY(12px); filter: blur(6px); }
    to { opacity: 1; transform: none; filter: blur(0); }
}
@keyframes mwHeroAiWave {
    0%, 9%, 100% { transform: none; filter: none; }
    4% { transform: translateY(-4px); filter: brightness(1.35) drop-shadow(0 0 6px rgba(255, 211, 110, 0.6)); }
}
/* The name: a pop with a glow when the wave reaches it. */
.mw-hero__ai-w.is-name {
    animation:
        mwHeroAiWordIn 0.6s cubic-bezier(0.2, 0.9, 0.3, 1.1) calc(0.3s + var(--i) * 0.07s) both,
        mwHeroAiPop 7s cubic-bezier(0.3, 1.6, 0.5, 1) calc(2.2s + var(--i) * 0.09s) infinite;
}
@keyframes mwHeroAiPop {
    0%, 12%, 100% { transform: none; filter: none; }
    5% { transform: scale(1.22) translateY(-3px); filter: drop-shadow(0 0 12px rgba(127, 212, 255, 0.9)); }
    8% { transform: scale(0.96); }
}
/* Highlighted words: warm gradient that slowly flows, with a soft underline glow. */
.mw-hero__ai-hl {
    position: relative;
    font-weight: 700;
    background: linear-gradient(90deg, #ffd36e, #ff8fa3, #ffb36b, #ffd36e);
    background-size: 300% 100%;
    -webkit-background-clip: text;
    background-clip: text;
    color: transparent;
    text-shadow: none;
    animation: mwHeroAiHue 6s linear infinite;
}
.mw-hero__ai-hl::after {
    content: "";
    position: absolute;
    left: 0;
    right: 0;
    bottom: -3px;
    height: 2px;
    border-radius: 2px;
    background: linear-gradient(90deg, #ffd36e, #ff8fa3);
    transform-origin: left;
    animation: mwHeroAiLine 3.5s ease-in-out infinite;
}
@keyframes mwHeroAiLine {
    0% { transform: scaleX(0); opacity: 1; }
    40%, 75% { transform: scaleX(1); opacity: 1; }
    100% { transform: scaleX(1); opacity: 0; }
}
/* The assistant's name: colour-changing gradient with a glow. */
.mw-hero__ai-name {
    font-weight: 800;
    background: linear-gradient(90deg, #ff8fa3, #ffd36e, #7fd4ff, #c3a6ff, #ff8fa3);
    background-size: 300% 100%;
    -webkit-background-clip: text;
    background-clip: text;
    color: transparent;
    text-shadow: none;
    filter: drop-shadow(0 0 8px rgba(255, 143, 163, 0.55));
    animation: mwHeroAiHue 5s linear infinite;
}
@keyframes mwHeroAiHue { to { background-position: 300% 0; } }
.mw-hero__ai-spark {
    position: relative;
    width: 30px;
    height: 30px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    background: linear-gradient(135deg, #b9233c, #244373);
    box-shadow: 0 0 18px rgba(255, 107, 129, 0.55);
    animation: mwHeroAiPulse 2.4s ease-in-out infinite;
}
.mw-hero__ai-spark::before {
    content: "";
    position: absolute;
    inset: -3px;
    border-radius: 50%;
    background: conic-gradient(from var(--mw-ai-angle), #ff6b81, #ffd36e, #7fd4ff, #b28dff, #ff6b81);
    -webkit-mask: radial-gradient(circle, transparent 15px, #000 15.5px);
    mask: radial-gradient(circle, transparent 15px, #000 15.5px);
    animation: mwHeroAiSpin 2.5s linear infinite;
}
.mw-hero__ai-spark svg { position: relative; animation: mwHeroAiTwinkle 2.4s ease-in-out infinite; }
@keyframes mwHeroAiTwinkle {
    0%, 100% { transform: scale(1) rotate(0); }
    50% { transform: scale(1.15) rotate(10deg); }
}
@keyframes mwHeroAiPulse {
    0%, 100% { box-shadow: 0 0 14px rgba(255, 107, 129, 0.45); }
    50% { box-shadow: 0 0 24px rgba(127, 212, 255, 0.7); }
}
.mw-hero__ai-actions { display: flex; align-items: center; gap: 18px; }
/* Ask AI: brand gradient pill with a soft glow that breathes. */
.mw-hero__ai-ask {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 9px 18px;
    border: 0;
    border-radius: 999px;
    background: linear-gradient(135deg, #c1263f, #244373);
    color: #fff;
    font: 700 14px "Plus Jakarta Sans", sans-serif;
    cursor: pointer;
    animation: mwHeroAiGlow 2.4s ease-in-out infinite;
    transition: transform 0.2s ease;
}
.mw-hero__ai-ask:hover { transform: translateY(-1px); }
@keyframes mwHeroAiGlow {
    0%, 100% { box-shadow: 0 0 0 0 rgba(255, 107, 129, 0.0), 0 6px 16px rgba(16, 22, 44, 0.3); }
    50% { box-shadow: 0 0 0 5px rgba(255, 143, 163, 0.25), 0 6px 22px rgba(193, 38, 63, 0.5); }
}
.mw-hero__ai-tour { padding: 0; border: 0; background: none; cursor: pointer; font: inherit; }
/* "Ask AI" chat in the banner: the card keeps its place (hidden) and the chat fills it. */
.mw-hero__stage { position: relative; max-width: 1100px; margin: 0 auto; }
.mw-hero__chat { position: absolute; inset: 0; z-index: 6; pointer-events: none; }
.mw-hero__chat.is-on { pointer-events: auto; }
.mw-hero__panel.is-chatting { visibility: hidden; }
/* Switching: the chat flips in (NoorShell › noorEmbedIn); on close the banner flips back. */
.mw-hero__stage { perspective: 1600px; }
.mw-hero__panel.is-back { animation: mwHeroFlipBack 0.6s cubic-bezier(0.2, 0.9, 0.3, 1.05), mw-hero-border-spin 7s linear infinite; transform-origin: center; }
@keyframes mwHeroFlipBack {
    0% { opacity: 0; transform: rotateY(-70deg) scale(0.94); filter: blur(4px); }
    60% { opacity: 1; filter: blur(0); }
    100% { opacity: 1; transform: none; }
}
@media (prefers-reduced-motion: reduce) { .mw-hero__panel.is-back { animation: none; } }
/* Glassy buttons on the banner (computers / tablets — phones show the banner on white).
   Tabs: frosted glass with a light top edge; active = bright glass. Search + Ask AI: a glossy shine. */
@media (min-width: 768px) {
    .mw-hero .mw-hero__tab {
        position: relative;
        overflow: hidden;
        border: 1px solid rgba(255, 255, 255, 0.38);
        border-radius: 12px;
        background: linear-gradient(180deg, rgba(255, 255, 255, 0.24) 0%, rgba(255, 255, 255, 0.08) 100%);
        backdrop-filter: blur(12px) saturate(1.4);
        -webkit-backdrop-filter: blur(12px) saturate(1.4);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.45), 0 6px 18px rgba(8, 16, 32, 0.18);
        transition: background 0.25s ease, box-shadow 0.25s ease, transform 0.2s ease;
    }
    .mw-hero .mw-hero__tab:hover {
        background: linear-gradient(180deg, rgba(255, 255, 255, 0.34) 0%, rgba(255, 255, 255, 0.14) 100%);
        transform: translateY(-1px);
    }
    .mw-hero .mw-hero__tab.is-active {
        border-color: rgba(255, 255, 255, 0.95);
        background: linear-gradient(180deg, rgba(255, 255, 255, 0.98) 0%, rgba(240, 245, 251, 0.9) 100%);
        color: #141415;
        box-shadow: inset 0 1px 0 #fff, 0 8px 22px rgba(8, 16, 32, 0.28);
    }
    /* glossy shine: a soft highlight on the top half */
    .mw-hero .mw-hero__submit,
    .mw-hero .mw-hero__ai-ask {
        position: relative;
        overflow: hidden;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.35), 0 8px 20px rgba(36, 67, 115, 0.3);
    }
    .mw-hero .mw-hero__submit::before,
    .mw-hero .mw-hero__ai-ask::before {
        content: "";
        position: absolute;
        inset: 0 0 50% 0;
        background: linear-gradient(180deg, rgba(255, 255, 255, 0.28), rgba(255, 255, 255, 0.04));
        pointer-events: none;
    }
    /* and a light sweep across on hover */
    .mw-hero .mw-hero__submit::after {
        content: "";
        position: absolute;
        top: 0;
        left: -70%;
        width: 45%;
        height: 100%;
        background: linear-gradient(100deg, transparent, rgba(255, 255, 255, 0.45), transparent);
        transform: skewX(-20deg);
        transition: left 0.6s ease;
        pointer-events: none;
    }
    .mw-hero .mw-hero__submit:hover::after { left: 130%; }
}
/* Computers: one line — text left, buttons right. */
@media (min-width: 992px) {
    .mw-hero__ai, .mw-hero__ai-note { flex-wrap: nowrap; }
}
@media (prefers-reduced-motion: reduce) {
    .mw-hero__ai-spark svg, .mw-hero__ai-ask, .mw-hero__ai-note,
    .mw-hero__ai-w, .mw-hero__ai-w.is-name, .mw-hero__ai-hl, .mw-hero__ai-hl::after, .mw-hero__ai-name,.mw-hero__ai-spark, .mw-hero__ai-spark::before { animation: none; }
}
/* Phones: the hero panel is on white — dark text, the gradient pill stays. */
@media (max-width: 767px) {
    .mw-hero__ai { flex-direction: column; gap: 12px; margin: 16px 0 0; font-size: 13px; text-align: center; white-space: normal; }
    .mw-hero__ai-note { justify-content: center; color: #141415; }
    .mw-hero__ai-text { color: #141415; text-shadow: none; }
    .mw-hero__ai-hl { background-image: linear-gradient(90deg, #b9233c, #e0702f, #b9233c); }
    .mw-hero__ai-hl::after { background: linear-gradient(90deg, #b9233c, #e0702f); }
    .mw-hero__ai-name { background-image: linear-gradient(90deg, #b9233c, #e0702f, #244373, #7a3fd1, #b9233c); filter: none; }
}
</style>
