<template>
    <main class="mw-xb">
        <div class="mw-about-progress" aria-hidden="true"><span></span></div>

        <section class="mw-about-hero">
            <div class="mw-about-hero__band">
                <div class="container-ctn">
                    <h1 class="mw-about-title" data-reveal>{{ t('cross_border.title', 'Cross-border Comparison') }}</h1>
                </div>
            </div>
            <nav class="mw-about-crumb" :aria-label="t('compare.breadcrumb_aria', 'Breadcrumb')">
                <div class="container-ctn">
                    <p><router-link to="/">{{ t('compare.breadcrumb_home', 'Home') }}</router-link><span class="mw-about-crumb__sep"> / </span><router-link to="/compare">{{ t('compare.title', 'Compare Properties') }}</router-link><span class="mw-about-crumb__sep"> / </span><span>{{ t('cross_border.title', 'Cross-border Comparison') }}</span></p>
                </div>
            </nav>
        </section>

        <section class="mw-xb__body">
            <div class="container-ctn">
                <div class="mw-xb__intro">
                    <h2>{{ t('cross_border.heading', 'Compare homes across countries') }}</h2>
                    <p>{{ t('cross_border.lead', 'Fill the slots with properties from any country — the comparison builds itself below, with every price in your currency.') }}</p>
                </div>

                <div v-if="filled" class="mw-xb__tools" v-ai-guide="smallWindow ? { key: 'cross-border-tools', order: 10, label: t('assistant_guide.targets.cross_border_tools', 'Show only the rows that differ, or unlock buying costs, rental yields and market data.') } : null">
                    <label class="mw-xb__check"><input v-model="differencesOnly" type="checkbox"> {{ t('compare.differences_only', 'Only show differences') }}</label>
                    <div v-if="locked" class="mw-xb__unlock">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2" /><path d="M8 11V7a4 4 0 0 1 8 0v4" /></svg>
                        <p>{{ t('compare.unlock_bar', 'Buying costs, total cash needed, rental yields and market data are hidden.') }}</p>
                        <button type="button" @click="unlockOpen = true">{{ t('compare.unlock_cta', 'Unlock full comparison') }}</button>
                    </div>
                </div>
                <div class="mw-xb__board" v-ai-guide="smallWindow ? { key: 'cross-border-board', order: 20, label: t('assistant_guide.targets.cross_border_board', 'Your picks side by side. Tap “Add property”, choose a country and pick a listing — add at least two to compare. On a phone, swipe sideways to see every column.') } : null">
                    <div class="mw-xb__scroll">
                        <table class="mw-xb__table">
                            <thead>
                                <tr>
                                    <th scope="col" class="mw-xb__corner">
                                        <span>{{ t('cross_border.your_picks', 'Your picks') }}</span>
                                        <small>{{ filled }} / {{ maxItems }}</small>
                                        <button v-if="filled" type="button" class="mw-xb__clear" @click="clearPicks">{{ t('compare.clear', 'Clear') }}</button>
                                    </th>
                                    <th v-for="(s, i) in slots" :key="s ? key(s) : `empty${i}`" scope="col" class="mw-xb__slot-cell">
                                        <!-- Filled slot -->
                                        <div v-if="s" class="mw-xb__slot">
                                            <div class="mw-xb__slot-photo">
                                                <img v-if="s.image" :src="s.image" :alt="s.name">
                                                <span class="mw-xb__badge">{{ countryName(s.country) }}</span>
                                                <button type="button" class="mw-xb__remove" :aria-label="`${t('compare.remove', 'Remove')} ${s.name}`" @click="removePick(s)">&times;</button>
                                            </div>
                                            <strong class="mw-xb__slot-name">{{ s.name }}</strong>
                                            <span class="mw-xb__slot-price">{{ dataOf(s) ? money(dataOf(s).price, dataOf(s).currency) : '…' }}</span>
                                            <button type="button" class="mw-xb__swap" @click="openPicker(i)">{{ t('cross_border.change', 'Change') }}</button>
                                        </div>
                                        <!-- Empty slot -->
                                        <button v-else type="button" class="mw-xb__add" @click="openPicker(i)">
                                            <span class="mw-xb__add-plus" aria-hidden="true">+</span>
                                            <strong>{{ t('cross_border.add_property', 'Add property') }}</strong>
                                            <small>{{ t('cross_border.any_country', 'from any country') }}</small>
                                        </button>
                                    </th>
                                </tr>
                            </thead>
                            <template v-if="filled">
                                <tbody v-for="section in visibleSections" :key="section.key">
                                    <tr class="mw-xb__section">
                                        <th :colspan="maxItems + 1" scope="colgroup">{{ section.title }}</th>
                                    </tr>
                                    <tr v-for="r in section.rows" :key="r.key">
                                        <th scope="row">
                                            {{ r.label }}
                                            <small v-if="r.hint">{{ r.hint }}</small>
                                        </th>
                                        <td v-for="(cell, i) in r.cells" :key="i" :class="{ 'is-best': r.bestIndex === i }">
                                            <template v-if="cell">
                                                <button v-if="cell.locked" type="button" class="mw-xb__locked" :title="t('compare.unlock_cta', 'Unlock full comparison')" @click="unlockOpen = true">
                                                    <span class="mw-xb__locked-value" aria-hidden="true">{{ cell.placeholder }}</span>
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2" /><path d="M8 11V7a4 4 0 0 1 8 0v4" /></svg>
                                                    <span class="sr-only">{{ t('compare.unlock_cta', 'Unlock full comparison') }}</span>
                                                </button>
                                                <span v-else-if="cell.yes !== undefined" :class="cell.yes ? 'mw-xb__yes' : 'mw-xb__no'">{{ cell.yes ? '✓' : '—' }}</span>
                                                <template v-else>{{ cell.text }}</template>
                                                <small v-if="cell.sub">{{ cell.sub }}</small>
                                                <ul v-if="cell.items && cell.items.length && showFees" class="mw-xb__fees"><li v-for="f in cell.items" :key="f">{{ f }}</li></ul>
                                                <em v-if="r.bestIndex === i" class="mw-xb__best">{{ t('cross_border.best', 'Best') }}</em>
                                            </template>
                                        </td>
                                    </tr>
                                    <tr v-if="section.key === 'price' && !locked">
                                        <th scope="row"></th>
                                        <td :colspan="maxItems" class="mw-xb__fees-toggle">
                                            <button type="button" @click="showFees = !showFees">{{ showFees ? t('compare.hide_fees', 'Hide fee breakdown') : t('compare.show_fees', 'Show fee breakdown') }}</button>
                                        </td>
                                    </tr>
                                </tbody>
                                <tbody>
                                    <tr>
                                        <th scope="row"></th>
                                        <td v-for="(s, i) in slots" :key="s ? key(s) : `l${i}`">
                                            <a v-if="s && dataOf(s)?.url" :href="dataOf(s).url" target="_blank" rel="noopener" class="mw-xb__view">{{ t('cross_border.view', 'View listing') }} ↗</a>
                                        </td>
                                    </tr>
                                </tbody>
                            </template>
                        </table>
                    </div>
                    <p v-if="!filled" class="mw-xb__hint">{{ t('cross_border.start_hint', 'Tap “Add property”, choose a country and pick a listing. Add at least two to compare.') }}</p>
                    <p v-else class="mw-xb__note">{{ t('cross_border.note', 'Prices are in {code}, converted with this website\'s exchange rates — a guide only. Buying costs, taxes and ownership rules differ by country; check with the listing agent.').replace('{code}', selectedCurrency.code) }}</p>
                </div>
            </div>
        </section>

        <CompareUnlockModal v-model:open="unlockOpen" :properties="unlockProperties" :currency="selectedCurrency.code" />

        <!-- Picker: country → search → pick -->
        <Teleport to="body">
            <Transition name="mw-xb-pop">
                <div v-if="pickerOpen" class="mw-xb-pick" role="dialog" aria-modal="true" :aria-label="t('cross_border.add_property', 'Add property')" @click.self="closePicker">
                    <div class="mw-xb-pick__box">
                        <div class="mw-xb-pick__head">
                            <h3>{{ t('cross_border.add_property', 'Add property') }}</h3>
                            <button type="button" class="mw-xb-pick__close" :aria-label="t('common.close', 'Close')" @click="closePicker">&times;</button>
                        </div>

                        <div class="mw-xb-pick__filters">
                            <!-- Country: searchable dropdown (works for any number of countries) -->
                            <div ref="countryEl" class="mw-xb-cty">
                                <button type="button" class="mw-xb-cty__btn" :aria-expanded="countryOpen ? 'true' : 'false'" @click="toggleCountryMenu">
                                    <template v-if="currentCountry"><span>{{ currentCountry.name }}</span></template>
                                    <span v-else>{{ t('cross_border.choose_country', 'Choose country') }}</span>
                                    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" /></svg>
                                </button>
                                <div v-if="countryOpen" class="mw-xb-cty__menu">
                                    <input ref="countryInput" v-model="countryQuery" type="search" class="mw-xb-cty__search" :placeholder="t('cross_border.search_country', 'Search country')">
                                    <ul>
                                        <li v-for="c in countryMatches" :key="c.code">
                                            <button type="button" :class="{ 'is-on': c.code === country }" @click="pickCountry(c.code)">
                                                <span>{{ c.name }}</span>
                                                <small>{{ c.currency }}<template v-if="c.home"> · {{ t('cross_border.this_site', 'this website') }}</template></small>
                                            </button>
                                        </li>
                                        <li v-if="!countryMatches.length" class="mw-xb-cty__none">{{ t('cross_border.no_country', 'No country found') }}</li>
                                    </ul>
                                </div>
                            </div>
                            <label class="mw-xb-pick__q">
                                <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="M20 20l-3.5-3.5" /></svg>
                                <input v-model="filters.q" type="search" :placeholder="t('cross_border.search_placeholder', 'Area, project or keyword')" @input="debouncedSearch">
                            </label>
                            <div class="mw-xb-pick__seg" role="group">
                                <button v-for="o in purposeOptions" :key="o.value" type="button" :class="{ 'is-on': filters.listing_type === o.value }" @click="filters.listing_type = o.value; runSearch()">{{ o.label }}</button>
                            </div>
                            <select v-model.number="filters.beds" class="mw-xb-pick__beds" :aria-label="t('cross_border.beds', 'Bedrooms')" @change="runSearch">
                                <option :value="0">{{ t('cross_border.any_beds', 'Any beds') }}</option>
                                <option v-for="n in 5" :key="n" :value="n">{{ n }}+ {{ t('cross_border.beds_short', 'beds') }}</option>
                            </select>
                        </div>

                        <div ref="listEl" class="mw-xb-pick__list" aria-live="polite">
                            <button v-for="p in results" :key="p.slug" type="button" class="mw-xb-pick__row" :disabled="picked(p)" @click="choose(p)">
                                <img v-if="p.image" :src="p.image" alt="" loading="lazy">
                                <span v-else class="mw-xb-pick__noimg"></span>
                                <span class="mw-xb-pick__info">
                                    <strong>{{ p.name }}</strong>
                                    <small>{{ p.location }}</small>
                                    <small>
                                        <template v-if="p.beds !== null">{{ p.beds }} {{ t('cross_border.beds_short', 'beds') }} · </template>
                                        <template v-if="p.baths !== null">{{ p.baths }} {{ t('cross_border.baths_short', 'baths') }} · </template>
                                        <template v-if="p.size_sqft">{{ fmt(p.size_sqft) }} sq.ft</template>
                                    </small>
                                </span>
                                <span class="mw-xb-pick__price">{{ money(p.price, p.currency) }}</span>
                                <span class="mw-xb-pick__cta">{{ picked(p) ? t('cross_border.added', 'Added') : t('cross_border.select', 'Select') }}</span>
                            </button>
                            <template v-if="loading">
                                <div v-for="n in 3" :key="`s${n}`" class="mw-xb-pick__skeleton" aria-hidden="true"></div>
                            </template>
                            <p v-if="!loading && !results.length && searched" class="mw-xb-pick__empty">{{ searchError || t('cross_border.no_results', 'No listings found — try another area or fewer filters.') }}</p>
                            <div ref="sentinel" class="mw-xb-pick__sentinel" aria-hidden="true"></div>
                        </div>
                    </div>
                </div>
            </Transition>
        </Teleport>
    </main>
</template>

<script setup>
/**
 * Cross-border comparison: 4 slots. Each "Add property" opens a picker — choose a country
 * (Admin › Cross-border Countries; a searchable list, so it works for many countries), search its
 * listings (this database or another country website, via /api/cross-border/*) and pick one.
 * The comparison under the slots fills in as they fill, prices converted to the visitor's currency.
 * Picks are kept in this browser (localStorage), separate from the normal compare list.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useStaticText } from '../composables/useStaticText';
import { useCurrency } from '../composables/useCurrency';
import { useLanguages } from '../composables/useLanguages';
import { useCompareUnlock } from '../composables/useCompareUnlock';
import CompareUnlockModal from '../components/compare/CompareUnlockModal.vue';

const { t } = useStaticText();
const { currencies, selectedCurrency, formatAmount } = useCurrency();
const { selectedLanguage } = useLanguages();
const route = useRoute();

const STORE = 'mw-xb-compare';
const countries = ref([]);
const maxItems = ref(4);

const lang = () => selectedLanguage.value?.code || 'en';
const key = (p) => `${p.country}:${p.slug}`;
const fmt = (n) => Number(n || 0).toLocaleString('en-US');
const countryName = (code) => countries.value.find((c) => c.code === code)?.name || code;

// Money: an amount in `currency` → the visitor's currency (rates are "units per 1 AED").
function toAed(amount, currency) {
    const c = currencies.value.find((x) => x.code === currency);
    return c && Number(c.rate) ? amount / Number(c.rate) : null;
}
function original(amount, currency) { return `${currency} ${fmt(Math.round(amount))}`; }
function money(amount, currency) {
    if (!amount) return t('cross_border.on_request', 'Price on request');
    const aed = toAed(amount, currency);
    return aed === null ? original(amount, currency) : `${selectedCurrency.value.code} ${formatAmount(aed)}`;
}

// ---- Slots (picks kept in this browser) ----
function readPicks() {
    try { const v = JSON.parse(localStorage.getItem(STORE) || '[]'); return Array.isArray(v) ? v.filter((x) => x?.country && x?.slug) : []; } catch { return []; }
}
const selection = ref(readPicks());
watch(selection, (v) => { try { localStorage.setItem(STORE, JSON.stringify(v)); } catch { /* private mode */ } }, { deep: true });
const slots = computed(() => Array.from({ length: maxItems.value }, (_, i) => selection.value[i] || null));
const filled = computed(() => selection.value.length);
const picked = (p) => selection.value.some((s) => key(s) === key(p));
function removePick(p) { selection.value = selection.value.filter((s) => key(s) !== key(p)); }
function clearPicks() { selection.value = []; }

// Full details of the picked listings (one request for all of them). Costs, total cash and market
// figures come back empty (`locked`) until the visitor leaves their details — same unlock as /compare.
const { token: unlockToken, headers: unlockHeaders } = useCompareUnlock();
const locked = ref(false);
const unlockOpen = ref(false);
const details = ref({});
const dataOf = (s) => details.value[key(s)] || null;
let detailId = 0;
async function loadDetails() {
    const id = ++detailId;
    if (!selection.value.length) { details.value = {}; return; }
    try {
        const { data } = await window.axios.get('/api/cross-border/compare', { params: { items: selection.value.map(key).join(','), lang: lang() }, headers: unlockHeaders() });
        if (id !== detailId) return;
        locked.value = !!data.locked;
        details.value = { ...details.value, ...Object.fromEntries((data.items || []).map((p) => [key(p), p])) };
    } catch { /* keep what we have */ }
}
watch([() => selection.value.map(key).join(','), unlockToken], loadDetails);

/* ---------- Comparison rows ---------- */
const D = (p) => p.details || {};
const curOf = (p) => (p.details ? p.details_currency || p.currency : p.currency);
const isRent = (p) => (D(p).listing_type || p.listing_type) === 'rent';
const isSale = (p) => !isRent(p);
const amountOf = (p) => (p.details ? (isRent(p) ? D(p).annual_rent : D(p).price) : p.price);
const plain = (v) => (v === null || v === undefined || v === '' ? '—' : String(v));
const pct = (v, digits = 1) => (v === null || v === undefined ? '—' : `${Number(v).toFixed(digits)}%`);
const cash = (p, v) => (v === null || v === undefined ? '—' : money(v, curOf(p)));
const yes = (v) => ({ yes: !!v, text: v ? 'yes' : 'no' });
const anyListing = () => true;
const picks = computed(() => selection.value.map(dataOf));
const samePurpose = computed(() => new Set(picks.value.filter(Boolean).map((p) => (isRent(p) ? 'rent' : 'sale'))).size <= 1);
const hasSale = computed(() => picks.value.some((p) => p && isSale(p)));

/**
 * One row: a cell per slot (null for an empty slot). `num` = the value to rank by (amounts in AED so
 * countries compare fairly), `best` = 'min' | 'max'. `lock(p)` marks the figures held back until unlock.
 */
function row(key, label, cell, { num, best, hint, purposeBound = false, lock = null, placeholder = null } = {}) {
    const cells = slots.value.map((s) => {
        const p = s && dataOf(s);
        if (!p) return null;
        if (lock && locked.value && p.details) return lock(p) ? { locked: true, placeholder: placeholder || `${selectedCurrency.value.code} 0,000,000` } : { text: '—' };
        return cell(p);
    });
    let bestIndex = -1;
    if (best && num && !(lock && locked.value) && (!purposeBound || samePurpose.value)) {
        const values = slots.value.map((s) => { const p = s && dataOf(s); const v = p ? num(p) : null; return v === null || v === undefined || Number.isNaN(Number(v)) ? null : Number(v); });
        const present = values.filter((v) => v !== null);
        if (present.length >= 2 && new Set(present).size > 1) bestIndex = values.indexOf(best === 'min' ? Math.min(...present) : Math.max(...present));
    }
    return { key, label, hint, cells, bestIndex };
}
const inAed = (p, v) => (v ? toAed(v, curOf(p)) : null);

const sections = computed(() => {
    const list = picks.value.filter(Boolean);
    if (!list.length) return [];

    const price = [
        row('price', t('compare.row_price', 'Price'), (p) => ({
            text: cash(p, amountOf(p)),
            sub: [isRent(p) ? t('compare.per_year', 'per year') : '', amountOf(p) && curOf(p) !== selectedCurrency.value.code ? original(amountOf(p), curOf(p)) : ''].filter(Boolean).join(' · '),
        }), { num: (p) => inAed(p, amountOf(p)), best: 'min', purposeBound: true }),
        row('psf', t('compare.row_psf', 'Price per sq.ft'), (p) => {
            const v = p.details ? D(p).price_psf : p.price_per_sqft;
            return { text: v ? money(v, curOf(p)) : '—' };
        }, { num: (p) => inAed(p, p.details ? D(p).price_psf : p.price_per_sqft), best: 'min', purposeBound: true }),
        row('vs_market', t('compare.row_vs_market', 'Price vs similar in area'), (p) => {
            const v = D(p).market?.vs_market_pct;
            if (v === null || v === undefined) return { text: '—' };
            return { text: v === 0 ? t('compare.in_line', 'In line') : `${Math.abs(v)}% ${v < 0 ? t('compare.below', 'below') : t('compare.above', 'above')}` };
        }, { num: (p) => D(p).market?.vs_market_pct, best: 'min', purposeBound: true, lock: anyListing, placeholder: '00% below' }),
        row('costs', hasSale.value ? t('compare.row_costs', 'Buying / move-in costs') : t('compare.row_move_in', 'Move-in costs'), (p) => ({
            text: cash(p, D(p).costs?.total),
            sub: isRent(p) ? t('compare.move_in_sub', 'agency fee + deposit') : (D(p).emirate_label ? `${D(p).emirate_label} ${t('compare.fees', 'fees')}` : ''),
            items: (D(p).costs?.items || []).map((f) => `${f.label}: ${cash(p, f.amount)}`),
        }), { num: (p) => inAed(p, D(p).costs?.total), best: 'min', purposeBound: true, lock: anyListing }),
        row('total', t('compare.row_total', 'Total cash needed'), (p) => ({
            text: cash(p, D(p).total_outlay),
            sub: isRent(p) ? t('compare.total_rent_sub', 'first year\'s rent + move-in') : t('compare.total_sale_sub', 'price + buying costs, cash purchase'),
        }), { num: (p) => inAed(p, D(p).total_outlay), best: 'min', purposeBound: true, lock: anyListing }),
    ];

    const investment = hasSale.value ? [
        row('rent_est', t('compare.row_rent_est', 'Estimated annual rent'), (p) => ({ text: isSale(p) ? cash(p, D(p).market?.estimated_annual_rent) : '—' }), { num: (p) => (isSale(p) ? inAed(p, D(p).market?.estimated_annual_rent) : null), best: 'max', lock: isSale }),
        row('gross_yield', t('compare.row_gross_yield', 'Gross rental yield'), (p) => ({ text: isSale(p) ? pct(D(p).market?.gross_yield_pct, 2) : '—' }), { num: (p) => (isSale(p) ? D(p).market?.gross_yield_pct : null), best: 'max', lock: isSale, placeholder: '0.00%' }),
        row('net_yield', t('compare.row_net_yield', 'Net yield (est.)'), (p) => ({ text: isSale(p) ? pct(D(p).market?.net_yield_pct, 2) : '—' }), { num: (p) => (isSale(p) ? D(p).market?.net_yield_pct : null), best: 'max', hint: t('compare.net_yield_hint', 'after service charge, upkeep, vacancy'), lock: isSale, placeholder: '0.00%' }),
        row('service_charge', t('compare.row_service_charge', 'Service charge (est.)'), (p) => ({ text: D(p).market?.service_charge_annual ? `${cash(p, D(p).market.service_charge_annual)} / ${t('compare.yr', 'yr')}` : '—' }), { num: (p) => inAed(p, D(p).market?.service_charge_annual), best: 'min', lock: isSale, placeholder: `${selectedCurrency.value.code} 00,000 / ${t('compare.yr', 'yr')}` }),
        row('growth', t('compare.row_growth', 'Area price growth (1 yr)'), (p) => {
            const g = D(p).market?.growth_pct;
            return { text: g === null || g === undefined ? '—' : `${g > 0 ? '+' : ''}${g}%` };
        }, { num: (p) => D(p).market?.growth_pct, best: 'max', lock: anyListing, placeholder: '+0.0%' }),
    ] : [];

    const unit = [
        row('purpose', t('compare.row_purpose', 'Listed for'), (p) => ({ text: plain(D(p).listing_type_label || p.purpose) })),
        row('type', t('compare.row_type', 'Property type'), (p) => ({ text: plain(D(p).type || p.type) })),
        row('status', t('compare.row_status', 'Completion'), (p) => ({ text: plain(D(p).completion_status || p.completion) })),
        row('beds', t('compare.row_beds', 'Bedrooms'), (p) => ({ text: plain(D(p).beds ?? p.beds) }), { num: (p) => { const b = D(p).beds ?? p.beds; return b === 'studio' ? 0 : b; }, best: 'max' }),
        row('baths', t('compare.row_baths', 'Bathrooms'), (p) => ({ text: plain(D(p).baths ?? p.baths) }), { num: (p) => D(p).baths ?? p.baths, best: 'max' }),
        row('size', t('compare.row_size', 'Size'), (p) => {
            const sq = D(p).sqft || p.size_sqft;
            return { text: sq ? `${fmt(sq)} sq.ft` : '—', sub: sq ? `${fmt(Math.round(sq * 0.092903))} m²` : '' };
        }, { num: (p) => D(p).sqft || p.size_sqft, best: 'max' }),
        row('furnishing', t('compare.row_furnishing', 'Furnishing'), (p) => ({ text: plain(D(p).furnishing) })),
        row('floor', t('compare.row_floor', 'Floor'), (p) => ({ text: plain(D(p).floor) })),
        row('parking', t('compare.row_parking', 'Parking'), (p) => ({ text: plain(D(p).parking) }), { num: (p) => D(p).parking, best: 'max' }),
        row('year_built', t('compare.row_year_built', 'Year built'), (p) => ({ text: plain(D(p).year_built) }), { num: (p) => D(p).year_built, best: 'max' }),
        row('developer', t('compare.row_developer', 'Developer'), (p) => ({ text: plain(D(p).developer) })),
        row('view', t('compare.row_view', 'View'), (p) => ({ text: plain(D(p).view) })),
    ];

    // One row per kind of nearby place any of the listings has (metro, school, mall …).
    const nearbyKeys = [...new Map(list.flatMap((p) => Object.entries(D(p).nearby || {}).map(([k, v]) => [k, v.label]))).entries()];
    const location = [
        row('country', t('cross_border.row.country', 'Country'), (p) => ({ text: countryName(p.country) })),
        row('region', t('cross_border.row.region', 'City / region'), (p) => ({ text: plain(D(p).emirate_label) })),
        row('area', t('compare.row_area', 'Area'), (p) => ({ text: plain(p.location) })),
        ...nearbyKeys.map(([k, label]) => row(`near_${k}`, `${t('compare.nearest', 'Nearest')} ${String(label || k).toLowerCase()}`, (p) => {
            const n = D(p).nearby?.[k];
            return n && n.distance_km !== null ? { text: `${Number(n.distance_km).toLocaleString('en-US', { maximumFractionDigits: 1 })} km`, sub: n.name || '' } : { text: '—' };
        }, { num: (p) => D(p).nearby?.[k]?.distance_km, best: 'min' })),
    ];

    const amenityNames = [...new Set(list.flatMap((p) => D(p).amenities || []))].sort((a, b) => a.localeCompare(b));
    const amenities = amenityNames.length ? [
        row('amenity_count', t('compare.row_amenity_count', 'Amenities listed'), (p) => ({ text: String((D(p).amenities || []).length) }), { num: (p) => (D(p).amenities || []).length, best: 'max' }),
        ...amenityNames.map((name) => row(`amenity_${name}`, name, (p) => yes((D(p).amenities || []).includes(name)))),
    ] : [];

    const ownership = hasSale.value ? [
        row('ownership', t('compare.row_ownership', 'Foreign ownership'), (p) => ({ text: plain(D(p).ownership) })),
        row('golden_visa', t('cross_border.row.residency', 'Residency visa eligible'), (p) => (isSale(p) && p.details ? yes(D(p).golden_visa) : { text: '—' })),
    ] : [];

    return [
        { key: 'price', title: t('compare.section_price', 'Price & cost to buy'), rows: price },
        { key: 'investment', title: t('compare.section_investment', 'Investment'), rows: investment },
        { key: 'unit', title: t('compare.section_unit', 'The property'), rows: unit },
        { key: 'location', title: t('compare.section_location', 'Location'), rows: location },
        { key: 'amenities', title: t('compare.section_amenities', 'Amenities'), rows: amenities },
        { key: 'ownership', title: t('compare.section_ownership', 'Ownership & residency'), rows: ownership },
    ];
});

/** Rows every listing leaves empty drop out ("Only differences" also hides rows that read the same). */
const differencesOnly = ref(false);
const visibleSections = computed(() => sections.value
    .map((s) => ({
        ...s,
        rows: s.rows.filter((r) => {
            const cells = r.cells.filter(Boolean);
            if (cells.some((c) => c.locked)) return true; // a hidden figure — keep it on show as a teaser
            if (cells.every((c) => c.text === '—')) return false;
            if (!differencesOnly.value || cells.length < 2) return true;
            return new Set(cells.map((c) => c.text)).size > 1;
        }),
    }))
    .filter((s) => s.rows.length));
const unlockProperties = computed(() => selection.value.map((s) => ({ slug: `${s.country}:${s.slug}`, name: `${s.name} (${countryName(s.country)})` })));

// ---- Picker ----
const showFees = ref(false);
const pickerOpen = ref(false);
const pickerSlot = ref(0);
const country = ref(null);
const currentCountry = computed(() => countries.value.find((c) => c.code === country.value) || null);
const filters = reactive({ q: '', listing_type: 'sale', beds: 0 });
const results = ref([]);
const page = ref(1);
const hasMore = ref(false);
const loading = ref(false);
const searched = ref(false);
const searchError = ref('');
const purposeOptions = computed(() => [
    { value: 'sale', label: t('cross_border.buy', 'Buy') },
    { value: 'rent', label: t('cross_border.rent', 'Rent') },
]);

const countryOpen = ref(false);
const countryQuery = ref('');
const countryEl = ref(null);
const countryInput = ref(null);
const countryMatches = computed(() => {
    const q = countryQuery.value.trim().toLowerCase();
    return q ? countries.value.filter((c) => c.name.toLowerCase().includes(q) || c.code.toLowerCase() === q) : countries.value;
});
function toggleCountryMenu() {
    countryOpen.value = !countryOpen.value;
    countryQuery.value = '';
    if (countryOpen.value) nextTick(() => countryInput.value?.focus());
}
function pickCountry(code) {
    countryOpen.value = false;
    if (code === country.value) return;
    country.value = code;
    runSearch();
}
function onOutside(e) {
    if (countryOpen.value && countryEl.value && !countryEl.value.contains(e.target)) countryOpen.value = false;
}

function openPicker(slot) {
    pickerSlot.value = Math.min(slot, selection.value.length);
    pickerOpen.value = true;
    document.documentElement.classList.add('mw-xb-locked');
    if (!results.value.length) runSearch();
    nextTick(observeList);
}
function closePicker() {
    pickerOpen.value = false;
    countryOpen.value = false;
    document.documentElement.classList.remove('mw-xb-locked');
}
function choose(p) {
    if (picked(p)) return;
    const item = { country: p.country, slug: p.slug, name: p.name, image: p.image };
    const next = [...selection.value];
    if (pickerSlot.value < next.length) next[pickerSlot.value] = item; // "Change" replaces that slot
    else next.push(item);
    details.value = { ...details.value, [key(p)]: p };
    selection.value = next.slice(0, maxItems.value);
    closePicker();
}

let searchId = 0;
let debounce = 0;
function debouncedSearch() { clearTimeout(debounce); debounce = setTimeout(runSearch, 350); }
function runSearch() {
    page.value = 1;
    results.value = [];
    if (listEl.value) listEl.value.scrollTop = 0;
    fetchPage();
}
async function fetchPage() {
    if (!country.value) return;
    const id = ++searchId;
    loading.value = true;
    searchError.value = '';
    try {
        const { data } = await window.axios.get('/api/cross-border/properties', {
            params: { country: country.value, q: filters.q || undefined, listing_type: filters.listing_type, beds: filters.beds || undefined, page: page.value, lang: lang() },
        });
        if (id !== searchId) return;
        results.value = [...results.value, ...(data.items || [])];
        hasMore.value = !!data.has_more;
    } catch {
        if (id === searchId) { hasMore.value = false; searchError.value = t('cross_border.error', 'This country\'s listings could not be loaded right now. Please try again shortly.'); }
    } finally {
        if (id === searchId) { loading.value = false; searched.value = true; }
    }
}

// More listings load as the picker list is scrolled (20 at a time).
const listEl = ref(null);
const sentinel = ref(null);
let observer = null;
function observeList() {
    observer?.disconnect();
    if (!listEl.value || !sentinel.value) return;
    observer = new IntersectionObserver((entries) => {
        if (entries[0]?.isIntersecting && hasMore.value && !loading.value) { page.value += 1; fetchPage(); }
    }, { root: listEl.value, rootMargin: '300px' });
    observer.observe(sentinel.value);
}

async function loadCountries() {
    try {
        const { data } = await window.axios.get('/api/cross-border/countries');
        countries.value = data.countries || [];
        maxItems.value = data.max_items || 4;
        const wanted = String(route.query.country || '').toUpperCase();
        country.value = (countries.value.find((c) => c.code === wanted) || countries.value.find((c) => c.home) || countries.value[0])?.code || null;
    } catch { countries.value = []; }
}

function onKey(e) { if (e.key === 'Escape' && pickerOpen.value) closePicker(); }

// The assistant's tour: below 1200px the header it shows here on larger screens is folded into the menu
// button, so the tour explains this page's own parts instead.
const smallScreen = window.matchMedia('(max-width: 1199.98px)');
const smallWindow = ref(smallScreen.matches);
function onScreenChange(e) { smallWindow.value = e.matches; }
onMounted(() => {
    smallScreen.addEventListener('change', onScreenChange);
    loadCountries();
    loadDetails();
    document.addEventListener('pointerdown', onOutside);
    document.addEventListener('keydown', onKey);
    nextTick(() => window.MWRealty && window.MWRealty.refresh());
});
onBeforeUnmount(() => {
    smallScreen.removeEventListener('change', onScreenChange);
    observer?.disconnect();
    document.removeEventListener('pointerdown', onOutside);
    document.removeEventListener('keydown', onKey);
    document.documentElement.classList.remove('mw-xb-locked');
});
watch(selectedLanguage, () => { loadDetails(); if (pickerOpen.value) runSearch(); else results.value = []; });
</script>

<style>
.mw-xb { --xb-navy: #244373; --xb-red: #c1263f; font-family: "Plus Jakarta Sans", sans-serif; }
.mw-xb__body { padding: clamp(32px, 3vw, 56px) 0 clamp(70px, 6vw, 110px); background: #f4f7fb; }
.mw-xb__intro { max-width: 760px; margin-bottom: 24px; }
.mw-xb__intro h2 { margin: 0 0 8px; color: var(--xb-navy); font-size: clamp(24px, 2.4vw, 34px); font-weight: 700; }
.mw-xb__intro p { margin: 0; color: #55606d; font-size: 16px; line-height: 1.6; }


/* Board: the slots row and the comparison rows are one table, so the columns line up */
.mw-xb__board { padding: clamp(14px, 1.6vw, 24px); border: 1px solid #e1e8ed; border-radius: 22px; background: #fff; box-shadow: 0 12px 34px rgba(20, 30, 50, .07); }
.mw-xb__scroll { overflow-x: auto; }
.mw-xb__table { width: 100%; min-width: 860px; border-collapse: separate; border-spacing: 0; table-layout: fixed; }
.mw-xb__table thead th { padding: 6px 8px 14px; vertical-align: top; }
.mw-xb__corner { width: 170px; text-align: left; }
.mw-xb__corner span { display: block; color: var(--xb-navy); font-size: 17px; font-weight: 800; }
.mw-xb__corner small { display: block; margin-top: 2px; color: #6b7785; font-size: 13px; font-weight: 600; }
.mw-xb__clear { margin-top: 10px; padding: 0; border: 0; background: none; color: var(--xb-red); font: 700 13px "Plus Jakarta Sans", sans-serif; cursor: pointer; }

.mw-xb__add { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 4px; width: 100%; min-height: 250px; border: 2px dashed #cfd8e3; border-radius: 18px; background: #f8fafc; color: var(--xb-navy); cursor: pointer; transition: border-color .2s, background .2s, transform .2s; }
.mw-xb__add:hover { border-color: var(--xb-navy); background: #f1f5fb; transform: translateY(-2px); }
.mw-xb__add-plus { display: grid; place-items: center; width: 48px; height: 48px; margin-bottom: 6px; border-radius: 50%; background: linear-gradient(135deg, #c82845, #254272); color: #fff !important; font-size: 28px; font-weight: 400; line-height: 1; box-shadow: 0 8px 20px rgba(36, 67, 115, .25); }
.mw-xb__add strong { color: var(--xb-navy); font-size: 15px; }
.mw-xb__add small { color: #6b7785; font-size: 12.5px; font-weight: 500; }

.mw-xb__slot { display: flex; flex-direction: column; gap: 6px; min-height: 250px; text-align: left; animation: mwXbIn .35s ease-out; }
@keyframes mwXbIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
.mw-xb__slot-photo { position: relative; height: 150px; border-radius: 16px; overflow: hidden; background: #eef2f5; }
.mw-xb__slot-photo img { width: 100%; height: 100%; object-fit: cover; }
.mw-xb__badge { position: absolute; left: 10px; bottom: 10px; display: inline-flex; align-items: center; gap: 6px; max-width: calc(100% - 20px); padding: 4px 10px; border-radius: 999px; background: rgba(255, 255, 255, .95); color: #141415; font-size: 12px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; box-shadow: 0 2px 8px rgba(0, 0, 0, .15); }
.mw-xb__remove { position: absolute; right: 8px; top: 8px; width: 28px; height: 28px; padding: 0; border: 0; border-radius: 50%; background: rgba(255, 255, 255, .95); color: #141415; font-size: 18px; line-height: 1; cursor: pointer; box-shadow: 0 2px 8px rgba(0, 0, 0, .15); }
.mw-xb__slot-name { color: #141415; font-size: 14.5px; font-weight: 700; line-height: 1.35; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.mw-xb__slot-price { color: var(--xb-navy); font-size: 17px; font-weight: 800; }
.mw-xb__swap { align-self: flex-start; margin-top: auto; padding: 0; border: 0; background: none; color: #6b7785; font: 600 13px "Plus Jakarta Sans", sans-serif; text-decoration: underline; cursor: pointer; }
.mw-xb__swap:hover { color: var(--xb-navy); }

.mw-xb__table tbody th, .mw-xb__table tbody td { padding: 12px 10px; border-top: 1px solid #eef1f4; text-align: left; vertical-align: top; font-size: 14px; color: #35373c; }
.mw-xb__table tbody th { color: #6b7785; font-size: 13px; font-weight: 600; }
.mw-xb__table td small { display: block; color: #8a94a3; font-size: 12px; }
.mw-xb__table td.is-best { background: #eef8f2; }
.mw-xb__best { display: inline-block; margin-top: 4px; padding: 2px 8px; border-radius: 999px; background: #1f9d55; color: #fff; font-size: 11px; font-style: normal; font-weight: 700; }
.mw-xb__table tbody th small { display: block; color: #8a94a3; font-size: 11.5px; font-weight: 500; }
.mw-xb__section th { padding: 18px 10px 8px !important; border-top: 0 !important; background: none; color: #244373 !important; font-size: 15px !important; font-weight: 800 !important; letter-spacing: .01em; }
.mw-xb__section th::before { content: ""; display: inline-block; width: 4px; height: 15px; margin-right: 8px; border-radius: 2px; background: #c1263f; vertical-align: -2px; }
.mw-xb__yes { color: #1f9d55; font-size: 16px; font-weight: 800; }
.mw-xb__no { color: #b4bcc7; }
.mw-xb__fees { margin: 6px 0 0; padding-left: 16px; color: #6b7785; font-size: 12px; }
.mw-xb__fees-toggle button { padding: 0; border: 0; background: none; color: #244373; font: 700 13px "Plus Jakarta Sans", sans-serif; text-decoration: underline; cursor: pointer; }
.mw-xb__locked { display: inline-flex; align-items: center; gap: 8px; padding: 4px 8px; border: 0; border-radius: 8px; background: #f2f5f9; color: #244373; cursor: pointer; }
.mw-xb__locked-value { filter: blur(5px); user-select: none; font-weight: 700; }
.mw-xb__locked:hover { background: #e7edf5; }
.mw-xb__tools { display: flex; flex-wrap: wrap; align-items: center; gap: 14px; margin-bottom: 14px; }
.mw-xb__check { display: inline-flex; align-items: center; gap: 8px; margin: 0; color: #35373c; font-size: 14px; font-weight: 600; cursor: pointer; }
.mw-xb__unlock { display: flex; flex: 1 1 420px; align-items: center; gap: 12px; padding: 10px 12px 10px 16px; border: 1px solid #f1d2d9; border-radius: 14px; background: #fff6f8; color: #c1263f; }
.mw-xb__unlock p { flex: 1; margin: 0; color: #35373c; font-size: 14px; }
.mw-xb__unlock button { height: 40px; padding: 0 18px; border: 0; border-radius: 10px; background: linear-gradient(90deg, #c82845, #254272); color: #fff !important; font: 700 14px "Plus Jakarta Sans", sans-serif; cursor: pointer; white-space: nowrap; }
.mw-xb__view { color: var(--xb-navy); font-weight: 700; text-decoration: none; }
.mw-xb__view:hover { color: var(--xb-red); }
.mw-xb__hint, .mw-xb__note { margin: 14px 4px 0; color: #6b7785; font-size: 13px; line-height: 1.6; }

/* Picker dialog */
html.mw-xb-locked { overflow: hidden; }
.mw-xb-pick { position: fixed; inset: 0; z-index: 4000; display: grid; place-items: center; padding: 20px; background: rgba(12, 18, 32, .55); backdrop-filter: blur(4px); font-family: "Plus Jakarta Sans", sans-serif; }
.mw-xb-pick__box { display: flex; flex-direction: column; width: min(860px, 100%); height: min(760px, calc(100vh - 40px)); border-radius: 22px; background: #fff; box-shadow: 0 30px 80px rgba(0, 0, 0, .35); overflow: hidden; }
.mw-xb-pick__head { display: flex; align-items: center; justify-content: space-between; padding: 18px 22px; background: linear-gradient(90deg, #c82845, #254272); }
.mw-xb-pick__head h3 { margin: 0; color: #fff !important; font-size: 19px; font-weight: 700; }
.mw-xb-pick__close { width: 34px; height: 34px; padding: 0; border: 0; border-radius: 50%; background: rgba(255, 255, 255, .18); color: #fff !important; font-size: 22px; line-height: 1; cursor: pointer; }
.mw-xb-pick__filters { display: flex; flex-wrap: wrap; gap: 10px; padding: 16px 22px; border-bottom: 1px solid #eef1f4; }
.mw-xb-pick__q { display: flex; flex: 1 1 220px; align-items: center; gap: 8px; height: 44px; margin: 0; padding: 0 12px; border: 1px solid #e1e8ed; border-radius: 12px; color: #6b7785; }
.mw-xb-pick__q input { flex: 1; min-width: 0; border: 0; outline: 0; background: none; color: #141415; font: 500 14.5px "Plus Jakarta Sans", sans-serif; }
.mw-xb-pick__seg { display: inline-flex; gap: 4px; padding: 4px; border-radius: 12px; background: #eef2f7; }
.mw-xb-pick__seg button { height: 36px; padding: 0 16px; border: 0; border-radius: 9px; background: transparent; color: #55606d; font: 600 14px "Plus Jakarta Sans", sans-serif; cursor: pointer; }
.mw-xb-pick__seg button.is-on { background: #fff; color: #244373; box-shadow: 0 2px 8px rgba(20, 30, 50, .12); }
.mw-xb-pick__beds { height: 44px; padding: 0 12px; border: 1px solid #e1e8ed; border-radius: 12px; background: #fff; color: #141415; font: 600 14px "Plus Jakarta Sans", sans-serif; cursor: pointer; }

.mw-xb-cty { position: relative; flex: 0 1 240px; }
.mw-xb-cty__btn { display: flex; align-items: center; gap: 8px; width: 100%; height: 44px; padding: 0 12px; border: 1.5px solid #244373; border-radius: 12px; background: #fff; color: #141415; font: 700 14px "Plus Jakarta Sans", sans-serif; cursor: pointer; }
.mw-xb-cty__btn span { flex: 1; overflow: hidden; text-align: left; text-overflow: ellipsis; white-space: nowrap; }
.mw-xb-cty__menu { position: absolute; left: 0; top: calc(100% + 6px); z-index: 5; width: max(100%, 280px); padding: 8px; border-radius: 14px; background: #fff; box-shadow: 0 18px 44px rgba(16, 22, 44, .25); }
.mw-xb-cty__search { width: 100%; height: 38px; margin-bottom: 6px; padding: 0 10px; border: 1px solid #e1e8ed; border-radius: 10px; outline: 0; font: 500 14px "Plus Jakarta Sans", sans-serif; }
.mw-xb-cty__menu ul { max-height: 260px; margin: 0; padding: 0; overflow-y: auto; list-style: none; }
.mw-xb-cty__menu li button { display: flex; align-items: center; gap: 10px; width: 100%; padding: 9px 10px; border: 0; border-radius: 10px; background: none; color: #141415; font: 600 14px "Plus Jakarta Sans", sans-serif; text-align: left; cursor: pointer; }
.mw-xb-cty__menu li button span { flex: 1; }
.mw-xb-cty__menu li button small { color: #6b7785; font-size: 12px; font-weight: 500; }
.mw-xb-cty__menu li button:hover, .mw-xb-cty__menu li button.is-on { background: #f1f5fb; }
.mw-xb-cty__none { padding: 10px; color: #6b7785; font-size: 13px; }

.mw-xb-pick__list { flex: 1; min-height: 0; padding: 10px 14px 16px; overflow-y: auto; }
.mw-xb-pick__row { display: grid; grid-template-columns: 92px 1fr auto auto; align-items: center; gap: 14px; width: 100%; padding: 10px; border: 0; border-radius: 14px; background: none; text-align: left; cursor: pointer; transition: background .15s; }
.mw-xb-pick__row:hover:not(:disabled) { background: #f4f7fb; }
.mw-xb-pick__row:disabled { opacity: .6; cursor: default; }
.mw-xb-pick__row img, .mw-xb-pick__noimg { width: 92px; height: 66px; border-radius: 10px; object-fit: cover; background: #eef2f5; }
.mw-xb-pick__info { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
.mw-xb-pick__info strong { overflow: hidden; color: #141415; font-size: 14.5px; font-weight: 700; text-overflow: ellipsis; white-space: nowrap; }
.mw-xb-pick__info small { color: #6b7785; font-size: 12.5px; }
.mw-xb-pick__price { color: #244373; font-size: 15px; font-weight: 800; white-space: nowrap; }
.mw-xb-pick__cta { padding: 8px 14px; border-radius: 10px; background: #244373; color: #fff !important; font-size: 13px; font-weight: 700; }
.mw-xb-pick__row:disabled .mw-xb-pick__cta { background: #1f9d55; }
.mw-xb-pick__skeleton { height: 86px; margin: 6px 0; border-radius: 14px; background: linear-gradient(90deg, #eef2f6 0%, #f7f9fb 50%, #eef2f6 100%); background-size: 200% 100%; animation: mwXbShimmer 1.2s infinite; }
@keyframes mwXbShimmer { to { background-position: -200% 0; } }
.mw-xb-pick__empty { margin: 30px 0; color: #6b7785; text-align: center; }
.mw-xb-pick__sentinel { height: 1px; }
.mw-xb-pop-enter-active, .mw-xb-pop-leave-active { transition: opacity .2s; }
.mw-xb-pop-enter-active .mw-xb-pick__box, .mw-xb-pop-leave-active .mw-xb-pick__box { transition: transform .25s cubic-bezier(.2, .9, .3, 1.1); }
.mw-xb-pop-enter-from, .mw-xb-pop-leave-to { opacity: 0; }
.mw-xb-pop-enter-from .mw-xb-pick__box, .mw-xb-pop-leave-to .mw-xb-pick__box { transform: translateY(20px) scale(.98); }

@media (max-width: 640px) {
    .mw-xb-pick { padding: 0; align-items: end; }
    .mw-xb-pick__box { height: 92vh; border-radius: 22px 22px 0 0; }
    .mw-xb-cty { flex: 1 1 100%; }
    .mw-xb-pick__row { grid-template-columns: 72px 1fr; }
    .mw-xb-pick__row img, .mw-xb-pick__noimg { width: 72px; height: 56px; }
    .mw-xb-pick__price { grid-column: 2; }
    .mw-xb-pick__cta { display: none; }
}
</style>
