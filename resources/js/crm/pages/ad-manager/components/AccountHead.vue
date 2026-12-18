<template>
    <div class="am-head">
        <div class="am-head__top">
            <div class="am-head__title">
                <ProviderLogo :provider="account.provider" size="lg" />
                <div class="min-w-0">
                    <h1 class="am-head__name">{{ account.name }}</h1>
                    <p class="am-head__info">
                        {{ account.label }} · {{ account.external_account_id }}<template v-if="account.currency"> · amounts in {{ account.currency }}</template>
                        <template v-if="account.manage_url"> · <a :href="account.manage_url" target="_blank" rel="noopener">Open in {{ account.short }} <i class="fas fa-arrow-up-right-from-square small" aria-hidden="true"></i></a></template>
                    </p>
                </div>
            </div>
            <div v-if="switchable" class="am-head__switch">
                <label class="visually-hidden" for="am-switch">Switch ad account</label>
                <select id="am-switch" class="form-select form-select-sm" :value="account.id" @change="switchTo($event.target.value)">
                    <optgroup v-for="(list, prov) in accounts" :key="prov" :label="provider(prov).short">
                        <option v-for="a in list" :key="a.id" :value="a.id">{{ a.display || a.name }}</option>
                    </optgroup>
                </select>
            </div>
        </div>

        <!-- Google / Microsoft: the platform's own menu, groups open a dropdown of their pages -->
        <nav v-if="nav" class="am-tabs" :aria-label="`${account.name} sections`">
            <template v-for="group in nav" :key="group[0]">
                <RouterLink v-if="!Array.isArray(group[1]) || group[1].length === 1" :to="itemTo(single(group))"
                            class="am-tab" :class="{ 'is-active': isActive(single(group)) }" :aria-current="isActive(single(group)) ? 'page' : undefined">{{ group[0] }}</RouterLink>
                <div v-else class="am-tab-dd" :class="{ 'is-open': open === group[0] }">
                    <button type="button" class="am-tab" :class="{ 'is-active': group[1].some(isActive) }" :aria-expanded="open === group[0]"
                            @click.stop="toggleMenu(group[0], $event)">{{ group[0] }} <i class="fas fa-chevron-down small" aria-hidden="true"></i></button>
                    <div v-if="open === group[0]" class="am-tab-dd__menu" role="list" :style="menuPos" @click.stop>
                        <RouterLink v-for="item in group[1]" :key="item[0]" role="listitem" :to="itemTo(item)" class="am-tab-dd__item"
                                    :class="{ 'is-active': isActive(item) }" @click="open = null">{{ item[0] }}</RouterLink>
                    </div>
                </div>
            </template>
        </nav>
        <!-- Meta: one tab a section; the Ads Manager levels light "Campaigns" -->
        <nav v-else class="am-tabs" :aria-label="`${account.name} sections`">
            <RouterLink v-for="(s, key) in tabs" :key="key" :to="sectionTo(key)" class="am-tab" :class="{ 'is-active': key === navOn }"
                        :aria-current="key === navOn ? 'page' : undefined">{{ s.label }}</RouterLink>
        </nav>

        <PeriodBar v-if="!['settings', 'audiences'].includes(section)" :period="period" :loading="loading" @refresh="$emit('refresh')" />

        <div v-if="error" class="alert alert-danger am-head__error mb-0" role="alert">
            {{ account.label }} did not answer: {{ error }}
            <div v-if="account.state !== 'connected' || /reconnect/i.test(error)" class="mt-2">
                <button type="button" class="btn btn-sm btn-primary" :disabled="connecting.busy" @click="connect(account.provider, { account: account.id })">
                    <i class="fas fa-plug me-1" aria-hidden="true"></i>Reconnect
                </button>
            </div>
        </div>
        <MsSignInDialog />
    </div>
</template>

<script setup>
/**
 * LeadSnap's ads._head + ads._sidenav: the account's name, its switcher (all connected accounts, by
 * platform), a line about it, the section menu (Google / Microsoft: the platform's own grouped menu
 * from catalog.nav; Meta: tabs), the period bar and the platform's error with Reconnect.
 *
 * Props: account (connection JSON), section, sections (Catalog::sections of the platform),
 * accounts ({provider: [connection…]}), period (API p), error, loading. Emits refresh.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { catalog, periodQuery, provider } from '../ads';
import { useAdsConnect } from '../useAdsConnect';
import ProviderLogo from './ProviderLogo.vue';
import PeriodBar from './PeriodBar.vue';
import MsSignInDialog from './MsSignInDialog.vue';

const props = defineProps({
    account: { type: Object, required: true },
    section: { type: String, default: 'overview' },
    sections: { type: Object, default: () => ({}) },
    accounts: { type: Object, default: () => ({}) },
    period: { type: Object, default: null },
    error: { type: String, default: '' },
    loading: { type: Boolean, default: false },
});
defineEmits(['refresh']);

const route = useRoute();
const router = useRouter();
const { connect, state: connecting } = useAdsConnect();
const open = ref(null);
const menuPos = ref({});
const close = () => { open.value = null; };
/** The menu is fixed under its tab (the tab strip scrolls sideways, so it cannot hold the menu). */
function toggleMenu(name, event) {
    if (open.value === name) return close();
    const r = event.currentTarget.getBoundingClientRect();
    menuPos.value = { top: `${r.bottom}px`, left: `${Math.min(r.left, window.innerWidth - 250)}px` };
    open.value = name;
}
onMounted(() => { document.addEventListener('click', close); window.addEventListener('scroll', close, true); });
onBeforeUnmount(() => { document.removeEventListener('click', close); window.removeEventListener('scroll', close, true); });

const switchable = computed(() => Object.values(props.accounts || {}).flat().length > 1);
const nav = computed(() => catalog.data?.nav?.[props.account.provider] || null);
const tabs = computed(() => Object.fromEntries(Object.entries(props.sections || {}).filter(([, s]) => s.nav !== false)));
const navOn = computed(() => (props.sections?.[props.section]?.manager ? 'campaigns' : props.section));
const report = computed(() => (props.section === 'reports' ? String(route.query.report || 'daily') : null));
const keepsPeriod = (key) => !['settings', 'audiences'].includes(key);

/** [label, section, query?] of a nav entry that is a single page. */
const single = (group) => (Array.isArray(group[1]) ? group[1][0] : [group[0], group[1]]);
const namedReports = computed(() => (nav.value || []).flatMap((g) => (Array.isArray(g[1]) ? g[1] : [[g[0], g[1]]]))
    .filter((i) => i[1] === 'reports' && i[2]?.report).map((i) => i[2].report));

function isActive(item) {
    if (item[1] !== props.section) return false;
    if (props.section !== 'reports') return true;
    return item[2]?.report ? item[2].report === report.value : !namedReports.value.includes(report.value);
}

function sectionTo(key, extra = {}) {
    return {
        name: 'ad-manager.account',
        params: { id: props.account.id, section: key === 'overview' ? undefined : key },
        query: { ...(keepsPeriod(key) ? periodQuery(route.query) : {}), ...extra },
    };
}
const itemTo = (item) => sectionTo(item[1], item[2] || {});

function switchTo(id) {
    router.push({ name: 'ad-manager.account', params: { id, section: route.params.section || undefined }, query: periodQuery(route.query) });
}
</script>
