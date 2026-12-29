import { computed } from 'vue';
import router from '../router';
import { guideSections } from './useGuide';

// Which kind of page the visitor is on — sent with every chat message (ChatbotController `page`, see
// App\Services\Chatbot\PageContext), and what the assistant's chips and nudges are chosen by.
const TYPE_BY_ROUTE = {
    home: 'home',
    'properties-dubai': 'listing', 'premium-properties': 'listing', 'marketing-properties': 'listing',
    'properties-map': 'map', 'premium-properties-map': 'map', 'marketing-properties-map': 'map',
    'property-details': 'property',
    commercial: 'commercial', 'commercial-map': 'commercial',
    agents: 'agents', 'agent-details': 'agent',
    agencies: 'agencies', 'agency-details': 'agency',
    'mortgage-calculator': 'calculator', 'eligibility-calculator': 'calculator',
    'rent-vs-buy-calculator': 'calculator', 'refinance-calculator': 'calculator',
    'market-insights': 'market_insights', 'market-insight-details': 'market_insights',
    compare: 'compare',
    blogs: 'blog', 'blog-details': 'blog',
    contact: 'contact',
};

// The listing page's own URL filter keys (PropertiesDubai.vue) — the ones the assistant reads and sets.
export const LISTING_KEYS = [
    'listing_type', 'location', 'city', 'community', 'property_type', 'bedrooms', 'bathrooms',
    'completion_status', 'furnishing', 'category', 'min_price', 'max_price', 'min_sqft', 'max_sqft',
];
// The ones it only reads: a search can't hold them, so they stay as the visitor set them.
const READ_ONLY_KEYS = ['category', 'max_sqft'];
// Keys that hold one requirement together: changing one of them by hand is changing that requirement.
const SHARED_KEYS = [['location', 'city', 'community'], ['listing_type', 'completion_status']];
const FILTER_GROUPS = [
    ...SHARED_KEYS,
    ...LISTING_KEYS.filter((key) => !READ_ONLY_KEYS.includes(key) && !SHARED_KEYS.flat().includes(key)).map((key) => [key]),
];
const RANGES = [['min_price', 'max_price'], ['min_sqft', 'max_sqft']];

/** The listing page's URL query with the filter names older links use brought up to date. */
export function currentListingQuery(rawQuery) {
    const query = { ...rawQuery };
    // Older links: category=sale|rent|off_plan meant purpose, completion= and min_area/max_area= were renamed.
    if (['sale', 'rent'].includes(query.category)) { query.listing_type ??= query.category; delete query.category; }
    if (query.category === 'off_plan') { query.completion_status ??= 'off_plan'; delete query.category; }
    if (query.completion) { query.completion_status ??= query.completion; delete query.completion; }
    if (query.min_area) { query.min_sqft ??= query.min_area; delete query.min_area; }
    if (query.max_area) { query.max_sqft ??= query.max_area; delete query.max_area; }
    return query;
}

/** The LISTING_KEYS filters in a URL query, as strings. */
function listingFilters(rawQuery) {
    const query = currentListingQuery(rawQuery);
    return Object.fromEntries(LISTING_KEYS.filter((key) => query[key]).map((key) => [key, String(query[key])]));
}

const route = router.currentRoute;

const isListingRoute = (name) => ['listing', 'map'].includes(TYPE_BY_ROUTE[name]);
const pageType = computed(() => TYPE_BY_ROUTE[route.value.name] || 'other');
const isListing = computed(() => isListingRoute(route.value.name));

// Filters the visitor removed on the listing page by hand ({ key: when }), sent with the next message so
// the assistant drops them too. Opening the listing page without filters isn't removing them. Kept for a reload.
const REMOVED_KEY = 'mw-chat-removed-filters';
const removed = readRemoved();
let applying = false; // the assistant is changing the filters, not the visitor

function readRemoved() {
    try { return JSON.parse(window.sessionStorage.getItem(REMOVED_KEY)) || {}; } catch { return {}; }
}
function saveRemoved() {
    try { window.sessionStorage.setItem(REMOVED_KEY, JSON.stringify(removed)); } catch { /* private mode etc. */ }
}
const removedFilters = () => ({ ...removed });

/** The assistant knows about these now; one removed again since (another time) stays for the next message. */
function forgetRemoved(sent) {
    Object.keys(sent).forEach((key) => { if (removed[key] === sent[key]) delete removed[key]; });
    saveRemoved();
}

router.afterEach((to, from, failure) => {
    if (failure || to.name !== from.name || !isListingRoute(to.name)) return;
    const before = listingFilters(from.query);
    const now = listingFilters(to.query);
    LISTING_KEYS.forEach((key) => {
        if (applying) {
            if (now[key]) delete removed[key];
            return;
        }
        // "Ready" isn't a purpose the assistant holds, so taking it off removes nothing there.
        const held = before[key] && !(key === 'completion_status' && before[key] !== 'off_plan');
        if (held && !now[key]) removed[key] = Date.now();
    });
    saveRemoved();
});

// Routes that aren't places to send someone (password-reset steps, thank-you, 404, map duplicates of
// a list page) carry meta.assistant: false in the router.
const pageTitle = (route) => String(route.meta.title || '').replace(/\s*\|\s*MW Realty\s*$/, '').trim();

/** The website's pages the assistant can open: every public route without a :param, from the router itself. */
function sitePages() {
    return router.getRoutes()
        .filter((r) => r.meta?.title && r.meta.assistant !== false && !r.path.includes(':'))
        .map((r) => ({ path: r.path, title: pageTitle(r), ...(r.meta.assistantQuery ? { query: r.meta.assistantQuery } : {}) }));
}

/** The `page` field of a chat message. */
function pageContext() {
    const page = { type: pageType.value, title: document.title, site_pages: sitePages(), sections: guideSections() };
    if (pageType.value === 'property') page.slug = String(route.value.params.slug || '');
    if (isListing.value) {
        const query = currentListingQuery(route.value.query);
        page.filters = listingFilters(route.value.query);
        page.other_filters = Object.keys(query).filter((key) => query[key] && !LISTING_KEYS.includes(key) && !['sort', 'page'].includes(key));
        // These two list only part of the listings, so they can show fewer homes than the assistant counts.
        if (route.value.meta.premium) page.scope = 'premium';
        if (route.value.meta.marketing) page.scope = 'marketing';
    }
    page.removed = Object.keys(removed);
    return page;
}

/** A reply's filters, except that what the visitor changed by hand since the question (`sent`: the filters then) stays as it is now. */
function keepHandChanges(listingQuery, sent) {
    const now = listingFilters(route.value.query);
    const changed = (key) => (now[key] || '') !== (sent[key] || '');
    const query = { ...listingQuery };
    FILTER_GROUPS.filter((group) => group.some(changed)).flat().forEach((key) => {
        if (now[key]) query[key] = now[key];
        else delete query[key];
    });
    // A limit from the reply that contradicts one just set by hand would match nothing.
    RANGES.forEach(([min, max]) => {
        const highest = max in query ? query[max] : now[max];
        if (!(Number(query[min]) > Number(highest))) return;
        if (now[max] && changed(max) && !changed(min)) delete query[min];
        else if (now[min] && changed(min) && !changed(max)) delete query[max];
    });
    return query;
}

/**
 * Puts a search on the listing page: the filters the assistant worked out replace the page's own;
 * sorting and every filter it can't set (READ_ONLY_KEYS, "ready", amenities, admin filters …) stay. On the
 * listing / map page it filters in place — the page reloads its results from the URL; anywhere else it opens
 * /properties with them. `remove`: filters it can't set that they asked it to take off.
 */
function applyListingQuery(listingQuery, remove = []) {
    if (isListing.value) {
        const current = currentListingQuery(route.value.query);
        const replaced = (key) => key === 'page' || remove.includes(key) || (LISTING_KEYS.includes(key) && !READ_ONLY_KEYS.includes(key)
            && !(key === 'completion_status' && current[key] !== 'off_plan'));
        const keep = Object.fromEntries(Object.entries(current).filter(([key]) => !replaced(key)));
        // A minimum size above the page's old maximum would match nothing — the newer wish wins.
        if (Number(listingQuery.min_sqft) > Number(keep.max_sqft)) delete keep.max_sqft;
        applying = true;
        return router.replace({ path: route.value.path, query: { ...keep, ...listingQuery } }).finally(() => { applying = false; });
    }
    return router.push({ path: '/properties', query: listingQuery });
}

/**
 * Takes the visitor to a section of the page and makes it glow for a moment, so they see where the
 * assistant took them. A property page section is reached through its tab (which does the scrolling
 * with the sticky-header offset); anything else is scrolled into view.
 */
function spotlight(selector) {
    const el = document.querySelector(selector);
    if (!el) return false;
    const tab = el.id ? document.querySelector(`[data-property-tab="${el.id}"]`) : null;
    if (tab) tab.click();
    else el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    el.classList.remove('mw-ai-spotlight');
    void el.offsetWidth; // restart the animation when the same section is picked twice
    el.classList.add('mw-ai-spotlight');
    window.setTimeout(() => el.classList.remove('mw-ai-spotlight'), 2600);
    return true;
}

export function usePageContext() {
    return { route, pageType, isListing, pageContext, applyListingQuery, keepHandChanges, removedFilters, forgetRemoved, spotlight };
}
