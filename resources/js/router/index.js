import { createRouter, createWebHistory } from 'vue-router';
import { nextTick } from 'vue';

const routes = [
    {
        path: '/',
        name: 'home',
        component: () => import('../pages/Home.vue'),
        meta: {
            title: 'MW Realty | Your Trusted Partner in Finding the Best Properties',
            bodyClass: 'home-page',
            activeNav: 'home',
            headerVariant: 'home',
            activeBottom: 'home',
            isHome: true,
        },
    },
    {
        path: '/about',
        name: 'about',
        component: () => import('../pages/About.vue'),
        meta: { title: 'About Us | MW Realty', bodyClass: 'about-page', activeNav: 'about' },
    },
    {
        path: '/commercial',
        name: 'commercial',
        component: () => import('../pages/Commercial.vue'),
        meta: { title: 'Commercial Properties | MW Realty', bodyClass: 'agents-page commercial-page', activeNav: 'commercial' },
    },
    {
        // Same page and filters as /commercial, results on a map (PropertyMap.vue).
        path: '/commercial/map',
        name: 'commercial-map',
        component: () => import('../pages/Commercial.vue'),
        meta: { title: 'Commercial Properties on Map | MW Realty', bodyClass: 'agents-page commercial-page map-view-page', activeNav: 'commercial', mapView: true },
    },
    {
        path: '/agents',
        name: 'agents',
        component: () => import('../pages/Agents.vue'),
        meta: { title: 'Our Agent | MW Realty', bodyClass: 'agents-page', activeNav: 'agents' },
    },
    {
        path: '/agent-details/:slug',
        name: 'agent-details',
        component: () => import('../pages/AgentDetails.vue'),
        meta: { title: 'Agent Details | MW Realty', bodyClass: 'agents-page agent-details-page', activeNav: 'agents' },
    },
    { path: '/agent-login', redirect: '/login' },
    { path: '/agent-signup', redirect: '/signup' },
    {
        path: '/agencies',
        name: 'agencies',
        component: () => import('../pages/Agencies.vue'),
        meta: { title: 'Our Agencies | MW Realty', bodyClass: 'agents-page agencies-page', activeNav: 'agencies' },
    },
    {
        path: '/agency-details/:slug',
        name: 'agency-details',
        component: () => import('../pages/AgencyDetails.vue'),
        meta: { title: 'Agency Details | MW Realty', bodyClass: 'agents-page agency-details-page', activeNav: 'agencies' },
    },
    { path: '/agency-login', redirect: '/login' },
    { path: '/agency-signup', redirect: '/signup' },
    {
        path: '/blogs',
        name: 'blogs',
        component: () => import('../pages/Blogs.vue'),
        meta: { title: 'Blog | MW Realty', bodyClass: 'agents-page blogs-page', activeNav: 'blogs' },
    },
    {
        path: '/blog-details/:slug',
        name: 'blog-details',
        component: () => import('../pages/BlogDetails.vue'),
        meta: { title: 'Blog Details | MW Realty', bodyClass: 'agents-page blog-details-page', activeNav: 'blogs' },
    },
    {
        path: '/market-insights',
        name: 'market-insights',
        component: () => import('../pages/MarketInsights.vue'),
        meta: { title: 'Market Insights | MW Realty', bodyClass: 'agents-page market-insights-page', activeNav: 'market-insights' },
    },
    {
        path: '/market-insights/:slug',
        name: 'market-insight-details',
        component: () => import('../pages/MarketInsightDetails.vue'),
        meta: { title: 'Market Insights | MW Realty', bodyClass: 'agents-page market-insight-details-page', activeNav: 'market-insights' },
    },
    {
        path: '/careers',
        name: 'careers',
        component: () => import('../pages/Careers.vue'),
        meta: { title: 'Careers | MW Realty', bodyClass: 'agents-page careers-page', activeNav: 'careers' },
    },
    {
        path: '/careers/:slug',
        name: 'career-details',
        component: () => import('../pages/CareerDetails.vue'),
        meta: { title: 'Careers | MW Realty', bodyClass: 'agents-page career-details-page', activeNav: 'careers' },
    },
    // Calculators: one page (Calculator.vue), meta.calculator picks which — see useCalculatorLinks.
    { path: '/mortgage-calculator', name: 'mortgage-calculator', component: () => import('../pages/Calculator.vue'), meta: { assistantQuery: { price: 'number' }, title: 'Mortgage Calculator | MW Realty', bodyClass: 'agents-page calculator-page', activeNav: 'calculators', calculator: 'mortgage' } },
    { path: '/eligibility-calculator', name: 'eligibility-calculator', component: () => import('../pages/Calculator.vue'), meta: { title: 'Mortgage Eligibility Calculator | MW Realty', bodyClass: 'agents-page calculator-page', activeNav: 'calculators', calculator: 'eligibility' } },
    { path: '/rent-vs-buy-calculator', name: 'rent-vs-buy-calculator', component: () => import('../pages/Calculator.vue'), meta: { title: 'Rent vs Buy Calculator | MW Realty', bodyClass: 'agents-page calculator-page', activeNav: 'calculators', calculator: 'rent-vs-buy' } },
    { path: '/refinance-calculator', name: 'refinance-calculator', component: () => import('../pages/Calculator.vue'), meta: { title: 'Mortgage Refinance Calculator | MW Realty', bodyClass: 'agents-page calculator-page', activeNav: 'calculators', calculator: 'refinance' } },
    {
        path: '/contact',
        name: 'contact',
        component: () => import('../pages/Contact.vue'),
        meta: { title: 'Contact Us | MW Realty', bodyClass: 'contact-page', activeNav: 'contact' },
    },
    {
        path: '/login',
        name: 'login',
        component: () => import('../pages/Login.vue'),
        // assistantQuery: URL options the AI assistant may open the page with (validated server-side, see PageContext).
        meta: { title: 'Login | MW Realty', bodyClass: 'agents-page login-page', activeBottom: 'login', assistantQuery: { type: ['user', 'agent'] } },
    },
    {
        path: '/signup',
        name: 'signup',
        component: () => import('../pages/Signup.vue'),
        meta: { title: 'Sign Up | MW Realty', bodyClass: 'agents-page signup-page', assistantQuery: { type: ['user', 'agent', 'agency'] } },
    },
    {
        path: '/verify-email',
        name: 'verify-otp',
        component: () => import('../pages/VerifyOtp.vue'),
        meta: { assistant: false, title: 'Verify Your Email | MW Realty', bodyClass: 'agents-page login-page' },
    },
    {
        path: '/forgot-password',
        name: 'forgot-password',
        component: () => import('../pages/ForgotPassword.vue'),
        meta: { title: 'Forgot Password | MW Realty', bodyClass: 'agents-page login-page' },
    },
    {
        path: '/reset-password',
        name: 'reset-password',
        component: () => import('../pages/ResetPassword.vue'),
        meta: { assistant: false, title: 'Reset Password | MW Realty', bodyClass: 'agents-page login-page' },
    },
    {
        path: '/profile',
        name: 'profile',
        component: () => import('../pages/Profile.vue'),
        meta: { title: 'My Account | MW Realty', bodyClass: 'agents-page profile-page' },
    },
    {
        path: '/properties',
        name: 'properties-dubai',
        component: () => import('../pages/PropertiesDubai.vue'),
        meta: { title: 'Properties in Dubai | MW Realty', bodyClass: 'agents-page properties-dubai-page' },
    },
    {
        // Same page and filters as /properties, results on a map (PropertyMap.vue).
        path: '/properties/map',
        name: 'properties-map',
        component: () => import('../pages/PropertiesDubai.vue'),
        meta: { title: 'Properties on Map | MW Realty', bodyClass: 'agents-page properties-dubai-page map-view-page', mapView: true },
    },
    {
        // Same listing page and design, showing every premium (CRM-featured) listing —
        // residential and commercial, each card tagged with which it is. See PropertiesDubai.vue `premium`.
        path: '/premium-properties',
        name: 'premium-properties',
        component: () => import('../pages/PropertiesDubai.vue'),
        meta: { title: 'Premium Properties | MW Realty', bodyClass: 'agents-page properties-dubai-page premium-properties-page', premium: true },
    },
    {
        // Home "Realty Property" view-all: Super Admin's Marketing Properties list, in its order.
        path: '/marketing-properties',
        name: 'marketing-properties',
        component: () => import('../pages/PropertiesDubai.vue'),
        meta: { title: 'Realty Properties | MW Realty', bodyClass: 'agents-page properties-dubai-page premium-properties-page', marketing: true },
    },
    {
        path: '/marketing-properties/map',
        name: 'marketing-properties-map',
        component: () => import('../pages/PropertiesDubai.vue'),
        meta: { assistant: false, title: 'Realty Properties on Map | MW Realty', bodyClass: 'agents-page properties-dubai-page premium-properties-page map-view-page', marketing: true, mapView: true },
    },
    {
        path: '/premium-properties/map',
        name: 'premium-properties-map',
        component: () => import('../pages/PropertiesDubai.vue'),
        meta: { assistant: false, title: 'Premium Properties on Map | MW Realty', bodyClass: 'agents-page properties-dubai-page premium-properties-page map-view-page', premium: true, mapView: true },
    },
    {
        path: '/property-details/:slug',
        name: 'property-details',
        component: () => import('../pages/PropertyDetails.vue'),
        meta: { title: 'Property Details | MW Realty', bodyClass: 'agents-page property-details-page' },
    },
    // Backup of the previous property page design (PropertyDetailsOld.vue).
    {
        path: '/old-property-details/:slug',
        name: 'old-property-details',
        component: () => import('../pages/PropertyDetailsOld.vue'),
        meta: { title: 'Property Details | MW Realty', bodyClass: 'agents-page property-details-page' },
    },
    {
        // Cinematic walkthrough on its own (opened in a new tab from the property gallery); no header/footer.
        path: '/property-details/:slug/walkthrough',
        name: 'property-walkthrough',
        component: () => import('../pages/PropertyWalkthrough.vue'),
        meta: { title: 'Cinematic walkthrough | MW Realty', bodyClass: 'property-walkthrough-page', bare: true, assistant: false },
    },
    {
        // Up to five listings side by side (?slugs=a,b,c) — picked with "Compare" on cards / the property page.
        path: '/compare',
        name: 'compare',
        component: () => import('../pages/Compare.vue'),
        meta: { title: 'Compare Properties | MW Realty', bodyClass: 'agents-page compare-page' },
    },
    {
        path: '/cross-border-compare',
        name: 'cross-border-compare',
        component: () => import('../pages/CrossBorderCompare.vue'),
        meta: { title: 'Cross-border Comparison | MW Realty', bodyClass: 'agents-page compare-page' },
    },
    {
        path: '/terms-and-conditions',
        name: 'terms-and-conditions',
        component: () => import('../pages/LegalPage.vue'),
        meta: { title: 'Terms and Conditions | MW Realty', bodyClass: 'agents-page terms-page', legalKey: 'terms' },
    },
    {
        path: '/privacy-policy',
        name: 'privacy-policy',
        component: () => import('../pages/LegalPage.vue'),
        meta: { title: 'Privacy Policy | MW Realty', bodyClass: 'agents-page terms-page', legalKey: 'privacy' },
    },
    {
        path: '/security-policy',
        name: 'security-policy',
        component: () => import('../pages/LegalPage.vue'),
        meta: { title: 'Security Policy | MW Realty', bodyClass: 'agents-page terms-page', legalKey: 'security' },
    },
    {
        path: '/cookie-settings',
        name: 'cookie-settings',
        component: () => import('../pages/LegalPage.vue'),
        meta: { title: 'Cookie Settings | MW Realty', bodyClass: 'agents-page terms-page', legalKey: 'cookie' },
    },
    {
        path: '/thank-you',
        name: 'thank-you',
        component: () => import('../pages/ThankYou.vue'),
        meta: { assistant: false, title: 'Thank You | MW Realty', bodyClass: 'agents-page thank-you-page' },
    },
    {
        path: '/:pathMatch(.*)*',
        name: 'not-found',
        // Also serves "Blog design" landing pages (/{slug}) — see LandingOrNotFound.vue.
        component: () => import('../pages/LandingOrNotFound.vue'),
        meta: { title: 'Page Not Found | MW Realty', bodyClass: 'agents-page not-found-page' },
    },
];

// The browser's own scroll-restoration remembers the scrollY from before a hard
// reload and jumps straight there as soon as the page repaints — but this is a
// lazily-mounted SPA, so that jump fires before the async page chunk has mounted
// and grown the page to its real height, landing wherever the (still mostly
// empty) page happens to be tall enough at that instant, usually the footer.
// Every load (including a reload) should always land at the top instead, so
// this is disabled outright rather than replaced with our own restoration.
if ('scrollRestoration' in window.history) {
    window.history.scrollRestoration = 'manual';
}

const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior(to, from, savedPosition) {
        if (savedPosition) return savedPosition;
        if (to.hash) return { el: to.hash };
        return { top: 0 };
    },
});

// assets/js/script.js (sliders, reveal-on-scroll, tabs, dropdowns, galleries…) only
// scans the DOM once on the initial DOMContentLoaded, before this router's lazy-loaded
// page component has mounted — so none of it would ever wire up otherwise. Its
// window.MWRealty.refresh is safe to call again after every navigation.
router.afterEach(() => {
    nextTick(() => {
        window.MWRealty && window.MWRealty.refresh();
    });
    sessionStorage.removeItem('mw-chunk-reload');
});

// Every page's lazy component() import() fetches a content-hashed JS file (e.g.
// Home-BaOxiTGJ.js) by the exact name the CURRENTLY LOADED index.html was built with. Once a
// newer deploy overwrites those files with new hashes, a tab left open from before that deploy
// gets a 404 the instant someone clicks a nav link — Vue Router surfaces this as a rejected
// navigation, so the click silently does nothing instead of erroring visibly. A full reload
// fetches the current index.html (with current hashes) and then the same link works — the
// sessionStorage guard stops a reload loop if the failure is for some other, unrelated reason.
router.onError((error, to) => {
    const isStaleChunk = /Failed to fetch dynamically imported module|error loading dynamically imported module|Importing a module script failed/i.test(error.message);
    if (isStaleChunk && !sessionStorage.getItem('mw-chunk-reload')) {
        sessionStorage.setItem('mw-chunk-reload', '1');
        window.location.href = to.fullPath;
    }
});

export default router;
