<template>
    <div>
        <section id="g-objective" class="portal-card am-bsec">
            <h2>Choose your objective</h2>
            <p class="am-b-help">Select an objective to tailor your experience to the goals and settings that will work best for your campaign.</p>
            <div class="am-b-tiles">
                <label v-for="o in OBJECTIVES" :key="o.value" class="am-b-tile" :class="{ 'is-on': f.objective === o.value }">
                    <input v-model="f.objective" type="radio" name="objective" :value="o.value">
                    <span><strong>{{ o.title }}</strong><small>{{ o.sub }}</small></span>
                </label>
            </div>
            <div v-if="ctx.err('objective')" class="invalid-feedback d-block">{{ ctx.err('objective') }}</div>
        </section>

        <section v-if="f.objective !== 'none'" id="g-goal" class="portal-card am-bsec">
            <h2>Select the ways that you'd like to reach your goal</h2>
            <div class="am-b-goals">
                <label class="am-b-row">
                    <input v-model="f.goals" class="form-check-input" type="checkbox" value="website">
                    <span><strong>Website visits</strong><small>People go to your website from your ads</small></span>
                </label>
                <div v-if="f.goals.includes('website')" class="am-b-goal-more">
                    <label class="form-label" for="g-gw">Your business's website</label>
                    <input id="g-gw" v-model.trim="f.website" type="url" maxlength="500" class="form-control" placeholder="https://www.example.com">
                </div>

                <label class="am-b-row">
                    <input v-model="f.goals" class="form-check-input" type="checkbox" value="calls">
                    <span><strong>Phone calls</strong><small>People call you from your ads (adds a call asset)</small></span>
                </label>
                <div v-if="f.goals.includes('calls')" class="am-b-goal-more">
                    <label class="form-label" for="g-ph">Phone number</label>
                    <div class="d-flex gap-2 am-b-w440">
                        <select v-model="f.call_country" class="form-select w-auto" aria-label="Country" :class="{ 'is-invalid': ctx.err('call_country') }">
                            <option v-for="(n, iso) in ctx.catalog.countries" :key="iso" :value="iso">{{ n }}</option>
                        </select>
                        <input id="g-ph" v-model.trim="f.call_phone" maxlength="30" class="form-control" placeholder="+971 50 000 0000" required
                               :class="{ 'is-invalid': ctx.err('call_phone') }">
                    </div>
                    <div v-if="ctx.err('call_phone', 'call_country')" class="invalid-feedback d-block">{{ ctx.err('call_phone', 'call_country') }}</div>
                </div>

                <label class="am-b-row is-off">
                    <input class="form-check-input" type="checkbox" disabled>
                    <span><strong>Shop visits</strong><small>Needs your Google Business Profile linked in Google Ads (location assets)</small></span>
                </label>

                <label class="am-b-row">
                    <input v-model="f.goals" class="form-check-input" type="checkbox" value="lead_form">
                    <span><strong>Lead form submissions</strong><small>People fill in a form in your ad. Every submission comes straight into the CRM's Leads.</small></span>
                </label>
                <div v-if="f.goals.includes('lead_form')" class="am-b-goal-more">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="lf-b">Business name</label>
                            <CountField id="lf-b" v-model="f.lf_business" :max="25" required :invalid="!!ctx.err('lf_business')" />
                            <div v-if="ctx.err('lf_business')" class="invalid-feedback d-block">{{ ctx.err('lf_business') }}</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="lf-h">Headline</label>
                            <CountField id="lf-h" v-model="f.lf_headline" :max="30" required placeholder="Get a free property valuation" :invalid="!!ctx.err('lf_headline')" />
                            <div v-if="ctx.err('lf_headline')" class="invalid-feedback d-block">{{ ctx.err('lf_headline') }}</div>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="lf-d">Description</label>
                            <CountField id="lf-d" v-model="f.lf_description" :max="200" :rows="3" required :invalid="!!ctx.err('lf_description')"
                                        placeholder="Tell us what you need and our team will call you back within one working day." />
                            <div v-if="ctx.err('lf_description')" class="invalid-feedback d-block">{{ ctx.err('lf_description') }}</div>
                        </div>
                        <fieldset class="col-12">
                            <legend class="form-label">Questions</legend>
                            <div class="am-b-pick">
                                <label><input class="form-check-input" type="checkbox" checked disabled> Name</label>
                                <label><input class="form-check-input" type="checkbox" checked disabled> Email</label>
                                <label><input class="form-check-input" type="checkbox" checked disabled> Phone number</label>
                                <label v-for="q in leadQuestions" :key="q.value"><input v-model="f.lf_questions" class="form-check-input" type="checkbox" :value="q.value"> {{ q.label }}</label>
                            </div>
                            <p class="am-b-help">Name, email and phone are always asked, so the CRM can reach every lead.</p>
                        </fieldset>
                        <div class="col-md-6">
                            <label class="form-label" for="lf-cta">Call to action</label>
                            <select id="lf-cta" v-model="f.lf_cta" class="form-select" required :class="{ 'is-invalid': ctx.err('lf_cta') }">
                                <option v-for="(t, k) in ctx.catalog.lead_form_ctas" :key="k" :value="k">{{ t }}</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="lf-ct">Call to action description <span class="text-muted">(optional)</span></label>
                            <CountField id="lf-ct" v-model="f.lf_cta_text" :max="30" :invalid="!!ctx.err('lf_cta_text')" />
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="lf-p">Privacy policy URL</label>
                            <input id="lf-p" v-model.trim="f.lf_privacy" type="url" maxlength="500" class="form-control" required placeholder="https://www.example.com/privacy"
                                   :class="{ 'is-invalid': ctx.err('lf_privacy') }">
                            <div v-if="ctx.err('lf_privacy')" class="invalid-feedback">{{ ctx.err('lf_privacy') }}</div>
                        </div>
                    </div>
                    <p class="am-b-help">Leads are delivered to the CRM automatically and go to the person and event set in this account's Settings.</p>
                </div>

                <label class="am-b-row is-off">
                    <input class="form-check-input" type="checkbox" disabled>
                    <span><strong>Messages from your ads</strong><small>Needs a verified messaging set-up in Google Ads (message assets)</small></span>
                </label>
            </div>
        </section>

        <section id="g-type" class="portal-card am-bsec">
            <h2>Select a campaign type</h2>
            <div class="am-b-tiles">
                <label class="am-b-tile is-on">
                    <input type="radio" name="type" value="search" checked>
                    <span><strong>Search</strong><small>Reach people interested in your product or service with text ads on Google Search</small></span>
                </label>
                <label v-for="[t, h] in OTHER_TYPES" :key="t" class="am-b-tile is-off" title="Create this type in Google Ads">
                    <input type="radio" disabled>
                    <span><strong>{{ t }}</strong><small>{{ h }}</small><em>Create in Google Ads</em></span>
                </label>
            </div>
        </section>

        <section id="g-name" class="portal-card am-bsec">
            <h2>Campaign name</h2>
            <input v-model="f.name" maxlength="120" class="form-control am-b-w420" required aria-label="Campaign name" :class="{ 'is-invalid': ctx.err('name') }">
            <div v-if="ctx.err('name')" class="invalid-feedback">{{ ctx.err('name') }}</div>
        </section>
    </div>
</template>

<script setup>
/** Google builder, step 1 "Search": objective, ways to reach the goal (website, calls, lead form), campaign type, name. */
import { computed } from 'vue';
import CountField from './CountField.vue';
import { LEAD_FORM_QUESTIONS, OBJECTIVES, OTHER_TYPES } from './google';

const props = defineProps({ f: { type: Object, required: true }, ctx: { type: Object, required: true } });

// labels from the catalog's question list; Google's form offers CITY, COMPANY_NAME and JOB_TITLE
const leadQuestions = computed(() => LEAD_FORM_QUESTIONS.map((value) => ({ value, label: props.ctx.catalog.questions?.[value] || value })));
</script>
