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

const route = router.currentRoute;

const pageType = computed(() => TYPE_BY_ROUTE[route.value.name] || 'other');
const isListing = computed(() => ['listing', 'map'].includes(pageType.value));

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
        const filters = {};
        LISTING_KEYS.forEach((key) => { if (route.value.query[key]) filters[key] = String(route.value.query[key]); });
        page.filters = filters;
    }
    return page;
}

/**
 * Puts a search on the listing page: the filters the assistant worked out replace the page's own
 * (sorting and other non-filter keys stay). On the listing / map page it filters in place — the page
 * reloads its results from the URL; anywhere else it opens /properties with them.
 */
function applyListingQuery(listingQuery) {
    if (isListing.value) {
        const keep = Object.fromEntries(Object.entries(route.value.query).filter(([key]) => !LISTING_KEYS.includes(key) && key !== 'page'));
        return router.replace({ path: route.value.path, query: { ...keep, ...listingQuery } });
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
    return { route, pageType, isListing, pageContext, applyListingQuery, spotlight };
}
