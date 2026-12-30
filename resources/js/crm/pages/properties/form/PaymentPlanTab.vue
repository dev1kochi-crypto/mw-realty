<template>
    <div class="property-tab-pane-head">
        <div class="property-tab-pane-title">Payment Plan</div>
        <div class="property-tab-pane-hint">How a buyer pays for this property — shown on the property page (Payment Plan tab and AI Overview).</div>
    </div>

    <div v-if="f.isRent.value" class="alert alert-light border mb-0">Payment plans are for sale listings. This listing is for rent.</div>

    <template v-else>
        <label class="property-check-card mb-3">
            <input v-model="pp.enabled" type="checkbox" class="form-check-input">
            <span><strong>This property has a payment plan</strong><small>Off it, the property page explains the usual mortgage route instead (CMS › Calculators › Mortgage).</small></span>
        </label>

        <template v-if="pp.enabled">
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Plan type</label>
                    <div class="btn-group w-100" role="group">
                        <button type="button" class="btn" :class="pp.type === 'installments' ? 'btn-primary' : 'btn-outline-primary'" @click="pp.type = 'installments'"><i class="fas fa-calendar-days me-1"></i> Instalment plan</button>
                        <button type="button" class="btn" :class="pp.type === 'milestones' ? 'btn-primary' : 'btn-outline-primary'" @click="pp.type = 'milestones'"><i class="fas fa-flag-checkered me-1"></i> Milestone plan</button>
                    </div>
                    <div class="form-text">{{ pp.type === 'installments' ? 'Initial payment, then equal monthly / quarterly / yearly payments (with or without interest).' : 'Steps such as 20% on booking, 80% on handover.' }}</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Handover date</label>
                    <input v-model="form.handover_date" type="text" class="form-control" maxlength="40" placeholder="e.g. Q4 2027">
                    <div class="form-text">Off-plan only.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">First payment</label>
                    <input v-model="pp.start" type="text" class="form-control" maxlength="60" placeholder="e.g. Jan 2027">
                </div>
            </div>

            <!-- Instalment plan -->
            <div v-if="pp.type === 'installments'" class="row g-3">
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Initial payment</label>
                    <div class="input-group"><input v-model="pp.down_percent" type="number" min="0" max="100" step="0.01" class="form-control"><span class="input-group-text">%</span></div>
                    <div class="form-text">Paid at booking / signing.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Interest rate</label>
                    <div class="input-group"><input v-model="pp.interest_rate" type="number" min="0" max="30" step="0.01" class="form-control"><span class="input-group-text">% / year</span></div>
                    <div class="form-text">0 for an interest-free developer plan.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Payment cycle</label>
                    <select v-model="pp.frequency" class="form-select">
                        <option value="monthly">Monthly</option>
                        <option value="quarterly">Quarterly</option>
                        <option value="half_yearly">Every 6 months</option>
                        <option value="yearly">Yearly</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Duration</label>
                    <div class="input-group"><input v-model="pp.years" type="number" min="0.25" max="30" step="0.25" class="form-control"><span class="input-group-text">years</span></div>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Final payment</label>
                    <div class="input-group"><input v-model="pp.handover_percent" type="number" min="0" max="100" step="0.01" class="form-control"><span class="input-group-text">%</span></div>
                    <div class="form-text">Optional lump sum at handover / the end.</div>
                </div>

                <!-- Live preview for this listing's price. -->
                <div class="col-md-9">
                    <div v-if="preview" class="pp-preview">
                        <div><span>Initial payment</span><strong>{{ money(preview.initial) }}</strong></div>
                        <div><span>{{ preview.payments }} × {{ freqLabel }}</span><strong>{{ money(preview.payment) }}</strong></div>
                        <div v-if="preview.final"><span>Final payment</span><strong>{{ money(preview.final) }}</strong></div>
                        <div><span>Total interest</span><strong>{{ money(preview.interest) }}</strong></div>
                        <div class="is-total"><span>Total payable</span><strong>{{ money(preview.total) }}</strong></div>
                    </div>
                    <div v-else class="form-text mt-4">{{ previewHint }}</div>
                </div>
            </div>

            <!-- Milestone plan -->
            <template v-else>
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <span class="form-text me-1">Quick start:</span>
                    <button v-for="preset in presets" :key="preset.name" type="button" class="btn btn-sm portal-btn-ghost" @click="usePreset(preset)">{{ preset.name }}</button>
                </div>
                <div v-for="(row, i) in pp.steps" :key="row.key" class="row g-2 align-items-center mb-2">
                    <div class="col-md-4"><input v-model="row.label" type="text" class="form-control" maxlength="120" placeholder="Step, e.g. On booking"></div>
                    <div class="col-md-2">
                        <div class="input-group"><input v-model="row.percent" type="number" min="0" max="100" step="0.01" class="form-control" placeholder="20"><span class="input-group-text">%</span></div>
                    </div>
                    <div class="col-md-3"><input v-model="row.due" type="text" class="form-control" maxlength="120" placeholder="When, e.g. Within 30 days"></div>
                    <div class="col-md-2 text-muted small">{{ price ? money(stepAmounts[i]) : '' }}</div>
                    <div class="col-md-1 text-end">
                        <button type="button" class="btn btn-sm btn-outline-danger" title="Remove step" @click="pp.steps.splice(i, 1)"><i class="fas fa-trash"></i></button>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-3">
                    <button type="button" class="btn btn-sm portal-btn-ghost" @click="addStep()"><i class="fas fa-plus me-1"></i> Add step</button>
                    <span v-if="stepProblem" class="small text-danger">{{ stepProblem }}</span>
                    <span v-else-if="pp.steps.length" class="small" :class="stepTotal === 100 ? 'text-success' : 'text-danger'">
                        Total: {{ stepTotal }}%<template v-if="stepTotal !== 100"> — the steps should add up to 100%</template>
                    </span>
                </div>
            </template>

            <div class="mt-3">
                <label class="form-label fw-semibold">About this plan</label>
                <textarea v-model="pp.notes" class="form-control" rows="3" maxlength="1000" placeholder="e.g. Post-handover plan direct from the developer, 4% DLD fee waived for bookings this month."></textarea>
                <div class="form-text">Shown on the property page under the plan; the AI Overview may mention it. Keep it factual.</div>
            </div>
        </template>
    </template>
</template>

<script setup>
/** Property form › Payment Plan: instalment plan (initial %, interest, cycle, years, final %) or milestones. */
import { computed, inject } from 'vue';

const f = inject('listingForm');
const form = f.form;
const pp = f.state.paymentPlan;

const price = computed(() => Number(form.price) || 0);
const money = (v) => `${form.currency || 'AED'} ${Math.round(v).toLocaleString('en-US')}`;
const PER_YEAR = { monthly: 12, quarterly: 4, half_yearly: 2, yearly: 1 };
const freqLabel = computed(() => ({ monthly: 'monthly', quarterly: 'quarterly', half_yearly: '6-monthly', yearly: 'yearly' }[pp.frequency]));

// Same maths as App\Support\PaymentPlan::schedule.
const preview = computed(() => {
    const down = Number(pp.down_percent);
    const fin = Number(pp.handover_percent) || 0;
    const years = Number(pp.years);
    if (!price.value || !(years > 0) || Number.isNaN(down) || down + fin > 100) return null;
    const perYear = PER_YEAR[pp.frequency];
    const n = Math.max(1, Math.round(years * perYear));
    const initial = price.value * down / 100;
    const final = price.value * fin / 100;
    const financed = Math.max(0, price.value - initial - final);
    const r = (Number(pp.interest_rate) || 0) / 100 / perYear;
    const payment = r > 0 ? financed * r / (1 - (1 + r) ** -n) : financed / n;
    const interest = Math.round(payment * n - financed);
    const initialAed = Math.round(initial);
    // Like the server: booking + instalments + final = the price, in whole AED.
    const finalAed = Math.round(price.value) - (financed > 0 ? Math.round(price.value - final) : initialAed);
    return { initial: initialAed, final: finalAed, payments: n, payment, interest, total: Math.round(price.value) + interest };
});
const previewHint = computed(() => {
    if (!price.value) return 'Enter the property price (Property Details) to see the amounts.';
    if (Number(pp.down_percent) + (Number(pp.handover_percent) || 0) > 100) return 'Initial + final payment can not be more than 100%.';
    return 'Enter the initial payment and duration to see the amounts.';
});

// Milestones
let stepKey = 0;
const addStep = (label = '', percent = '', due = '') => pp.steps.push({ key: `new${stepKey++}`, label, percent, due });
// Same rounding as App\Support\PaymentPlan (PERCENT_DECIMALS), so the total shown is the one the server checks.
const roundPercent = (v) => Math.round(v * 1e6) / 1e6;
const stepTotal = computed(() => roundPercent(pp.steps.reduce((sum, row) => sum + roundPercent(Number(row.percent) || 0), 0)));
// A percentage the server refuses, whatever the total is.
const stepProblem = computed(() => {
    const percents = pp.steps.map((row) => Number(row.percent) || 0);
    if (percents.some((v) => v < 0 || v > 100)) return 'Each percentage must be between 0 and 100';
    return percents.some((v) => roundPercent(v) !== v) ? 'Use up to 6 decimals in each percentage' : '';
});
// Each amount is rounded from the running total, so the steps add up to the price.
const stepAmounts = computed(() => {
    let due = 0;
    let before = 0;
    return pp.steps.map((row) => {
        due = roundPercent(due + (Number(row.percent) || 0));
        const now = Math.round(price.value * due / 100);
        const amount = now - before;
        before = now;
        return amount;
    });
});
const presets = [
    { name: '20 / 80', steps: [['On booking', 20, 'At signing'], ['On handover', 80, 'At completion']] },
    { name: '60 / 40', steps: [['On booking', 10, 'At signing'], ['During construction', 50, 'In instalments until completion'], ['On handover', 40, 'At completion']] },
    { name: '50 / 50', steps: [['On booking', 20, 'At signing'], ['During construction', 30, 'In instalments until completion'], ['On handover', 50, 'At completion']] },
    { name: 'Post-handover', steps: [['On booking', 10, 'At signing'], ['During construction', 30, 'Until completion'], ['On handover', 20, 'At completion'], ['After handover', 40, 'Over 3 years after completion']] },
];
function usePreset(preset) {
    pp.steps.splice(0);
    preset.steps.forEach(([label, percent, due]) => addStep(label, percent, due));
}
</script>

<style scoped>
.pp-preview { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 28px; }
.pp-preview > div { display: flex; flex-direction: column; padding: 10px 14px; border: 1px solid #e3e8f2; border-radius: 10px; background: #f7f9fd; min-width: 130px; }
.pp-preview span { font-size: 12px; color: #6b7385; }
.pp-preview strong { font-size: 15px; color: #1d2433; }
.pp-preview .is-total { background: #eef4ff; border-color: #c9d8f5; }
</style>
