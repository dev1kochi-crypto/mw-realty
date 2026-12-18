<template>
    <div class="am-mc-level">
        <section class="portal-card am-bsec am-mc-name">
            <h3>Ad set name</h3>
            <div class="am-mc-row am-mc-row--plain"><p>{{ s.names.adset }}</p><button type="button" class="am-b-linkbtn" @click="$emit('back')">Change</button></div>
        </section>

        <template v-if="s.newAdset">
            <section class="portal-card am-bsec">
                <h3>Conversion</h3>
                <div class="am-f">
                    <label class="form-label" for="mc-loc">Conversion location</label>
                    <p class="am-b-help">Choose where you want to get results.</p>
                    <select id="mc-loc" v-model="f.conversion_location" class="form-select" required :class="{ 'is-invalid': ctx.err('conversion_location') }">
                        <option v-for="k in s.locations" :key="k" :value="k">{{ LOCATION_LABELS[k] || k }}</option>
                    </select>
                    <div v-if="ctx.err('conversion_location')" class="invalid-feedback">{{ ctx.err('conversion_location') }}</div>
                </div>
                <div v-if="s.pixelShown" class="am-f">
                    <label class="form-label" for="mc-px">Dataset (Meta pixel)</label>
                    <select v-if="s.hasPixels" id="mc-px" v-model="f.pixel_id" class="form-select" :class="{ 'is-invalid': ctx.err('pixel_id') }">
                        <option v-for="px in ctx.data.pixels" :key="px.id" :value="px.id">{{ px.name }} ({{ px.status }})</option>
                    </select>
                    <p v-else class="am-b-help">This account has no pixel. Create one in Events Manager to optimise for website conversions.</p>
                    <div v-if="ctx.err('pixel_id')" class="invalid-feedback d-block">{{ ctx.err('pixel_id') }}</div>
                </div>
                <div class="am-f">
                    <label class="form-label" for="mc-goal">Performance goal</label>
                    <p class="am-b-help">How you measure success for your ads.</p>
                    <select id="mc-goal" v-model="f.performance_goal" class="form-select" required :class="{ 'is-invalid': ctx.err('performance_goal') }">
                        <option v-for="(t, k) in s.goals" :key="k" :value="k">{{ t }}</option>
                    </select>
                    <div v-if="ctx.err('performance_goal')" class="invalid-feedback">{{ ctx.err('performance_goal') }}</div>
                </div>
                <div class="am-f">
                    <label class="form-label" for="mc-bid">Bid strategy</label>
                    <div class="am-mc-pair">
                        <select id="mc-bid" v-model="f.bid_strategy" class="form-select">
                            <option v-for="(t, k) in BID_STRATEGIES" :key="k" :value="k">{{ t }}</option>
                        </select>
                        <div v-if="f.bid_strategy !== 'LOWEST_COST_WITHOUT_CAP'" class="input-group">
                            <span v-if="ctx.cur" class="input-group-text">{{ ctx.cur }}</span>
                            <input v-model="f.bid_amount" type="number" min="0.01" step="0.01" class="form-control" placeholder="0.00" required aria-label="Cost per result goal or bid cap"
                                   :class="{ 'is-invalid': ctx.err('bid_amount') }">
                        </div>
                    </div>
                    <div v-if="ctx.err('bid_amount', 'bid_strategy')" class="invalid-feedback d-block">{{ ctx.err('bid_amount', 'bid_strategy') }}</div>
                    <p class="am-b-help">{{ BID_HELP[f.bid_strategy] }}</p>
                </div>
            </section>

            <section class="portal-card am-bsec am-b-off">
                <div class="am-mc-row"><h3 class="am-mc-h3-plain">Dynamic creative</h3><label class="am-mc-switch"><input type="checkbox" disabled><span aria-hidden="true"></span><span class="visually-hidden">Dynamic creative</span></label></div>
                <p class="am-b-help">Meta builds combinations of your media and text. Turn it on in Ads Manager after publishing.</p>
            </section>

            <section class="portal-card am-bsec">
                <h3>Budget &amp; schedule</h3>
                <div v-if="!s.cboOn" class="d-grid gap-2">
                    <span class="am-b-label">Budget</span>
                    <div class="am-mc-pair">
                        <select v-model="f.adset_budget_type" class="form-select" aria-label="Budget type"><option value="daily">Daily budget</option><option value="lifetime">Lifetime budget</option></select>
                        <div class="input-group">
                            <span v-if="ctx.cur" class="input-group-text">{{ ctx.cur }}</span>
                            <input v-model="f.adset_budget" type="number" min="1" step="0.01" class="form-control" required aria-label="Ad set budget" :class="{ 'is-invalid': ctx.err('adset_budget') }">
                        </div>
                    </div>
                    <div v-if="ctx.err('adset_budget', 'adset_budget_type')" class="invalid-feedback d-block">{{ ctx.err('adset_budget', 'adset_budget_type') }}</div>
                    <p class="am-b-help">{{ s.budgetHelp(f.adset_budget_type, f.adset_budget) }}</p>
                </div>
                <p v-else class="am-b-help">This campaign uses Advantage+ campaign budget, set on the campaign.</p>
                <div class="am-mc-pair">
                    <div class="am-f">
                        <label class="form-label" for="mc-st">Start date</label>
                        <input id="mc-st" v-model="f.start_time" type="datetime-local" class="form-control" :class="{ 'is-invalid': ctx.err('start_time') }">
                        <div v-if="ctx.err('start_time')" class="invalid-feedback">{{ ctx.err('start_time') }}</div>
                    </div>
                    <div class="am-f">
                        <label class="form-label" for="mc-et">End date <span class="text-muted fw-normal">(optional)</span></label>
                        <input id="mc-et" v-model="f.end_time" type="datetime-local" class="form-control" :min="f.start_time" :class="{ 'is-invalid': ctx.err('end_time') }">
                        <div v-if="ctx.err('end_time')" class="invalid-feedback">{{ ctx.err('end_time') }}</div>
                    </div>
                </div>
            </section>

            <section class="portal-card am-bsec">
                <h3>Audience controls</h3>
                <p class="am-b-help">Set criteria for where ads for this campaign can be delivered.</p>
                <div class="am-f">
                    <span class="am-b-label">* Locations</span>
                    <div class="am-b-pick">
                        <label v-for="(n, iso) in ctx.catalog.countries" :key="iso"><input v-model="f.countries" class="form-check-input" type="checkbox" :value="iso"> {{ n }}</label>
                    </div>
                    <SearchAdd :endpoint="`/ad-manager/accounts/${ctx.accountId}/meta/geo`" id-key="key" placeholder="Search for more countries, regions or cities"
                               :picked="f.places.map((p) => p.key)" @add="addPlace" />
                    <div v-if="f.places.length" class="am-b-chips">
                        <span v-for="(p, i) in f.places" :key="p.key" class="am-b-chip">{{ p.name }}<template v-if="p.type"> · {{ p.type }}</template>
                            <button type="button" class="am-b-chip__x" :aria-label="`Remove ${p.name}`" @click="f.places.splice(i, 1)">&times;</button></span>
                    </div>
                    <div v-if="ctx.err('countries', 'regions', 'cities')" class="invalid-feedback d-block">{{ ctx.err('countries', 'regions', 'cities') }}</div>
                </div>
                <div v-if="audiences.length" class="am-f">
                    <span class="am-b-label">Custom audiences</span>
                    <div class="am-b-list">
                        <label v-for="[id, n] in audiences" :key="id"><input v-model="f.custom_audiences" class="form-check-input" type="checkbox" :value="id"> {{ n }}</label>
                    </div>
                </div>
                <div class="am-mc-pair">
                    <div class="am-f">
                        <label class="form-label" for="mc-amin">Minimum age</label>
                        <select id="mc-amin" v-model.number="f.age_min" class="form-select"><option v-for="a in ages" :key="a" :value="a">{{ a }}</option></select>
                    </div>
                    <div class="am-f">
                        <label class="form-label" for="mc-amax">Maximum age</label>
                        <select id="mc-amax" v-model.number="f.age_max" class="form-select" :class="{ 'is-invalid': ctx.err('age_max') }">
                            <option v-for="a in ages" :key="a" :value="a">{{ a === 65 ? '65+' : a }}</option>
                        </select>
                    </div>
                    <div class="am-f">
                        <label class="form-label" for="mc-gen">Gender</label>
                        <select id="mc-gen" v-model="f.gender" class="form-select"><option v-for="(t, k) in GENDERS" :key="k" :value="k">{{ t }}</option></select>
                    </div>
                </div>
                <div v-if="ctx.err('age_min', 'age_max', 'gender')" class="invalid-feedback d-block">{{ ctx.err('age_min', 'age_max', 'gender') }}</div>
            </section>

            <section class="portal-card am-bsec">
                <div class="am-mc-row"><h3 class="am-mc-h3-plain">Advantage+ audience <i class="fas fa-wand-magic-sparkles am-mc-spark"></i></h3>
                    <label class="am-mc-switch"><input v-model="f.advantage_audience" type="checkbox"><span aria-hidden="true"></span><span class="visually-hidden">Advantage+ audience</span></label></div>
                <p class="am-b-help">We'll automatically show ads to people most likely to respond. Your interests below are a suggestion; Meta may reach beyond them when it's likely to improve performance.</p>
                <div class="am-f">
                    <span class="am-b-label">Detailed targeting (interests)</span>
                    <SearchAdd :endpoint="`/ad-manager/accounts/${ctx.accountId}/meta/interest`" id-key="key" placeholder="Add demographics, interests or behaviours"
                               :picked="f.interests.map((p) => p.key)" @add="(x) => f.interests.push({ key: String(x.key), name: x.name, type: x.type || '', kind: 'interest' })" />
                    <div v-if="f.interests.length" class="am-b-chips">
                        <span v-for="(p, i) in f.interests" :key="p.key" class="am-b-chip">{{ p.name }}
                            <button type="button" class="am-b-chip__x" :aria-label="`Remove ${p.name}`" @click="f.interests.splice(i, 1)">&times;</button></span>
                    </div>
                    <div v-if="ctx.err('interests', 'custom_audiences')" class="invalid-feedback d-block">{{ ctx.err('interests', 'custom_audiences') }}</div>
                </div>
            </section>

            <section class="portal-card am-bsec">
                <h3>Placements</h3>
                <div class="am-b-tiles am-b-tiles--1">
                    <label class="am-b-tile"><input v-model="f.placements" type="radio" value="advantage">
                        <span><strong>Advantage+ placements (recommended)</strong><small>Meta shows your ads in the places where people are most likely to respond</small></span></label>
                    <label class="am-b-tile"><input v-model="f.placements" type="radio" value="manual">
                        <span><strong>Manual placements</strong><small>Choose where your ads appear</small></span></label>
                </div>
                <div v-if="f.placements === 'manual'" class="am-b-pick">
                    <label v-for="(t, k) in PLATFORMS" :key="k"><input v-model="f.platforms" class="form-check-input" type="checkbox" :value="k"> {{ t }}</label>
                </div>
                <div v-if="ctx.err('platforms', 'placements')" class="invalid-feedback d-block">{{ ctx.err('platforms', 'placements') }}</div>
            </section>
        </template>
        <p v-else class="am-b-help">The ad goes into the ad set you chose; its settings stay as they are.</p>
    </div>
</template>

<script setup>
/** Meta builder, Ad set level: conversion, bid strategy, budget and schedule, audience (countries, place and interest search, custom audiences), placements. */
import { computed } from 'vue';
import SearchAdd from './SearchAdd.vue';
import { BID_HELP, BID_STRATEGIES, GENDERS, LOCATION_LABELS, PLATFORMS } from './meta';

const props = defineProps({ f: { type: Object, required: true }, s: { type: Object, required: true }, ctx: { type: Object, required: true } });
defineEmits(['back']);

const ages = Array.from({ length: 48 }, (_, i) => i + 18);
const audiences = computed(() => Object.entries(props.ctx.data.audienceList || {}).map(([id, n]) => [String(id), n]));

// countries in the list are ticked; other countries, regions and cities are kept as chips
function addPlace(x) {
    const key = String(x.key);
    if (x.kind === 'country' && props.ctx.catalog.countries?.[key]) {
        if (!props.f.countries.includes(key)) props.f.countries.push(key);
        return;
    }
    if (!props.f.places.some((p) => p.key === key)) props.f.places.push({ key, name: x.name, type: x.type || '', kind: x.kind || 'region' });
}
</script>
