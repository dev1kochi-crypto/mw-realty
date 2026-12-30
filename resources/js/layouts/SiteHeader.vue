<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useLanguages } from '../composables/useLanguages';
import { useCurrency } from '../composables/useCurrency';
import { useWishlist } from '../composables/useWishlist';
import { useStaticText } from '../composables/useStaticText';
import { useCalculatorLinks } from '../composables/useCalculatorLinks';

const route = useRoute();
const isHome = computed(() => route.meta.headerVariant === 'home');
const { languages, selectedLanguage, selectLanguage } = useLanguages();
// Prices are stored in AED; the chosen currency only changes how they are shown (see useCurrency).
const { currencies, selectedCurrency, selectCurrency } = useCurrency();
const { t } = useStaticText();

// Buy / Rent are the /properties listing pre-filtered by purpose (PropertiesDubai.vue reads
// ?listing_type=), so they're told apart by the query rather than by a route of their own.
const activeNav = computed(() => {
    if (route.name === 'properties-dubai' || route.name === 'properties-map') {
        return { sale: 'buy', rent: 'rent' }[route.query.listing_type] ?? '';
    }
    return route.meta.activeNav ?? '';
});

const primaryLinks = computed(() => [
    { key: 'home', to: '/', label: t('nav.home') },
    { key: 'buy', to: { path: '/properties', query: { listing_type: 'sale' } }, label: t('nav.buy', 'Buy') },
    { key: 'rent', to: { path: '/properties', query: { listing_type: 'rent' } }, label: t('nav.rent', 'Rent') },
    { key: 'commercial', to: '/commercial', label: t('nav.commercial') },
    { key: 'agents', to: '/agents', label: t('nav.agents') },
    { key: 'agencies', to: '/agencies', label: t('nav.agencies') },
    { key: 'market-insights', to: '/market-insights', label: t('nav.market_insights', 'Market Insights') },
]);

const exploreLinks = computed(() => [
    { key: 'about', to: '/about', label: t('nav.about') },
    { key: 'contact', to: '/contact', label: t('nav.contact') },
    { key: 'blogs', to: '/blogs', label: t('nav.blog', 'Blog') },
    { key: 'careers', to: '/careers', label: t('nav.careers', 'Careers') },
]);

// Calculators menu — every link is a calculator page (route meta.calculator), highlighted by that key.
const { calculators } = useCalculatorLinks();
const calculatorLinks = computed(() => calculators.value.map((c) => ({ key: `calc-${c.key}`, to: c.to, label: c.title })));
const linkActive = (link) => link.key === activeNav.value || link.key === `calc-${route.meta.calculator}`;

// Desktop dropdown menus (Calculators, Explore).
const subMenus = computed(() => [
    { key: 'calculators', label: t('nav.calculators', 'Calculators'), links: calculatorLinks.value },
    { key: 'explore', label: t('nav.explore', 'Explore'), links: exploreLinks.value },
]);
const menuActive = (menu) => menu.links.some(linkActive);

// Each opens on hover/focus via CSS, and on click/tap/keyboard via `openMenu` (touch screens and
// keyboard users have no hover). Closes on navigation, outside click and Esc.
const openMenu = ref(null);
const menuEls = {};
const setMenuEl = (key) => (el) => { menuEls[key] = el; };

watch(() => route.fullPath, () => { openMenu.value = null; closeAccountMenu(); });

function toggleMenu(key) {
    openMenu.value = openMenu.value === key ? null : key;
}

// Only one dropdown at a time: pointing at a menu closes any other that is held open by a click
// (openMenu) or by keyboard focus left inside it (:focus-within).
function onMenuEnter(key) {
    if (openMenu.value && openMenu.value !== key) openMenu.value = null;
    const focused = document.activeElement;
    if (Object.entries(menuEls).some(([k, el]) => k !== key && el?.contains(focused))) focused.blur();
}

// After a link in a menu is clicked the pointer is still over it and the link still has focus,
// so the CSS :hover / :focus-within rules would keep it open. Close it, drop focus, and keep it
// shut until the pointer leaves that item.
const suppressedMenu = ref(null);
function onMenuLinkClick(e, key) {
    if (!e.target.closest('a')) return;
    openMenu.value = null;
    suppressedMenu.value = key;
    document.activeElement?.blur?.();
}
// Cleared on a real pointer move outside the item — not on mouseleave, which also fires when the
// page swap re-lays out the screen under a pointer that has not moved — or when focus moves out of it.
function onPointerMove(e) {
    const el = menuEls[suppressedMenu.value];
    if (el && !el.contains(e.target)) suppressedMenu.value = null;
}
function onFocusIn(e) {
    const el = menuEls[suppressedMenu.value];
    if (el && !el.contains(e.target)) suppressedMenu.value = null;
}

function onDocumentClick(e) {
    const el = menuEls[openMenu.value];
    if (el && !el.contains(e.target)) openMenu.value = null;
}

// Esc closes whichever menu is showing — held open by a click (openMenu), or only by the CSS
// :hover / :focus-within rules — and keeps it shut (like after a link click) until the pointer
// or focus leaves it, with focus back on its trigger.
function onKeydown(e) {
    if (e.key !== 'Escape') return;
    const key = openMenu.value
        || Object.keys(menuEls).find((k) => menuEls[k]?.matches(':hover, :focus-within'));
    if (!key) return;
    openMenu.value = null;
    suppressedMenu.value = key;
    menuEls[key]?.querySelector('.mw-nav__trigger')?.focus();
}

onMounted(() => {
    document.addEventListener('click', onDocumentClick);
    document.addEventListener('keydown', onKeydown);
    document.addEventListener('pointermove', onPointerMove, { passive: true });
    document.addEventListener('focusin', onFocusIn);
});

onBeforeUnmount(() => {
    document.removeEventListener('click', onDocumentClick);
    document.removeEventListener('keydown', onKeydown);
    document.removeEventListener('pointermove', onPointerMove);
    document.removeEventListener('focusin', onFocusIn);
});

const { authenticated, user } = useWishlist();
const firstName = computed(() => (user.value?.name || '').trim().split(/\s+/)[0] || 'Account');

// SiteHeader is mounted once for the whole app (see App.vue), never remounted on navigation —
// so unlike the lang/currency menus (whose script.js widget marks the clicked option
// `.is-selected` and only closes via that same click), Profile/Logout need their own explicit
// close, or the menu would just stay open (Profile, an in-app SPA nav) or hang open during the
// logout request's round-trip.
// Also resets the trigger's aria-expanded — script.js's own close() never runs for these links,
// so without this screen readers keep announcing the closed menu as expanded.
const accountMenuEl = ref(null);
function closeAccountMenu(e) {
    const dd = e?.currentTarget?.closest?.('[data-dropdown]') || accountMenuEl.value;
    if (!dd) return;
    dd.classList.remove('is-open');
    dd.querySelector('[data-dropdown-trigger]')?.setAttribute('aria-expanded', 'false');
}

function logout(e) {
    closeAccountMenu(e);
    // Always end up on /login regardless of the response — a full reload also resets every
    // page's shared session state (this header included), simplest and safest after auth changes
    // (same pattern Login.vue/VerifyOtp.vue already use).
    window.axios.post('/customer/logout').finally(() => {
        window.location.href = '/login';
    });
}
</script>

<template>
    <header class="mw-header" :class="{ 'mw-header--light': !isHome }">
        <div class="container-ctn">
            <div class="mw-header__row">
                <router-link to="/" class="mw-header__logo">
                    <template v-if="isHome">
                        <img src="/frontend/assets/images/logo.png" alt="MW Realty" class="mw-header__logo-img mw-header__logo-img--light">
                        <img src="/frontend/assets/images/logo-dark.png" alt="" class="mw-header__logo-img mw-header__logo-img--color" aria-hidden="true">
                    </template>
                    <img v-else src="/frontend/assets/images/logo-dark.png" alt="MW Realty" class="mw-header__logo-img">
                </router-link>

                <nav :aria-label="t('nav.primary_aria')" v-ai-guide="{ key: 'menu', order: 82, label: t('assistant_guide.targets.menu', 'The main menu: Buy, Rent and Commercial listings, plus Agents, Agencies and Market Insights.') }">
                    <ul class="mw-nav">
                        <li v-for="link in primaryLinks" :key="link.key">
                            <router-link :to="link.to" :class="{ 'is-active': activeNav === link.key }">{{ link.label }}</router-link>
                        </li>
                        <li v-for="menu in subMenus" :key="menu.key" :ref="setMenuEl(menu.key)" class="mw-nav__item--has-sub"
                            v-ai-guide="menu.key === 'calculators' ? { key: 'calculators', order: 84, label: t('assistant_guide.targets.calculators', 'Calculators: work out your mortgage, how much you can borrow, rent vs buy and refinancing.') } : { key: `menu-${menu.key}`, order: 85, label: t('assistant_guide.targets.explore', 'Explore: guides, blogs, careers and more about MW Realty.') }"
                            :class="{ 'is-open': openMenu === menu.key, 'is-suppressed': suppressedMenu === menu.key }"
                            @mouseenter="onMenuEnter(menu.key)"
                            @click="onMenuLinkClick($event, menu.key)">
                            <button
                                type="button"
                                class="mw-nav__trigger"
                                :class="{ 'is-active': menuActive(menu) }"
                                aria-haspopup="true"
                                :aria-expanded="openMenu === menu.key ? 'true' : 'false'"
                                :aria-controls="`nav-${menu.key}-menu`"
                                @click="toggleMenu(menu.key)"
                            >
                                <span>{{ menu.label }}</span>
                                <svg class="mw-nav__chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
                            </button>
                            <ul :id="`nav-${menu.key}-menu`" class="mw-nav__submenu">
                                <li v-for="link in menu.links" :key="link.key">
                                    <router-link :to="link.to" :class="{ 'is-active': linkActive(link) }">{{ link.label }}</router-link>
                                </li>
                            </ul>
                        </li>
                    </ul>
                </nav>

                <div class="mw-header__actions">
                    <div v-if="authenticated" ref="accountMenuEl" class="mw-dropdown" data-dropdown>
                        <button type="button" class="mw-header__login mw-header__account" data-dropdown-trigger>
                            <img v-if="user?.avatar_url" :src="user.avatar_url" alt="" class="mw-header__account-avatar" width="22" height="22">
                            <img v-else src="/frontend/assets/images/icons/user.svg" alt="" width="18" height="18">
                            <span>{{ firstName }}</span>
                            <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" width="12" height="12">
                        </button>
                        <ul class="mw-dropdown__menu mw-header__login-menu" data-dropdown-menu>
                            <li><router-link to="/profile" @click="closeAccountMenu">{{ t('nav.profile') }}</router-link></li>
                            <li><a href="#" @click.prevent="logout">{{ t('nav.logout') }}</a></li>
                        </ul>
                    </div>
                    <router-link v-else to="/login" class="mw-header__login" v-ai-guide="{ key: 'login', order: 86, label: t('assistant_guide.targets.login', 'Log in or sign up to save favourites and searches, or to list your own property.') }">
                        <img src="/frontend/assets/images/icons/user.svg" alt="" width="18" height="18">
                        <span>{{ t('nav.login') }}</span>
                    </router-link>
                    <div v-if="languages.length > 1" class="mw-dropdown" data-dropdown v-ai-guide="{ key: 'language', order: 88, label: t('assistant_guide.targets.language', 'Change the website language here.') }">
                        <button type="button" class="mw-header__lang" data-dropdown-trigger>
                            <img v-if="selectedLanguage?.flag_url" :src="selectedLanguage.flag_url" alt="" class="mw-header__lang-flag" width="22" height="16">
                            <span>{{ selectedLanguage?.code?.toUpperCase() }}</span>
                            <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" width="14" height="14">
                        </button>
                        <ul class="mw-dropdown__menu" data-dropdown-menu>
                            <li v-for="lang in languages" :key="lang.id">
                                <button type="button" :class="{ 'is-selected': selectedLanguage?.id === lang.id }" data-dropdown-option @click="selectLanguage(lang)">{{ lang.name }}</button>
                            </li>
                        </ul>
                    </div>
                    <div class="mw-dropdown" data-dropdown v-ai-guide="{ key: 'currency', order: 89, label: t('assistant_guide.targets.currency', 'Show prices in your own currency.') }">
                        <button type="button" class="mw-header__currency" data-dropdown-trigger :aria-label="t('nav.currency_aria', 'Currency')">
                            <span>{{ selectedCurrency.code }}</span>
                            <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" width="14" height="14">
                        </button>
                        <ul class="mw-dropdown__menu" data-dropdown-menu>
                            <li v-for="currency in currencies" :key="currency.code">
                                <button type="button" :class="{ 'is-selected': selectedCurrency.code === currency.code }" :title="currency.name" data-dropdown-option @click="selectCurrency(currency.code)">{{ currency.code }}</button>
                            </li>
                        </ul>
                    </div>
                    <button type="button" class="mobile-menu-toggle" :data-guide-menu="t('assistant_guide.targets.menu_button', 'The menu: every page, the calculators, login, language and currency.')" data-bs-toggle="offcanvas" data-bs-target="#mobile-nav" :aria-label="t('nav.open_menu_aria')" aria-controls="mobile-nav" aria-expanded="false">
                        <svg viewBox="0 0 24 24" fill="none"><path d="M3 6h18M3 12h18M3 18h18" stroke-width="2" stroke-linecap="round"/></svg>
                    </button>
                </div>
            </div>
        </div>
    </header>

    <div class="offcanvas offcanvas-end mw-mobile-nav" tabindex="-1" id="mobile-nav" aria-labelledby="mobileNavLabel">
        <div class="offcanvas-header mw-mobile-nav__top">
            <router-link to="/" class="mw-mobile-nav__logo" id="mobileNavLabel">
                <img src="/frontend/assets/images/logo-dark.png" alt="MW Realty">
            </router-link>
            <button type="button" class="mw-mobile-nav__close" data-bs-dismiss="offcanvas" :aria-label="t('nav.close_menu_aria')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>
        <div class="offcanvas-body mw-mobile-nav__body">
            <nav :aria-label="t('nav.mobile_aria')">
                <ul>
                    <li v-for="link in primaryLinks" :key="link.key">
                        <router-link :to="link.to" :class="{ 'is-active': activeNav === link.key }">{{ link.label }}</router-link>
                    </li>
                    <li v-for="link in exploreLinks" :key="link.key">
                        <router-link :to="link.to" :class="{ 'is-active': activeNav === link.key }">{{ link.label }}</router-link>
                    </li>
                    <li v-for="link in calculatorLinks" :key="link.key">
                        <router-link :to="link.to" :class="{ 'is-active': linkActive(link) }">{{ link.label }}</router-link>
                    </li>
                </ul>
            </nav>
            <div class="mw-mobile-nav__foot">
                <div class="mw-mobile-nav__login-options">
                    <template v-if="authenticated">
                        <router-link to="/profile" class="mw-mobile-nav__login-option">
                            <span>{{ firstName }} — {{ t('nav.profile') }}</span>
                            <img v-if="user?.avatar_url" :src="user.avatar_url" alt="" width="24" height="24" class="mw-mobile-nav__login-avatar">
                        </router-link>
                        <a href="#" class="mw-mobile-nav__login-option" @click.prevent="logout">{{ t('nav.logout') }}</a>
                    </template>
                    <router-link v-else to="/login" class="mw-mobile-nav__login-option">{{ t('nav.login') }}</router-link>
                </div>
                <div class="mw-mobile-nav__prefs">
                    <div v-if="languages.length > 1" class="mw-dropdown" data-dropdown>
                        <button type="button" class="mw-header__lang" data-dropdown-trigger>
                            <img v-if="selectedLanguage?.flag_url" :src="selectedLanguage.flag_url" alt="" class="mw-header__lang-flag" width="22" height="16">
                            <span>{{ selectedLanguage?.code?.toUpperCase() }}</span>
                            <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" width="14" height="14">
                        </button>
                        <ul class="mw-dropdown__menu" data-dropdown-menu>
                            <li v-for="lang in languages" :key="lang.id">
                                <button type="button" :class="{ 'is-selected': selectedLanguage?.id === lang.id }" data-dropdown-option @click="selectLanguage(lang)">{{ lang.name }}</button>
                            </li>
                        </ul>
                    </div>
                    <div class="mw-dropdown" data-dropdown>
                        <button type="button" class="mw-header__currency" data-dropdown-trigger :aria-label="t('nav.currency_aria', 'Currency')">
                            <span>{{ selectedCurrency.code }}</span>
                            <img src="/frontend/assets/images/icons/chevron-down.svg" alt="" width="14" height="14">
                        </button>
                        <ul class="mw-dropdown__menu" data-dropdown-menu>
                            <li v-for="currency in currencies" :key="currency.code">
                                <button type="button" :class="{ 'is-selected': selectedCurrency.code === currency.code }" :title="currency.name" data-dropdown-option @click="selectCurrency(currency.code)">{{ currency.code }}</button>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<style>
/* Dropdown labels (e.g. "Rent vs Buy Calculator") stay on one line; the panel grows to fit. */
header .mw-nav__submenu { width: max-content; }
header .mw-nav__submenu a { white-space: nowrap; }

/* Dropdowns: after a link is clicked, stay closed (despite :hover / :focus-within) until the pointer leaves. */
header .mw-nav__item--has-sub.is-suppressed:not(.is-open) .mw-nav__submenu,
header .mw-nav__item--has-sub.is-suppressed:not(.is-open) .mw-nav__submenu .mw-nav__submenu {
    opacity: 0;
    visibility: hidden;
    pointer-events: none;
    transform: translate(-50%, -6px) scale(0.97);
}

/* An open language / currency / account menu sits above the assistant (NoorShell robot, speech bubble and
   dock, AssistantSpot hint: z-index 3965-3986), which covered the options: a click then closed the menu and
   chose nothing. The options also take clicks from the first moment the menu shows, not a frame later. */
header:has(.mw-dropdown.is-open) { z-index: 3988; }
header .mw-dropdown.is-open .mw-dropdown__menu { transition: opacity 0.18s ease, transform 0.18s ease, visibility 0s; }
/* The side menu (below 1200px) gets the same place, with its backdrop: the assistant covered its options and links. */
.mw-mobile-nav.offcanvas { z-index: 3989; }
.mw-mobile-nav.offcanvas:is(.showing, .show, .hiding) ~ .offcanvas-backdrop { z-index: 3988; }
</style>
