<template>
    <CrmModal :open="open" title="Add asset" size="lg" @close="$emit('close')">
        <form id="am-dlg-asset" class="am-form" @submit.prevent="save">
            <fieldset class="am-f">
                <legend class="am-legend">Asset type</legend>
                <div class="am-choice am-choice--4">
                    <label v-for="(o, k) in KINDS" :key="k" class="am-choice__item" :class="{ 'is-on': form.kind === k }">
                        <input v-model="form.kind" type="radio" class="form-check-input" name="kind" :value="k">
                        <span><strong>{{ o[0] }}</strong><small>{{ o[1] }}</small></span>
                    </label>
                </div>
                <p v-if="errors.kind" class="am-err">{{ errors.kind }}</p>
            </fieldset>

            <div v-if="['callout', 'sitelink'].includes(form.kind)" class="am-f">
                <label for="as-t">{{ form.kind === 'sitelink' ? 'Link text' : 'Callout text' }}</label>
                <input id="as-t" v-model="form.text" type="text" class="form-control form-control-sm" maxlength="25" placeholder="Free consultation">
                <p class="text-muted small mb-0">Up to 25 characters.</p>
                <p v-if="errors.text" class="am-err">{{ errors.text }}</p>
            </div>

            <template v-if="form.kind === 'sitelink'">
                <div class="am-f">
                    <label for="as-u">Final URL</label>
                    <input id="as-u" v-model="form.url" type="text" class="form-control form-control-sm" maxlength="1000" placeholder="https://example.com/contact">
                    <p v-if="errors.url" class="am-err">{{ errors.url }}</p>
                </div>
                <div class="am-f">
                    <label for="as-d1">Description line 1 <span class="text-muted small fw-normal">(optional)</span></label>
                    <input id="as-d1" v-model="form.description1" type="text" class="form-control form-control-sm" maxlength="35">
                </div>
                <div class="am-f">
                    <label for="as-d2">Description line 2 <span class="text-muted small fw-normal">(optional)</span></label>
                    <input id="as-d2" v-model="form.description2" type="text" class="form-control form-control-sm" maxlength="35">
                    <p v-if="errors.description1 || errors.description2" class="am-err">{{ errors.description1 || errors.description2 }}</p>
                </div>
            </template>

            <div v-if="form.kind === 'call'" class="am-f">
                <label for="as-p">Phone number</label>
                <div class="am-inline">
                    <select v-model="form.country" class="form-select form-select-sm w-auto" aria-label="Country">
                        <option v-for="(n, iso) in countries" :key="iso" :value="iso" :title="n">{{ iso }}</option>
                    </select>
                    <input id="as-p" v-model="form.phone" type="text" class="form-control form-control-sm" maxlength="30" placeholder="+971 50 000 0000">
                </div>
                <p v-if="errors.phone || errors.country" class="am-err">{{ errors.phone || errors.country }}</p>
            </div>

            <template v-if="form.kind === 'lead_form'">
                <div class="am-grid-2">
                    <div class="am-f">
                        <label for="as-lfb">Business name</label>
                        <input id="as-lfb" v-model="form.lf_business" class="form-control form-control-sm" maxlength="25">
                        <p v-if="errors.lf_business" class="am-err">{{ errors.lf_business }}</p>
                    </div>
                    <div class="am-f">
                        <label for="as-lfh">Headline</label>
                        <input id="as-lfh" v-model="form.lf_headline" class="form-control form-control-sm" maxlength="30" placeholder="Get a free IT assessment">
                        <p v-if="errors.lf_headline" class="am-err">{{ errors.lf_headline }}</p>
                    </div>
                </div>
                <div class="am-f">
                    <label for="as-lfd">Description</label>
                    <textarea id="as-lfd" v-model="form.lf_description" class="form-control form-control-sm" maxlength="200" rows="3"></textarea>
                    <p v-if="errors.lf_description" class="am-err">{{ errors.lf_description }}</p>
                </div>
                <fieldset class="am-f">
                    <legend class="am-legend">Questions</legend>
                    <div class="am-pick">
                        <label><input type="checkbox" class="form-check-input" checked disabled> Name</label>
                        <label><input type="checkbox" class="form-check-input" checked disabled> Email</label>
                        <label><input type="checkbox" class="form-check-input" checked disabled> Phone number</label>
                        <label v-for="(t, k) in questions" :key="k"><input v-model="form.lf_questions" type="checkbox" class="form-check-input" :value="k"> {{ t }}</label>
                    </div>
                </fieldset>
                <div class="am-grid-2">
                    <div class="am-f">
                        <label for="as-lfc">Call to action</label>
                        <select id="as-lfc" v-model="form.lf_cta" class="form-select form-select-sm">
                            <option v-for="(t, k) in catalog.data?.lead_form_ctas || {}" :key="k" :value="k">{{ t }}</option>
                        </select>
                        <p v-if="errors.lf_cta" class="am-err">{{ errors.lf_cta }}</p>
                    </div>
                    <div class="am-f">
                        <label for="as-lfct">Call to action description <span class="text-muted small fw-normal">(optional)</span></label>
                        <input id="as-lfct" v-model="form.lf_cta_text" class="form-control form-control-sm" maxlength="30">
                    </div>
                </div>
                <div class="am-f">
                    <label for="as-lfp">Privacy policy URL</label>
                    <input id="as-lfp" v-model="form.lf_privacy" type="url" class="form-control form-control-sm" maxlength="500" placeholder="https://www.example.com/privacy">
                    <p v-if="errors.lf_privacy" class="am-err">{{ errors.lf_privacy }}</p>
                </div>
                <p class="text-muted small mb-0">Submissions are delivered to the CRM automatically and go to the person and event set in this account's Settings.</p>
            </template>

            <fieldset class="am-f">
                <legend class="am-legend">Show it on</legend>
                <div class="am-choice am-choice--2">
                    <label class="am-choice__item" :class="{ 'is-on': form.scope === 'account' }">
                        <input v-model="form.scope" type="radio" class="form-check-input" name="scope" value="account"><span><strong>All campaigns</strong><small>Account level</small></span>
                    </label>
                    <label class="am-choice__item" :class="{ 'is-on': form.scope === 'campaign' }">
                        <input v-model="form.scope" type="radio" class="form-check-input" name="scope" value="campaign"><span><strong>Chosen campaigns</strong><small>Campaign level</small></span>
                    </label>
                </div>
            </fieldset>
            <CampaignPick v-if="form.scope === 'campaign'" v-model="form.campaign_ids" :campaigns="data.campaignChoices" :error="errors.campaign_ids" />
            <p v-if="error && !Object.keys(errors).length" class="am-err" role="alert">{{ error }}</p>
        </form>
        <template #footer>
            <button type="button" class="btn btn-sm portal-btn-ghost" @click="$emit('close')">Cancel</button>
            <button type="submit" form="am-dlg-asset" class="btn btn-sm btn-primary" :disabled="busy">Add asset</button>
        </template>
    </CrmModal>
</template>

<script setup>
/** LeadSnap's ads/_dialog_asset: Assets > Add asset — a callout, sitelink, call or lead form, for the whole account or chosen campaigns. */
import { computed, reactive, watch } from 'vue';
import CrmModal from '../../../../components/CrmModal.vue';
import { catalog } from '../../ads';
import CampaignPick from './CampaignPick.vue';
import { useSubmit } from './tableUtils';

const props = defineProps({
    open: { type: Boolean, default: false },
    account: { type: Object, required: true },
    data: { type: Object, required: true },
});
const emit = defineEmits(['close', 'done']);

const KINDS = {
    callout: ['Callout', 'Short text, like "24/7 support"'], sitelink: ['Sitelink', 'A link to a page of your site'], call: ['Call', 'Your phone number'],
    lead_form: ['Lead form', 'A form in your ad; leads come into the CRM'],
};
/** The extra questions a Google lead form takes (the catalog's lead form questions this endpoint accepts). */
const GOOGLE_QUESTIONS = ['CITY', 'COMPANY_NAME', 'JOB_TITLE'];
const questions = computed(() => Object.fromEntries(GOOGLE_QUESTIONS.filter((k) => catalog.data?.questions?.[k]).map((k) => [k, catalog.data.questions[k]])));
const countries = computed(() => catalog.data?.countries || {});
const { busy, errors, error, submit, reset } = useSubmit();
const blank = () => ({
    kind: 'callout', text: '', url: '', description1: '', description2: '', country: 'AE', phone: '',
    lf_business: String(props.account.name || '').slice(0, 25), lf_headline: '', lf_description: '', lf_questions: [], lf_cta: 'GET_QUOTE', lf_cta_text: '', lf_privacy: '',
    scope: props.data.campaignId ? 'campaign' : 'account', campaign_ids: props.data.campaignId ? [String(props.data.campaignId)] : [],
});
const form = reactive(blank());

watch(() => props.open, (o) => {
    if (!o) return;
    reset();
    Object.assign(form, blank());
}, { immediate: true });

async function save() {
    const body = { ...form };
    if (form.scope !== 'campaign') delete body.campaign_ids;
    if (form.kind !== 'lead_form') ['lf_business', 'lf_headline', 'lf_description', 'lf_questions', 'lf_cta', 'lf_cta_text', 'lf_privacy'].forEach((k) => delete body[k]);
    if (await submit('post', `/ad-manager/accounts/${props.account.id}/assets/add`, body)) emit('done');
}
</script>
