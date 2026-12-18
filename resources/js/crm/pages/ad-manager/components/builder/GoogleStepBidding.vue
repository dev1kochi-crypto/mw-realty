<template>
    <div>
        <h2 class="am-b-title">Bidding</h2>
        <section id="g-bid" class="portal-card am-bsec">
            <h3>Bidding</h3>
            <div class="am-f">
                <label class="form-label" for="g-focus">What do you want to focus on?</label>
                <select id="g-focus" v-model="f.bid_focus" class="form-select am-b-w340" :class="{ 'is-invalid': ctx.err('bid_focus') }">
                    <option v-for="(t, k) in FOCUS" :key="k" :value="k">{{ t }}</option>
                </select>
                <div v-if="ctx.err('bid_focus')" class="invalid-feedback">{{ ctx.err('bid_focus') }}</div>
                <p class="am-b-help">{{ FOCUS_HELP[f.bid_focus] }}</p>
            </div>

            <div v-if="f.bid_focus === 'conversions'" class="am-f">
                <label class="form-label" for="g-cpa">Set a target cost per action <span class="text-muted">(optional{{ ctx.cur ? `, ${ctx.cur}` : '' }})</span></label>
                <input id="g-cpa" v-model="f.target_cpa" type="number" min="0.01" step="0.01" class="form-control am-b-w200" :class="{ 'is-invalid': ctx.err('target_cpa') }">
                <div v-if="ctx.err('target_cpa')" class="invalid-feedback">{{ ctx.err('target_cpa') }}</div>
            </div>
            <div v-if="f.bid_focus === 'conversion_value'" class="am-f">
                <label class="form-label" for="g-roas">Set a target return on ad spend <span class="text-muted">(optional, %)</span></label>
                <input id="g-roas" v-model="f.target_roas" type="number" min="1" step="1" placeholder="e.g. 400" class="form-control am-b-w200" :class="{ 'is-invalid': ctx.err('target_roas') }">
                <div v-if="ctx.err('target_roas')" class="invalid-feedback">{{ ctx.err('target_roas') }}</div>
            </div>
            <template v-if="f.bid_focus === 'impression_share'">
                <div class="am-f">
                    <label class="form-label" for="g-isl">Where do you want your ads to appear?</label>
                    <select id="g-isl" v-model="f.is_location" class="form-select am-b-w340" required :class="{ 'is-invalid': ctx.err('is_location') }">
                        <option v-for="(t, k) in IS_LOCATIONS" :key="k" :value="k">{{ t }}</option>
                    </select>
                    <div v-if="ctx.err('is_location')" class="invalid-feedback">{{ ctx.err('is_location') }}</div>
                </div>
                <div class="am-f">
                    <label class="form-label" for="g-isp">Percent (%) impression share to target</label>
                    <input id="g-isp" v-model="f.is_percent" type="number" min="1" max="100" required class="form-control am-b-w200" :class="{ 'is-invalid': ctx.err('is_percent') }">
                    <div v-if="ctx.err('is_percent')" class="invalid-feedback">{{ ctx.err('is_percent') }}</div>
                </div>
            </template>
            <div v-if="['clicks', 'impression_share'].includes(f.bid_focus)" class="am-f">
                <label class="form-label" for="g-cpc">Maximum cost per click bid limit <span class="text-muted">(optional{{ ctx.cur ? `, ${ctx.cur}` : '' }})</span></label>
                <input id="g-cpc" v-model="f.max_cpc" type="number" min="0.01" step="0.01" class="form-control am-b-w200" :class="{ 'is-invalid': ctx.err('max_cpc') }">
                <div v-if="ctx.err('max_cpc')" class="invalid-feedback">{{ ctx.err('max_cpc') }}</div>
            </div>
            <p class="am-b-help">Alternative bid strategies like portfolios are available in settings after you create your campaign.</p>
        </section>

        <section id="g-acq" class="portal-card am-bsec">
            <h3>Customer acquisition</h3>
            <div class="am-b-side">
                <label class="am-b-row">
                    <input v-model="f.new_customers" class="form-check-input" type="checkbox">
                    <span><strong>Optimise for new customers</strong><small>Bid higher for people who haven't bought from you before</small></span>
                </label>
                <p class="am-b-help">By default, your campaign bids equally for new and existing customers. Google needs your customer lists or conversion data to tell them apart.</p>
            </div>
        </section>

        <section id="g-ret" class="portal-card am-bsec">
            <h3>Customer retention</h3>
            <label class="am-b-row is-off">
                <input class="form-check-input" type="checkbox" disabled>
                <span><strong>Adjust your bidding to help you re-engage existing, high-value and lapsed customers</strong><small>Needs lapsed-customer lists in Google Ads; turn it on there after publishing</small></span>
            </label>
        </section>
    </div>
</template>

<script setup>
/** Google builder, step 2 "Bidding": focus with its optional target, customer acquisition and retention. */
import { FOCUS, FOCUS_HELP, IS_LOCATIONS } from './google';

defineProps({ f: { type: Object, required: true }, ctx: { type: Object, required: true } });
</script>
