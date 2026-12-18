<template>
    <div>
        <h2 class="am-b-title">Campaign settings</h2>
        <p class="am-b-help am-b-lead">To reach the right people, start by defining key settings for your campaign.</p>

        <section id="g-net" class="portal-card am-bsec">
            <h3>Networks</h3>
            <label class="am-b-row">
                <input v-model="f.search_partners" class="form-check-input" type="checkbox">
                <span><strong>Google search partners network (recommended)</strong><small>Ads can appear near Google search results and on other Google search partner websites when people search for terms relevant to your keywords</small></span>
            </label>
            <label class="am-b-row">
                <input v-model="f.display_network" class="form-check-input" type="checkbox">
                <span><strong>Google Display Network</strong><small>Ads can appear on relevant sites, videos and apps across Google and the Internet when you have leftover Search budget</small></span>
            </label>
        </section>

        <section id="g-loc" class="portal-card am-bsec">
            <h3>Locations</h3>
            <p class="am-b-help">Select locations for this campaign</p>
            <div class="am-b-tiles am-b-tiles--1">
                <label class="am-b-tile" :class="{ 'is-on': f.location_mode === 'all' }"><input v-model="f.location_mode" type="radio" value="all"><span><strong>All countries and territories</strong></span></label>
                <label class="am-b-tile" :class="{ 'is-on': f.location_mode === 'custom' }"><input v-model="f.location_mode" type="radio" value="custom"><span><strong>Enter another location</strong></span></label>
            </div>
            <div v-if="f.location_mode === 'custom'" class="d-grid gap-2">
                <div class="am-b-pick">
                    <label v-for="(n, iso) in ctx.catalog.countries" :key="iso"><input v-model="f.countries" class="form-check-input" type="checkbox" :value="iso"> {{ n }}</label>
                </div>
                <SearchAdd :endpoint="`/ad-manager/accounts/${ctx.accountId}/geo-suggest`" placeholder="Search for a city, region or another country" :picked="f.geo.map((g) => g.id)"
                           @add="(g) => f.geo.push({ id: String(g.id), name: g.name, type: g.type || '' })" />
                <div v-if="f.geo.length" class="am-b-chips">
                    <span v-for="(g, i) in f.geo" :key="g.id" class="am-b-chip">{{ g.name }}<template v-if="g.type"> · {{ g.type }}</template>
                        <button type="button" class="am-b-chip__x" :aria-label="`Remove ${g.name}`" @click="f.geo.splice(i, 1)">&times;</button></span>
                </div>
            </div>
            <div v-if="ctx.err('countries', 'geo_ids')" class="invalid-feedback d-block">{{ ctx.err('countries', 'geo_ids') }}</div>
            <details>
                <summary class="small">Location options</summary>
                <div class="am-b-tiles am-b-tiles--1 mt-2">
                    <label v-for="(o, k) in LOCATION_OPTIONS" :key="k" class="am-b-tile" :class="{ 'is-on': f.location_option === k }">
                        <input v-model="f.location_option" type="radio" :value="k"><span><strong>{{ o[0] }}</strong><small>{{ o[1] }}</small></span>
                    </label>
                </div>
            </details>
            <div class="am-f">
                <span class="am-b-label">Languages</span>
                <div class="am-b-pick">
                    <label v-for="(n, id) in ctx.catalog.languages" :key="id"><input v-model="f.languages" class="form-check-input" type="checkbox" :value="String(id)"> {{ n }}</label>
                </div>
                <p class="am-b-help">Select the languages your customers speak. None ticked = all languages.</p>
                <div v-if="ctx.err('languages')" class="invalid-feedback d-block">{{ ctx.err('languages') }}</div>
            </div>
        </section>

        <section id="g-eu" class="portal-card am-bsec">
            <h3>EU political ads</h3>
            <div class="am-b-side">
                <div>
                    <p class="am-b-help">Does your campaign have European Union political ads? <strong>Required</strong></p>
                    <div class="am-b-tiles am-b-tiles--1">
                        <label v-for="(t, k) in EU" :key="k" class="am-b-tile" :class="{ 'is-on': f.eu_political === k }">
                            <input v-model="f.eu_political" type="radio" :value="k" required><span><strong>{{ t }}</strong></span>
                        </label>
                    </div>
                    <div v-if="ctx.err('eu_political')" class="invalid-feedback d-block">{{ ctx.err('eu_political') }}</div>
                </div>
                <p class="am-b-help">EU regulation requires Google to ask this question. Campaigns with EU political ads are created in Google Ads, which asks for the extra declarations.</p>
            </div>
        </section>

        <section id="g-aud" class="portal-card am-bsec">
            <h3>Audience segments</h3>
            <p class="am-b-help">Select audience segments to add to your campaign. The campaign still reaches everyone; Google reports on these people separately (observation).</p>
            <div v-if="audiences.length" class="am-b-list">
                <label v-for="[id, n] in audiences" :key="id"><input v-model="f.audience_lists" class="form-check-input" type="checkbox" :value="id"> {{ n }}</label>
            </div>
            <p v-else class="am-b-help">This account has no data segments yet (Audience manager in Google Ads).</p>
        </section>

        <section id="g-sched" class="portal-card am-bsec">
            <h3>Ad schedule</h3>
            <div class="am-b-side">
                <div class="d-grid gap-2">
                    <div v-for="(row, i) in f.schedule" :key="i" class="am-b-sched">
                        <select v-model="row.day" class="form-select" aria-label="Days">
                            <option value="">— no schedule —</option>
                            <option v-for="(t, k) in dayOptions" :key="k" :value="k">{{ t }}</option>
                        </select>
                        <select v-model.number="row.start" class="form-select" aria-label="From">
                            <option v-for="h in 24" :key="h" :value="h - 1">{{ hourLabel(h - 1) }}</option>
                        </select>
                        <span class="text-muted">to</span>
                        <select v-model.number="row.end" class="form-select" aria-label="To">
                            <option v-for="h in 24" :key="h" :value="h">{{ hourLabel(h) }}</option>
                        </select>
                        <button v-if="f.schedule.length > 1" type="button" class="btn btn-sm portal-btn-ghost" aria-label="Remove row" @click="f.schedule.splice(i, 1)"><i class="fas fa-xmark"></i></button>
                    </div>
                    <button type="button" class="btn btn-link btn-sm p-0 justify-self-start am-b-link" @click="addRow">+ Add</button>
                    <div v-if="ctx.err('sched_day', 'sched_start', 'sched_end')" class="invalid-feedback d-block">{{ ctx.err('sched_day', 'sched_start', 'sched_end') }}</div>
                </div>
                <p class="am-b-help">To limit when your ads can run, set an ad schedule. Your ads will only run during these times. No schedule = all days, all times. Times are in the account's time zone.</p>
            </div>
        </section>

        <section id="g-url" class="portal-card am-bsec">
            <h3>Campaign URL options</h3>
            <div class="am-b-side">
                <div class="d-grid gap-3">
                    <div>
                        <label class="form-label" for="g-tt">Tracking template</label>
                        <input id="g-tt" v-model.trim="f.tracking" maxlength="2048" class="form-control" placeholder="https://www.trackingtemplate.foo/?url={lpurl}&id=5" :class="{ 'is-invalid': ctx.err('tracking') }">
                        <div v-if="ctx.err('tracking')" class="invalid-feedback">{{ ctx.err('tracking') }}</div>
                    </div>
                    <div>
                        <label class="form-label" for="g-sfx">Final URL suffix</label>
                        <input id="g-sfx" v-model.trim="f.url_suffix" maxlength="2048" class="form-control" placeholder="param1=value1&param2=value2" :class="{ 'is-invalid': ctx.err('url_suffix') }">
                        <div v-if="ctx.err('url_suffix')" class="invalid-feedback">{{ ctx.err('url_suffix') }}</div>
                    </div>
                    <div>
                        <span class="am-b-label">Custom parameters</span>
                        <div v-for="(p, i) in f.params" :key="i" class="am-b-param">
                            <span class="text-muted">{_</span>
                            <input v-model.trim="p.key" maxlength="16" class="form-control am-b-w140" placeholder="Name" :aria-label="`Parameter name ${i + 1}`">
                            <span class="text-muted">} =</span>
                            <input v-model="p.value" maxlength="250" class="form-control" placeholder="Value" :aria-label="`Parameter value ${i + 1}`">
                        </div>
                        <div v-if="ctx.err('param_key', 'param_value')" class="invalid-feedback d-block">{{ ctx.err('param_key', 'param_value') }}</div>
                    </div>
                </div>
                <p class="am-b-help">The tracking template is the URL you want the ad click to go to for tracking.</p>
            </div>
        </section>

        <section id="g-feeds" class="portal-card am-bsec am-b-off">
            <h3>Page feeds</h3>
            <p class="am-b-help">Page feeds (which URLs to use in your campaign) are added in Google Ads under Business data, then picked for the campaign there.</p>
        </section>

        <section id="g-more" class="portal-card am-bsec">
            <h3>More settings</h3>
            <span class="am-b-label">Ad rotation</span>
            <div class="am-b-tiles am-b-tiles--2">
                <label v-for="(t, k) in ROTATION" :key="k" class="am-b-tile" :class="{ 'is-on': f.ad_rotation === k }"><input v-model="f.ad_rotation" type="radio" :value="k"><span><strong>{{ t }}</strong></span></label>
            </div>
            <span class="am-b-label">Start and end dates</span>
            <div class="d-flex flex-wrap gap-3">
                <div>
                    <label class="form-label small" for="g-sd">Start date</label>
                    <input id="g-sd" v-model="f.start_date" type="date" class="form-control" :min="ctx.today" :class="{ 'is-invalid': ctx.err('start_date') }">
                    <div v-if="ctx.err('start_date')" class="invalid-feedback">{{ ctx.err('start_date') }}</div>
                </div>
                <div>
                    <label class="form-label small" for="g-ed">End date <span class="text-muted">(optional)</span></label>
                    <input id="g-ed" v-model="f.end_date" type="date" class="form-control" :min="f.start_date || ctx.today" :class="{ 'is-invalid': ctx.err('end_date') }">
                    <div v-if="ctx.err('end_date')" class="invalid-feedback">{{ ctx.err('end_date') }}</div>
                </div>
            </div>
        </section>
    </div>
</template>

<script setup>
/** Google builder, step 3 "Campaign settings": networks, locations, languages, EU political ads, audiences, ad schedule, URL options, rotation and dates. */
import { computed } from 'vue';
import SearchAdd from './SearchAdd.vue';
import { EU, LOCATION_OPTIONS, ROTATION, SCHEDULE_GROUPS, hourLabel } from './google';

const props = defineProps({ f: { type: Object, required: true }, ctx: { type: Object, required: true } });

const audiences = computed(() => Object.entries(props.ctx.data.audienceList || {}).map(([id, n]) => [String(id), n]));
const dayOptions = computed(() => ({ ...SCHEDULE_GROUPS, ...(props.ctx.catalog.days || {}) }));

function addRow() {
    props.f.schedule.push({ day: '', start: 0, end: 24 });
}
</script>
