<template>
    <form ref="form" class="am-nc" novalidate @submit.prevent="publish">
        <p v-if="data.draft" class="portal-card am-bsec am-b-draft">
            <span>Continuing draft <strong>{{ data.draft.name }}</strong>, last saved {{ formatDateTime(data.draft.updated_at) }}.</span>
        </p>

        <section class="portal-card am-bsec">
            <h3 class="am-nc-h"><span class="am-nc-step">1</span> Where should it run?</h3>
            <div class="am-nc-opts">
                <label v-for="con in data.ready" :key="con.id" class="am-nc-opt">
                    <input type="radio" class="form-check-input" name="account" :value="con.id" :checked="con.id === data.c.id" @change="$emit('switch', con.id)">
                    <span><strong>{{ con.label }}</strong><span class="am-b-help">{{ con.name }} ({{ con.external_account_id }})</span></span>
                </label>
            </div>
            <p class="am-b-help">Only connected ad accounts are listed. Connect others on <RouterLink :to="{ name: 'ad-manager.accounts' }">Ad accounts</RouterLink>.</p>
        </section>

        <section class="portal-card am-bsec">
            <h3 class="am-nc-h"><span class="am-nc-step">2</span> What is it for?</h3>
            <div class="am-nc-opts">
                <label class="am-nc-opt"><input v-model="f.goal" class="form-check-input" type="radio" value="leads">
                    <span><strong>Get leads</strong><span class="am-b-help">Bids for the most conversions.</span></span></label>
                <label class="am-nc-opt"><input v-model="f.goal" class="form-check-input" type="radio" value="traffic">
                    <span><strong>Get website visits</strong><span class="am-b-help">Bids for the most clicks.</span></span></label>
            </div>
            <p class="am-b-help">Bing campaigns are Search campaigns. Bidding for conversions works best when conversion tracking is set up in that account.</p>
        </section>

        <section class="portal-card am-bsec">
            <h3 class="am-nc-h"><span class="am-nc-step">3</span> Name, budget and audience</h3>
            <div class="am-nc-grid">
                <div class="am-f">
                    <label class="form-label" for="nc-name">Campaign name</label>
                    <input id="nc-name" v-model="f.name" maxlength="120" class="form-control" required placeholder="e.g. Dubai Marina leads, Dec" :class="{ 'is-invalid': err('name') }">
                    <div v-if="err('name')" class="invalid-feedback">{{ err('name') }}</div>
                </div>
                <div class="am-f">
                    <label class="form-label" for="nc-budget">Daily budget <span v-if="cur" class="text-muted fw-normal">({{ cur }})</span></label>
                    <input id="nc-budget" v-model="f.budget" type="number" min="1" step="0.01" class="form-control" required :class="{ 'is-invalid': err('budget') }">
                    <div v-if="err('budget')" class="invalid-feedback">{{ err('budget') }}</div>
                </div>
                <div class="am-f am-nc-wide">
                    <label class="form-label" for="nc-web">Website (where the ad links to)</label>
                    <input id="nc-web" v-model.trim="f.website" type="url" maxlength="500" class="form-control" required placeholder="https://" :class="{ 'is-invalid': err('website') }">
                    <div v-if="err('website')" class="invalid-feedback">{{ err('website') }}</div>
                </div>
            </div>
            <p class="am-b-help">Bing campaigns are made for all locations. Narrow them down in Microsoft Advertising if you need to.</p>
            <p class="am-b-help">The platform may spend a little more on some days and less on others, averaging out to this. You pay the platform directly.</p>
        </section>

        <section class="portal-card am-bsec">
            <h3 class="am-nc-h"><span class="am-nc-step">4</span> The ad</h3>
            <div class="am-f">
                <label class="form-label" for="nc-kw">Keywords: what people search for (one per line)</label>
                <textarea id="nc-kw" v-model="f.keywords" rows="5" class="form-control" required placeholder="apartments for sale dubai marina&#10;off plan villas dubai" :class="{ 'is-invalid': err('keywords') }"></textarea>
                <div v-if="err('keywords')" class="invalid-feedback">{{ err('keywords') }}</div>
                <p class="am-b-help">Phrase match: the ad can show when a search contains the phrase.</p>
            </div>
            <div class="am-nc-grid">
                <div class="am-f">
                    <span class="am-b-label">Headlines (3 to 15, up to 30 characters each)</span>
                    <CountField v-for="(h, i) in f.headlines" :key="`h${i}`" v-model="f.headlines[i]" :max="30" :required="i < 3" :aria-label="`Headline ${i + 1}`"
                                :placeholder="`Headline ${i + 1}${i < 3 ? '' : ' (optional)'}`" />
                    <div v-if="err('headlines')" class="invalid-feedback d-block">{{ err('headlines') }}</div>
                </div>
                <div class="am-f">
                    <span class="am-b-label">Descriptions (2 to 4, up to 90 characters each)</span>
                    <CountField v-for="(d, i) in f.descriptions" :key="`d${i}`" v-model="f.descriptions[i]" :max="90" :rows="2" :required="i < 2" :aria-label="`Description ${i + 1}`"
                                :placeholder="`Description ${i + 1}${i < 2 ? '' : ' (optional)'}`" />
                    <div v-if="err('descriptions')" class="invalid-feedback d-block">{{ err('descriptions') }}</div>
                </div>
            </div>
        </section>

        <section class="portal-card am-bsec">
            <h3 class="am-nc-h"><span class="am-nc-step">5</span> Check and create</h3>
            <p class="am-b-help">{{ summary }}</p>
            <label class="am-b-check"><input v-model="f.confirm" class="form-check-input" type="checkbox" required>
                I understand that once this campaign is enabled it spends up to this budget every day on my ad account.</label>
            <div v-if="err('confirm')" class="invalid-feedback d-block">{{ err('confirm') }}</div>
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary" :disabled="busy"><span v-if="busy" class="spinner-border spinner-border-sm me-1"></span>Create paused campaign</button>
                <button type="button" class="btn portal-btn-ghost" :disabled="busy" @click="saveDraft"><i class="far fa-floppy-disk me-1"></i>Save as draft</button>
            </div>
        </section>
    </form>
</template>

<script setup>
/**
 * The quick form (LeadSnap's ads_campaign_create.blade.php) used for Microsoft Advertising: account, goal, name,
 * daily budget, website, keywords and a responsive search ad, created paused. Choosing a Google or Meta account
 * opens that platform's own builder.
 */
import { computed, nextTick, reactive, ref } from 'vue';
import { formatDateTime } from '../../ads';
import { fieldError, firstInvalid, slots, str } from './builder';

const props = defineProps({
    data: { type: Object, required: true },
    catalog: { type: Object, required: true },
    errors: { type: Object, default: null },
    failure: { type: String, default: '' },
    busy: { type: Boolean, default: false },
});
const emit = defineEmits(['submit', 'switch']);

const o = props.data.old || null;
const f = reactive({
    goal: str(o?.goal, 'leads'), name: str(o?.name), budget: str(o?.budget), website: str(o?.website), keywords: str(o?.keywords),
    headlines: slots(o?.headlines, 6), descriptions: slots(o?.descriptions, 4), confirm: false,
});
const form = ref(null);
const cur = computed(() => props.data.c.currency || '');
const err = (...keys) => fieldError(props.errors, ...keys);

const summary = computed(() => (f.name.trim() && f.budget
    ? `"${f.name.trim()}" on ${props.data.c.label}, ${f.goal === 'leads' ? 'for leads' : 'for website visits'}, ${f.budget} ${cur.value} a day. It is created paused.`
    : 'Fill in the steps above.'));

const payload = () => ({
    account: props.data.c.id, goal: f.goal, name: f.name, budget: f.budget, website: f.website, keywords: f.keywords,
    headlines: f.headlines, descriptions: f.descriptions, confirm: f.confirm,
});

function publish() {
    const bad = firstInvalid(form.value);
    if (bad) {
        nextTick(() => { bad.scrollIntoView({ block: 'center' }); bad.reportValidity(); });
        return;
    }
    emit('submit', { fields: payload(), files: {}, draft: false });
}
function saveDraft() {
    emit('submit', { fields: payload(), files: {}, draft: true });
}
</script>
