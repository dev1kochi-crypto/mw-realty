<template>
    <div class="am-mc-level">
        <section class="portal-card am-bsec am-mc-name">
            <h3>Ad name</h3>
            <div class="am-mc-row am-mc-row--plain"><p>{{ s.names.ad }}</p><button type="button" class="am-b-linkbtn" @click="$emit('back')">Change</button></div>
        </section>

        <section class="portal-card am-bsec">
            <h3>Identity</h3>
            <div class="am-f">
                <label class="form-label" for="mc-page">Facebook Page</label>
                <select v-if="ctx.data.pages?.length" id="mc-page" v-model="f.page_id" class="form-select" required :class="{ 'is-invalid': ctx.err('page_id') }">
                    <option v-for="pg in ctx.data.pages" :key="pg.id" :value="pg.id">{{ pg.name }}</option>
                </select>
                <p v-else class="am-chip-warn">
                    <i class="fas fa-triangle-exclamation me-1"></i>No Facebook Page is connected for this ad account. Ads run from a Page: connect one in
                    <RouterLink :to="{ name: 'integrations.facebook' }">Integrations › Facebook</RouterLink>, then come back here.
                </p>
                <div v-if="ctx.err('page_id')" class="invalid-feedback d-block">{{ ctx.err('page_id') }}</div>
            </div>
            <div class="am-f">
                <label class="form-label" for="mc-ig">Instagram account <span class="text-muted fw-normal">(optional)</span></label>
                <select id="mc-ig" v-model="f.instagram_id" class="form-select">
                    <option value="">Use Facebook Page</option>
                    <option v-for="ig in ctx.data.igAccounts || []" :key="ig.id" :value="ig.id">@{{ ig.name }}</option>
                </select>
            </div>
        </section>

        <section class="portal-card am-bsec">
            <h3>Ad setup</h3>
            <div class="am-f">
                <span class="am-b-label">Format</span>
                <div class="am-b-tiles am-b-tiles--3">
                    <label class="am-b-tile"><input type="radio" checked><span><strong>Single image</strong></span></label>
                    <label class="am-b-tile is-off"><input type="radio" disabled><span><strong>Video</strong><small>In Ads Manager</small></span></label>
                    <label class="am-b-tile is-off"><input type="radio" disabled><span><strong>Carousel</strong><small>In Ads Manager</small></span></label>
                </div>
            </div>
            <div class="am-mc-row am-mc-row--plain">
                <span><strong>Multi-advertiser ads</strong><small class="am-mc-help">Your ad can appear alongside other ads in the same ad unit, so more people who are likely to be interested see it.</small></span>
                <label class="am-mc-switch"><input v-model="f.multi_advertiser" type="checkbox"><span aria-hidden="true"></span><span class="visually-hidden">Multi-advertiser ads</span></label>
            </div>
        </section>

        <section class="portal-card am-bsec">
            <h3>Ad creative</h3>
            <div class="am-f">
                <label class="form-label" for="mc-img">Media</label>
                <input id="mc-img" type="file" class="form-control" accept="image/png,image/jpeg" required :class="{ 'is-invalid': ctx.err('image') }" @change="$emit('image', $event.target.files[0] || null)">
                <div v-if="ctx.err('image')" class="invalid-feedback">{{ ctx.err('image') }}</div>
                <p class="am-b-help">JPG or PNG. Square (1:1) or 4:5 works best in feeds.<template v-if="ctx.isDraft"> Images are not kept in drafts: choose it again before publishing.</template></p>
            </div>
            <div class="am-f">
                <label class="form-label" for="mc-pt">Primary text</label>
                <CountField id="mc-pt" v-model="f.primary_text" :max="2000" :rows="3" required :invalid="!!ctx.err('primary_text')" />
                <div v-if="ctx.err('primary_text')" class="invalid-feedback d-block">{{ ctx.err('primary_text') }}</div>
            </div>
            <div class="am-f">
                <label class="form-label" for="mc-hl">Headline</label>
                <CountField id="mc-hl" v-model="f.headline" :max="255" required :invalid="!!ctx.err('headline')" />
                <div v-if="ctx.err('headline')" class="invalid-feedback d-block">{{ ctx.err('headline') }}</div>
            </div>
            <div class="am-f">
                <label class="form-label" for="mc-ds">Description <span class="text-muted fw-normal">(optional)</span></label>
                <CountField id="mc-ds" v-model="f.description" :max="255" :invalid="!!ctx.err('description')" />
            </div>
            <div class="am-f">
                <label class="form-label" for="mc-cta">Call to action</label>
                <select id="mc-cta" v-model="f.cta" class="form-select"><option v-for="(t, k) in CTAS" :key="k" :value="k">{{ t }}</option></select>
            </div>
        </section>

        <section class="portal-card am-bsec">
            <h3>Destination</h3>
            <div class="am-b-tiles am-b-tiles--2">
                <label class="am-b-tile"><input v-model="f.destination" type="radio" value="website"><span><strong>Website</strong><small>Send people to your site</small></span></label>
                <label class="am-b-tile" :class="{ 'is-off': f.objective !== 'leads' }"><input v-model="f.destination" type="radio" value="instant_form" :disabled="f.objective !== 'leads'">
                    <span><strong>Instant form</strong><small>Leads fill in a form in the ad; they come into the CRM</small></span></label>
            </div>
            <div v-if="ctx.err('destination')" class="invalid-feedback d-block">{{ ctx.err('destination') }}</div>
            <div class="am-f">
                <label class="form-label" for="mc-url">Website URL <span v-if="isForm" class="text-muted fw-normal">(optional, for the thank-you screen)</span></label>
                <input id="mc-url" v-model.trim="f.website" type="url" maxlength="1000" class="form-control" placeholder="https://www.example.com" :required="!isForm"
                       :class="{ 'is-invalid': ctx.err('website') }">
                <div v-if="ctx.err('website')" class="invalid-feedback">{{ ctx.err('website') }}</div>
            </div>

            <div v-if="isForm" class="d-grid gap-3">
                <div class="am-b-tiles am-b-tiles--2">
                    <label class="am-b-tile"><input v-model="f.form_mode" type="radio" value="new"><span><strong>Create form</strong></span></label>
                    <label class="am-b-tile"><input v-model="f.form_mode" type="radio" value="existing"><span><strong>Use an existing form</strong></span></label>
                </div>

                <div v-if="f.form_mode === 'existing'" class="am-f">
                    <div class="am-mc-forms-top">
                        <div class="am-mc-tabs" role="group" aria-label="Form status">
                            <button type="button" :class="{ 'is-on': formTab === 'active' }" :aria-pressed="formTab === 'active'" @click="formTab = 'active'">Active</button>
                            <button type="button" :class="{ 'is-on': formTab === 'archived' }" :aria-pressed="formTab === 'archived'" @click="formTab = 'archived'">Archived</button>
                        </div>
                        <input v-model="formSearch" type="search" class="form-control" placeholder="Search forms" aria-label="Search forms">
                    </div>
                    <div v-if="shownForms.length" class="am-b-list am-mc-formlist" role="radiogroup" aria-label="Instant form">
                        <label v-for="x in shownForms" :key="x.id">
                            <input v-model="f.form_id" class="form-check-input" type="radio" name="form_id" :value="x.id" required>
                            <span>{{ x.name }}</span><small v-if="x.created">Created {{ x.created }}</small>
                        </label>
                    </div>
                    <p v-else class="am-b-help">{{ formsNote }}</p>
                    <div v-if="ctx.err('form_id', 'form_mode')" class="invalid-feedback d-block">{{ ctx.err('form_id', 'form_mode') }}</div>
                </div>

                <div v-else class="d-grid gap-3">
                    <div class="am-f">
                        <label class="form-label" for="mc-fn">Form name <span class="text-muted fw-normal">(optional)</span></label>
                        <input id="mc-fn" v-model="f.form_name" maxlength="90" class="form-control">
                    </div>
                    <fieldset class="am-f">
                        <legend class="form-label">Form type</legend>
                        <div class="am-b-tiles am-b-tiles--2">
                            <label class="am-b-tile"><input v-model="f.higher_intent" type="radio" value="0">
                                <span><strong>More volume</strong><small>Make your form quick to fill out and easy to submit on a mobile device.</small></span></label>
                            <label class="am-b-tile"><input v-model="f.higher_intent" type="radio" value="1">
                                <span><strong>Higher intent</strong><small>Add a step that gives people a chance to review and confirm their info before submitting.</small></span></label>
                        </div>
                    </fieldset>
                    <fieldset class="am-f">
                        <legend class="form-label">Intro <span class="text-muted fw-normal">(optional)</span></legend>
                        <label class="form-label small" for="mc-ih">Headline</label>
                        <input id="mc-ih" v-model="f.intro_headline" maxlength="60" class="form-control">
                        <label class="form-label small" for="mc-it">Description</label>
                        <textarea id="mc-it" v-model="f.intro_text" rows="2" maxlength="600" class="form-control"></textarea>
                    </fieldset>
                    <fieldset class="am-f">
                        <legend class="form-label">Questions</legend>
                        <p class="am-b-help">Prefill questions: Meta fills them in from people's profiles.</p>
                        <div class="am-b-pick">
                            <label><input class="form-check-input" type="checkbox" checked disabled> Full name</label>
                            <label><input class="form-check-input" type="checkbox" checked disabled> Email</label>
                            <label><input class="form-check-input" type="checkbox" checked disabled> Phone number</label>
                            <label><input v-model="f.questions" class="form-check-input" type="checkbox" value="WORK_EMAIL"> Work email</label>
                            <label v-for="(t, k) in ctx.catalog.questions" :key="k"><input v-model="f.questions" class="form-check-input" type="checkbox" :value="k"> {{ t }}</label>
                        </div>
                    </fieldset>
                    <div class="am-f">
                        <label class="form-label" for="mc-pp">Privacy policy URL</label>
                        <input id="mc-pp" v-model.trim="f.privacy_url" type="url" maxlength="500" class="form-control" required placeholder="https://www.example.com/privacy"
                               :class="{ 'is-invalid': ctx.err('privacy_url') }">
                        <div v-if="ctx.err('privacy_url')" class="invalid-feedback">{{ ctx.err('privacy_url') }}</div>
                    </div>
                    <fieldset class="am-f">
                        <legend class="form-label">Completion message <span class="text-muted fw-normal">(optional)</span></legend>
                        <label class="form-label small" for="mc-tt">Headline</label>
                        <input id="mc-tt" v-model="f.thanks_title" maxlength="60" class="form-control" placeholder="Thanks, you're all set.">
                        <label class="form-label small" for="mc-tb">Description</label>
                        <textarea id="mc-tb" v-model="f.thanks_body" rows="2" maxlength="600" class="form-control" placeholder="You can visit our website or exit the form now."></textarea>
                        <label class="form-label small" for="mc-tbt">Button text <span class="text-muted fw-normal">(uses the website URL above)</span></label>
                        <input id="mc-tbt" v-model="f.thanks_button" maxlength="30" class="form-control" placeholder="View website">
                    </fieldset>
                    <fieldset class="am-f am-mc-later">
                        <legend class="form-label">Quality filters</legend>
                        <label class="am-mc-check"><input class="form-check-input" type="checkbox" disabled><span><strong>SMS verification</strong><small>People confirm their phone number with a code before submitting.</small><small class="am-mc-soon">Set up in Ads Manager after publishing</small></span></label>
                        <label class="am-mc-check"><input class="form-check-input" type="checkbox" disabled><span><strong>Email verification</strong><small>People confirm their email address with a code before submitting.</small><small class="am-mc-soon">Set up in Ads Manager after publishing</small></span></label>
                    </fieldset>
                </div>

                <div class="am-mc-note"><strong>Automated lead delivery</strong><span>Every lead from this form comes into the CRM automatically, with its answers, campaign and ad. No set-up is needed.</span></div>
                <p class="am-b-help">Your page must accept Meta's Lead Ads Terms once before lead ads can run; Meta says so when you publish if it hasn't.</p>
            </div>
        </section>

        <section v-if="isForm" class="portal-card am-bsec am-mc-later">
            <h3>Instant form lead nurturing</h3>
            <p class="am-b-help">Follow up with people after they submit your form.</p>
            <label v-for="[t, h] in NURTURE" :key="t" class="am-mc-check"><input class="form-check-input" type="checkbox" disabled>
                <span><strong>{{ t }}</strong><small>{{ h }}</small><small class="am-mc-soon">Set up in Ads Manager after publishing</small></span></label>
        </section>

        <section class="portal-card am-bsec am-mc-later">
            <div class="am-mc-row am-mc-row--plain"><h3 class="am-mc-h3-plain">Creative testing</h3>
                <label class="am-mc-switch"><input type="checkbox" disabled><span aria-hidden="true"></span><span class="visually-hidden">Creative testing</span></label></div>
            <p class="am-b-help">Test up to 5 versions of this ad against each other, with a share of the ad set's budget.</p>
            <small class="am-mc-soon">Set up in Ads Manager after publishing</small>
        </section>

        <section class="portal-card am-bsec">
            <h3>Tracking</h3>
            <fieldset class="am-f">
                <legend class="form-label">Events</legend>
                <label class="am-mc-check"><input v-model="f.track_website" class="form-check-input" type="checkbox" :disabled="!s.hasPixels">
                    <span><strong>Website events</strong><small>{{ s.hasPixels ? 'Track the actions people take on your website after seeing this ad.' : 'This account has no pixel. Create one in Events Manager to track website events.' }}</small></span></label>
                <div v-if="s.hasPixels && f.track_website" class="am-f am-mc-in1">
                    <label class="form-label" for="mc-tpx">Dataset (Meta pixel)</label>
                    <select id="mc-tpx" v-model="f.track_pixel" class="form-select" required :class="{ 'is-invalid': ctx.err('track_pixel') }">
                        <option v-for="px in ctx.data.pixels" :key="px.id" :value="px.id">{{ px.name }} ({{ px.status }})</option>
                    </select>
                    <div v-if="ctx.err('track_pixel')" class="invalid-feedback">{{ ctx.err('track_pixel') }}</div>
                </div>
                <label v-for="[t, h] in EVENTS_LATER" :key="t" class="am-mc-check am-mc-later"><input class="form-check-input" type="checkbox" disabled>
                    <span><strong>{{ t }}</strong><small>{{ h }}</small><small class="am-mc-soon">Set up in Ads Manager after publishing</small></span></label>
            </fieldset>
            <div class="am-f">
                <label class="form-label" for="mc-tags">URL parameters <span class="text-muted fw-normal">(optional)</span></label>
                <input id="mc-tags" v-model.trim="f.url_tags" maxlength="1000" class="form-control" placeholder="key1=value1&key2=value2" pattern="[^\s?#]+=[^\s]*"
                       title="key1=value1&key2=value2, no spaces" :class="{ 'is-invalid': ctx.err('url_tags') }">
                <div v-if="ctx.err('url_tags')" class="invalid-feedback">{{ ctx.err('url_tags') }}</div>
                <p class="am-b-help">Added to the end of your website links, e.g. {{ UTM_EXAMPLE }}.</p>
            </div>
            <div class="am-f am-mc-later">
                <span class="am-b-label">Third-party reporting</span>
                <p class="am-b-help">Track impressions and clicks with a third-party ad server or verification partner.</p>
                <small class="am-mc-soon">Set up in Ads Manager after publishing</small>
            </div>
        </section>
    </div>
</template>

<script setup>
/** Meta builder, Ad level: identity (Page, Instagram), creative with live preview, destination with the instant form, tracking. */
import { computed, ref } from 'vue';
import CountField from './CountField.vue';
import { CTAS } from './meta';

const props = defineProps({ f: { type: Object, required: true }, s: { type: Object, required: true }, ctx: { type: Object, required: true } });
defineEmits(['back', 'image']);

const NURTURE = [
    ['Messenger follow-up', 'Send a message in Messenger after someone submits.'], ['Instagram follow-up', 'Send a message in Instagram Direct after someone submits.'],
    ['WhatsApp follow-up', 'Send a message in WhatsApp after someone submits.'], ['Additional actions', 'Let people call you, visit your website or download a file from the completion screen.'],
];
const EVENTS_LATER = [['App events', 'Track actions in your app.'], ['Offline events', 'Track sales and actions that happen offline.'], ['CRM events', 'Send lead stages from your CRM to optimise for quality.']];

const UTM_EXAMPLE = 'utm_source=facebook&utm_medium=paid&utm_campaign={{campaign.name}}';
const isForm = computed(() => props.f.destination === 'instant_form');

// the page's forms as a list to pick from, with Meta's Active / Archived switch and a search box
const formTab = ref('active');
const formSearch = ref('');
const shownForms = computed(() => {
    const q = formSearch.value.trim().toLowerCase();
    return props.s.forms.filter((x) => x.archived === (formTab.value === 'archived') && (!q || x.name.toLowerCase().includes(q) || x.id.includes(q)));
});
const formsNote = computed(() => {
    if (props.s.formsNote) return props.s.formsNote;
    if (!props.s.forms.length) return 'This page has no forms yet: create one instead.';
    return formSearch.value.trim() ? 'No forms match your search.' : `This page has no ${formTab.value} forms.`;
});
</script>
