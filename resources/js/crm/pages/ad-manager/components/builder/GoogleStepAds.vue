<template>
    <div>
        <h2 class="am-b-title">Keywords and ads</h2>
        <p class="am-b-help am-b-lead">Ad groups help you organise your ads around a common theme. For the best results, focus your ads and keywords on one product or service.</p>

        <section id="g-final" class="portal-card am-bsec">
            <h3>Final URL</h3>
            <input v-model.trim="f.website" type="url" maxlength="500" class="form-control" required placeholder="https://www.example.com" aria-label="Final URL" :class="{ 'is-invalid': ctx.err('website') }">
            <div v-if="ctx.err('website')" class="invalid-feedback">{{ ctx.err('website') }}</div>
            <p class="am-b-help">Where will people go when they click your ad?</p>
            <label class="form-label" for="g-ag">Ad group name</label>
            <input id="g-ag" v-model="f.ad_group_name" maxlength="255" class="form-control am-b-w420" required :class="{ 'is-invalid': ctx.err('ad_group_name') }">
            <div v-if="ctx.err('ad_group_name')" class="invalid-feedback">{{ ctx.err('ad_group_name') }}</div>
        </section>

        <section id="g-kw" class="portal-card am-bsec">
            <h3>Keywords</h3>
            <div class="am-b-kwideas">
                <p class="fw-bold mb-0">Get keyword suggestions <span class="text-muted fw-normal">(optional)</span></p>
                <p class="am-b-help">Google Ads can find keywords for you by scanning a web page or seeing what's working for similar products or services.</p>
                <input v-model.trim="ideaUrl" type="url" class="form-control" placeholder="Final URL" aria-label="Web page to scan">
                <input v-model="ideaSeed" type="text" class="form-control" placeholder="Enter products or services to advertise" aria-label="Products or services">
                <div><button type="button" class="btn portal-btn-ghost btn-sm" :disabled="ideasBusy" @click="getIdeas">
                    <i class="fas fa-wand-magic-sparkles me-1"></i>Get keyword suggestions</button></div>
                <div class="am-b-ideas" aria-live="polite">
                    <span v-if="ideasNote" class="text-muted small">{{ ideasNote }}</span>
                    <button v-for="k in ideas" :key="k.text" type="button" class="am-b-idea" @click="addIdea(k)">
                        + {{ k.text }}<template v-if="k.searches"> · {{ Number(k.searches).toLocaleString() }}/mo</template>
                    </button>
                </div>
            </div>
            <label class="form-label" for="g-kwt">Enter keywords</label>
            <p class="am-b-help">Keywords are words or phrases that are used to match your ads with the terms people are searching for.</p>
            <textarea id="g-kwt" v-model="f.keywords" rows="7" class="form-control" required :class="{ 'is-invalid': ctx.err('keywords') }"
                      placeholder="Enter or paste keywords. You can separate each keyword by commas or enter one per line."></textarea>
            <div v-if="ctx.err('keywords')" class="invalid-feedback">{{ ctx.err('keywords') }}</div>
            <label class="form-label" for="g-m">Match type</label>
            <select id="g-m" v-model="f.match" class="form-select am-b-w260">
                <option v-for="(t, k) in MATCH" :key="k" :value="k">{{ t }}</option>
            </select>
        </section>

        <section id="g-adsx" class="portal-card am-bsec">
            <h3>Ads</h3>
            <div class="am-b-strength" :data-level="strength.label.toLowerCase()">
                <span class="am-b-strength__ring" aria-hidden="true"></span>
                <div><strong>Ad strength</strong><div class="am-b-strength__label">{{ strength.label }}</div></div>
                <ul class="am-b-strength__tips">
                    <li v-for="[ok, t] in strength.tips" :key="t" :class="{ 'is-ok': ok }"><i :class="ok ? 'fas fa-check' : 'far fa-circle'"></i> {{ t }}</li>
                </ul>
            </div>

            <div class="am-b-ad">
                <div class="d-grid gap-3 min-w-0">
                    <div class="am-b-box">
                        <strong>Display path</strong>
                        <div class="am-b-path">
                            <span class="text-muted small">{{ host }}</span>/
                            <CountField v-model.trim="f.path1" :max="15" class="am-b-w150" aria-label="Path 1" pattern="[^\s\/]*" :invalid="!!ctx.err('path1')" />/
                            <CountField v-model.trim="f.path2" :max="15" class="am-b-w150" aria-label="Path 2" pattern="[^\s\/]*" :invalid="!!ctx.err('path2')" />
                        </div>
                        <div v-if="ctx.err('path1', 'path2')" class="invalid-feedback d-block">{{ ctx.err('path1', 'path2') }}</div>
                    </div>
                    <div class="am-b-box">
                        <strong>Calls</strong>
                        <p class="am-b-help">{{ callsOn && f.call_phone ? `Calls: ${f.call_phone} (from Ways to reach your goal)` : 'Adding a phone number: tick "Phone calls" under Ways to reach your goal.' }}</p>
                    </div>
                    <div class="am-b-box">
                        <strong>Headlines <span class="text-muted fw-normal">{{ hs.length }}/15</span></strong>
                        <template v-for="(h, i) in f.headlines" :key="`h${i}`">
                            <CountField v-if="i < f.headlinesShown" v-model="f.headlines[i]" :max="30" placeholder="Headline" :aria-label="`Headline ${i + 1}`" :required="i < 3" />
                        </template>
                        <div v-if="ctx.err('headlines')" class="invalid-feedback d-block">{{ ctx.err('headlines') }}</div>
                        <button v-if="f.headlinesShown < 15" type="button" class="btn btn-link btn-sm p-0 am-b-link" @click="f.headlinesShown++">+ Headline</button>
                    </div>
                    <div class="am-b-box">
                        <strong>Descriptions <span class="text-muted fw-normal">{{ ds.length }}/4</span></strong>
                        <template v-for="(d, i) in f.descriptions" :key="`d${i}`">
                            <CountField v-if="i < f.descriptionsShown" v-model="f.descriptions[i]" :max="90" :rows="2" placeholder="Description" :aria-label="`Description ${i + 1}`" :required="i < 2" />
                        </template>
                        <div v-if="ctx.err('descriptions')" class="invalid-feedback d-block">{{ ctx.err('descriptions') }}</div>
                        <button v-if="f.descriptionsShown < 4" type="button" class="btn btn-link btn-sm p-0 am-b-link" @click="f.descriptionsShown++">+ Description</button>
                    </div>
                    <div class="am-b-box">
                        <strong>Images</strong>
                        <p class="am-b-help">Landscape 1.91:1 (at least 600×314) or square 1:1 (at least 300×300), JPG or PNG, up to 5. No logo or text overlays, GIFs or blurry images.</p>
                        <input type="file" class="form-control" accept="image/png,image/jpeg" multiple aria-label="Images" :class="{ 'is-invalid': ctx.err('images') }" @change="pickImages">
                        <div v-if="ctx.err('images')" class="invalid-feedback">{{ ctx.err('images') }}</div>
                        <div v-if="imageUrls.length" class="am-b-thumbs"><img v-for="(u, i) in imageUrls" :key="i" :src="u" alt=""></div>
                        <p v-if="ctx.isDraft" class="am-b-help">Images are not kept in drafts: choose them again before publishing.</p>
                    </div>
                    <div class="am-b-box">
                        <strong>Business name</strong>
                        <p class="am-b-help">This name should match your URL or your verified advertiser name.</p>
                        <CountField v-model="f.business_name" :max="25" aria-label="Business name" :invalid="!!ctx.err('business_name')" />
                    </div>
                    <div class="am-b-box">
                        <strong>Business logo</strong>
                        <p class="am-b-help">Square 1:1, at least 128×128.</p>
                        <input type="file" class="form-control" accept="image/png,image/jpeg" aria-label="Business logo" :class="{ 'is-invalid': ctx.err('business_logo') }" @change="pickLogo">
                        <div v-if="ctx.err('business_logo')" class="invalid-feedback">{{ ctx.err('business_logo') }}</div>
                        <div v-if="logoUrl" class="am-b-thumbs"><img :src="logoUrl" alt=""></div>
                    </div>
                    <div class="am-b-box">
                        <strong>Sitelinks</strong>
                        <p class="am-b-help">Add links to your ads to take people to specific pages on your website.</p>
                        <details v-for="(sl, i) in f.sitelinks" :key="i" class="am-b-sl" :open="!!sl.text">
                            <summary>Sitelink {{ i + 1 }}</summary>
                            <div class="d-grid gap-2 mt-2">
                                <CountField v-model="sl.text" :max="25" placeholder="Sitelink text" :aria-label="`Sitelink ${i + 1} text`" />
                                <input v-model.trim="sl.url" type="url" maxlength="1000" class="form-control" placeholder="Final URL" :aria-label="`Sitelink ${i + 1} final URL`">
                                <CountField v-model="sl.d1" :max="35" placeholder="Description line 1 (recommended)" :aria-label="`Sitelink ${i + 1} description line 1`" />
                                <CountField v-model="sl.d2" :max="35" placeholder="Description line 2 (recommended)" :aria-label="`Sitelink ${i + 1} description line 2`" />
                            </div>
                        </details>
                        <div v-if="ctx.err('sl_text', 'sl_url', 'sl_d1', 'sl_d2')" class="invalid-feedback d-block">{{ ctx.err('sl_text', 'sl_url', 'sl_d1', 'sl_d2') }}</div>
                    </div>
                    <details class="am-b-box">
                        <summary><strong>More asset types</strong> <span class="am-b-help">Callouts</span></summary>
                        <p class="am-b-help">Show more of what makes you different (up to 25 characters each).</p>
                        <div class="d-grid gap-2">
                            <CountField v-for="(c, i) in f.callouts" :key="i" v-model="f.callouts[i]" :max="25" placeholder="Callout text" :aria-label="`Callout ${i + 1}`" />
                        </div>
                        <div v-if="ctx.err('callouts')" class="invalid-feedback d-block">{{ ctx.err('callouts') }}</div>
                    </details>
                </div>

                <aside class="am-b-preview" aria-label="Ad preview">
                    <p class="am-b-help">Preview</p>
                    <div class="am-b-serp">
                        <small>Sponsored</small>
                        <div class="am-b-serp__site">{{ [host, ...paths].join(' › ') }}</div>
                        <a class="am-b-serp__title">{{ hs.length ? hs.slice(0, 3).join(' | ') : 'Headline 1 | Headline 2 | Headline 3' }}</a>
                        <p class="am-b-serp__text">{{ ds.length ? ds.slice(0, 2).join(' ') : 'Description 1. Description 2.' }}</p>
                        <div v-if="sitelinks.length" class="am-b-serp__links"><span v-for="t in sitelinks.slice(0, 4)" :key="t">{{ t }}</span></div>
                        <div v-if="callsOn && f.call_phone" class="am-b-serp__call"><i class="fas fa-phone me-1"></i>Call {{ f.call_phone }}</div>
                    </div>
                    <p class="am-b-help">Previews shown here are examples. Google shows different combinations of your headlines and descriptions.</p>
                </aside>
            </div>
        </section>
    </div>
</template>

<script setup>
/** Google builder, step 5 "Keywords and ads": final URL, ad group, keywords (with Google's keyword ideas), the responsive search ad with its assets, ad strength and a live preview. */
import { computed, onBeforeUnmount, ref } from 'vue';
import http, { errorMessage } from '../../../../api/http';
import CountField from './CountField.vue';
import { hostOf } from './builder';
import { MATCH } from './google';

const props = defineProps({ f: { type: Object, required: true }, ctx: { type: Object, required: true } });

const filled = (a) => a.map((x) => String(x || '').trim()).filter(Boolean);
const hs = computed(() => filled(props.f.headlines));
const ds = computed(() => filled(props.f.descriptions));
const sitelinks = computed(() => filled(props.f.sitelinks.map((s) => s.text)));
const host = computed(() => hostOf(props.f.website, 'www.example.com'));
const paths = computed(() => filled([props.f.path1, props.f.path2]));
const callsOn = computed(() => props.f.objective !== 'none' && props.f.goals.includes('calls'));

// ad strength, as Google rates it in spirit: enough unique headlines and descriptions, keywords in headlines, sitelinks
const strength = computed(() => {
    const kws = props.f.keywords.split(/[\n,]+/).map((s) => s.trim().toLowerCase()).filter(Boolean);
    const uniq = (a) => new Set(a.map((x) => x.toLowerCase())).size === a.length;
    const tips = [
        [hs.value.length >= 8, 'Add headlines (8 or more)'],
        [!!kws.length && hs.value.some((h) => kws.some((k) => h.toLowerCase().includes(k))), 'Include popular keywords in headlines'],
        [!!hs.value.length && uniq(hs.value), 'Make headlines unique'],
        [ds.value.length >= 3 && uniq(ds.value), 'Make descriptions unique (3 or more)'],
        [sitelinks.value.length >= 4, 'Add more sitelinks (4)'],
    ];
    const score = tips.filter((t) => t[0]).length;
    return { tips, label: hs.value.length < 3 || ds.value.length < 2 ? 'Incomplete' : ['Poor', 'Poor', 'Average', 'Good', 'Good', 'Excellent'][score] };
});

// keyword ideas (GET accounts/{id}/keyword-ideas?url=&seed=)
const ideaUrl = ref('');
const ideaSeed = ref('');
const ideas = ref([]);
const ideasNote = ref('');
const ideasBusy = ref(false);
async function getIdeas() {
    ideasBusy.value = true;
    ideas.value = [];
    ideasNote.value = 'Looking for keywords…';
    try {
        const res = await http.get(`/ad-manager/accounts/${props.ctx.accountId}/keyword-ideas`, { params: { url: ideaUrl.value, seed: ideaSeed.value.trim() } });
        ideas.value = Array.isArray(res.data) ? res.data : [];
        ideasNote.value = ideas.value.length ? '' : 'No suggestions for that.';
    } catch (e) {
        ideasNote.value = e.response?.data?.error || errorMessage(e, 'No suggestions right now.');
    } finally {
        ideasBusy.value = false;
    }
}
function addIdea(k) {
    const t = props.f.keywords.trim();
    props.f.keywords = (t ? `${t}\n` : '') + k.text;
    ideas.value = ideas.value.filter((x) => x !== k);
}

// images and logo: kept as files, shown as thumbnails
const imageUrls = ref([]);
const logoUrl = ref('');
const revoke = (urls) => urls.forEach((u) => u && URL.revokeObjectURL(u));
function pickImages(e) {
    revoke(imageUrls.value);
    props.f.images = [...e.target.files].slice(0, 5);
    imageUrls.value = props.f.images.map((file) => URL.createObjectURL(file));
}
function pickLogo(e) {
    revoke([logoUrl.value]);
    props.f.business_logo = e.target.files[0] || null;
    logoUrl.value = props.f.business_logo ? URL.createObjectURL(props.f.business_logo) : '';
}
onBeforeUnmount(() => revoke([...imageUrls.value, logoUrl.value]));
</script>
