<template>
    <div class="mw-pp">
        <div class="mw-pp__head">
            <div>
                <h3 class="mw-property__section-title mw-pp__title">{{ t('property_details.pp.title', 'Payment Plan') }}</h3>
                <p class="mw-pp__lead">{{ explainer }}</p>
            </div>
            <span class="mw-pp__badge">{{ plan.label }}</span>
        </div>

        <!-- Instalment plan -->
        <template v-if="plan.type === 'installments'">
            <div class="mw-pp__cards">
                <div class="mw-pp__card is-first">
                    <span class="mw-pp__step">1</span>
                    <span class="mw-pp__label">{{ t('property_details.pp.initial', 'Initial payment') }}</span>
                    <strong>{{ money(plan.initial) }}</strong>
                    <small>{{ plan.down_percent }}% {{ t('property_details.pp.of_price', 'of the price') }}<template v-if="plan.start"> · {{ plan.start }}</template></small>
                </div>
                <div class="mw-pp__card is-main">
                    <span class="mw-pp__step">2</span>
                    <span class="mw-pp__label">{{ cycleLabel }}</span>
                    <strong>{{ money(plan.payment) }}</strong>
                    <small>{{ plan.payments }} {{ t('property_details.pp.payments', 'payments') }} · {{ plan.years }} {{ t('property_details.pp.years', 'years') }} · {{ plan.interest_rate > 0 ? `${plan.interest_rate}% ${t('property_details.pp.interest_year', 'interest a year')}` : t('property_details.pp.no_interest', '0% interest') }}</small>
                </div>
                <div v-if="plan.final" class="mw-pp__card">
                    <span class="mw-pp__step">3</span>
                    <span class="mw-pp__label">{{ t('property_details.pp.final', 'Final payment') }}</span>
                    <strong>{{ money(plan.final) }}</strong>
                    <small>{{ plan.handover_percent }}%<template v-if="plan.handover"> · {{ t('property_details.pp.handover', 'handover') }} {{ plan.handover }}</template></small>
                </div>
                <div class="mw-pp__card is-total">
                    <span class="mw-pp__label">{{ t('property_details.pp.total', 'Total payable') }}</span>
                    <strong>{{ money(plan.total) }}</strong>
                    <small v-if="plan.total_interest > 0">{{ t('property_details.pp.incl_interest', 'incl. interest') }} {{ money(plan.total_interest) }}</small>
                    <small v-else>{{ t('property_details.pp.interest_free', 'Interest-free — you pay the price only') }}</small>
                </div>
            </div>

            <!-- Where the money goes. -->
            <div class="mw-pp__split" aria-hidden="true">
                <span v-for="part in split" :key="part.key" :style="{ width: `${part.pct}%`, background: part.color }"></span>
            </div>
            <ul class="mw-pp__legend">
                <li v-for="part in split" :key="part.key"><i :style="{ background: part.color }"></i>{{ part.label }} <b>{{ money(part.amount) }}</b></li>
            </ul>

            <!-- Year by year. -->
            <h4 class="mw-property__subtitle">{{ t('property_details.pp.schedule', 'Year-by-year schedule') }}</h4>
            <div class="mw-pp__table-wrap">
                <table class="mw-pp__table">
                    <thead>
                        <tr>
                            <th>{{ t('property_details.pp.year', 'Year') }}</th>
                            <th>{{ t('property_details.pp.paid', 'You pay') }}</th>
                            <th v-if="plan.total_interest > 0">{{ t('property_details.pp.of_interest', 'of which interest') }}</th>
                            <th>{{ t('property_details.pp.left', 'Left to pay') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>{{ t('property_details.pp.today', 'At booking') }}</td>
                            <td>{{ money(plan.initial) }}</td>
                            <td v-if="plan.total_interest > 0">—</td>
                            <td>{{ money(plan.financed + plan.final) }}</td>
                        </tr>
                        <tr v-for="row in plan.schedule" :key="row.year">
                            <td>{{ t('property_details.pp.year', 'Year') }} {{ row.year }}</td>
                            <td>
                                {{ money(row.paid) }}
                                <span class="mw-pp__mini"><i :style="{ width: `${Math.min(100, row.paid / maxPaid * 100)}%` }"></i></span>
                            </td>
                            <td v-if="plan.total_interest > 0">{{ money(row.interest) }}</td>
                            <td>{{ money(row.balance + plan.final) }}</td>
                        </tr>
                        <tr v-if="plan.final">
                            <td>{{ t('property_details.pp.final', 'Final payment') }}</td>
                            <td>{{ money(plan.final) }}</td>
                            <td v-if="plan.total_interest > 0">—</td>
                            <td>{{ money(0) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>

        <!-- Milestone plan -->
        <template v-else>
            <div class="mw-pp__split" aria-hidden="true">
                <span v-for="(step, i) in plan.steps" :key="i" :style="{ width: `${step.percent}%`, background: colors[i % colors.length] }"></span>
            </div>
            <ol class="mw-pp__timeline">
                <li v-for="(step, i) in plan.steps" :key="i">
                    <span class="mw-pp__node" :style="{ background: colors[i % colors.length] }">{{ shortPercent(step.percent, 1) }}%</span>
                    <div class="mw-pp__node-body">
                        <strong>{{ step.label }}</strong>
                        <small v-if="step.due">{{ step.due }}</small>
                    </div>
                    <b class="mw-pp__node-amt">{{ money(step.amount) }}</b>
                </li>
            </ol>
            <p v-if="plan.handover" class="mw-pp__note">{{ t('property_details.pp.expected_handover', 'Expected handover') }}: <strong>{{ plan.handover }}</strong></p>
        </template>

        <p v-if="plan.notes" class="mw-pp__about"><strong>{{ t('property_details.pp.about', 'About this plan') }}:</strong> {{ plan.notes }}</p>
        <p class="mw-pp__disclaimer">{{ t('property_details.pp.disclaimer', 'Plan details from the listing agent / developer. DLD and other purchase fees are extra. Confirm the final schedule before you book.') }}</p>
    </div>
</template>

<script setup>
/**
 * Property page › Payment Plan: the listing's plan from the CRM (App\Support\PaymentPlan::schedule,
 * page data `payment_plan`) — an instalment plan (initial payment, N payments a cycle with interest,
 * optional final payment, totals, year-by-year schedule) or milestones (steps with amounts).
 */
import { computed } from 'vue';
import { useStaticText } from '../../composables/useStaticText';

const props = defineProps({
    plan: { type: Object, required: true },
    money: { type: Function, required: true },
});
const { t } = useStaticText();
const colors = ['#c1263f', '#e0566c', '#244373', '#3d6bb3', '#1f9d55', '#f5a623'];

/** A step's percentage for display, shortened (33.333333 → 33.3) but never to a misleading 0 or 100. */
function shortPercent(value, decimals) {
    const unit = 10 ** decimals;
    const short = Math.round(value * unit) / unit;
    if (short === 0 && value > 0) return `<${1 / unit}`;
    return short === 100 && value < 100 ? 100 - 1 / unit : short;
}

const cycleLabel = computed(() => ({
    monthly: t('property_details.pp.monthly', 'Every month'),
    quarterly: t('property_details.pp.quarterly', 'Every 3 months'),
    half_yearly: t('property_details.pp.half_yearly', 'Every 6 months'),
    yearly: t('property_details.pp.yearly', 'Every year'),
}[props.plan.frequency] ?? props.plan.frequency));

// One plain sentence that explains the whole plan.
const explainer = computed(() => {
    const p = props.plan;
    if (p.type !== 'installments') {
        return t('property_details.pp.explain_steps', 'Pay in {n} steps as the project moves forward — {list}.')
            .replace('{n}', p.steps.length)
            .replace('{list}', p.steps.map((s) => `${shortPercent(s.percent, 2)}% ${s.label.toLowerCase()}`).join(', '));
    }
    let text = t('property_details.pp.explain', 'Pay {initial} ({pct}%) to book, then {payment} {cycle} for {years} years')
        .replace('{initial}', props.money(p.initial)).replace('{pct}', p.down_percent)
        .replace('{payment}', props.money(p.payment)).replace('{cycle}', cycleLabel.value.toLowerCase()).replace('{years}', p.years);
    if (p.final) text += t('property_details.pp.explain_final', ', and {final} at the end').replace('{final}', props.money(p.final));
    text += p.total_interest > 0
        ? t('property_details.pp.explain_total', ' — {total} in total, including {interest} interest.').replace('{total}', props.money(p.total)).replace('{interest}', props.money(p.total_interest))
        : t('property_details.pp.explain_free', ' — interest-free, {total} in total.').replace('{total}', props.money(p.total));
    return text;
});

const split = computed(() => {
    const p = props.plan;
    const parts = [
        { key: 'initial', label: t('property_details.pp.initial', 'Initial payment'), amount: p.initial, color: '#c1263f' },
        { key: 'instalments', label: t('property_details.pp.instalments', 'Instalments'), amount: p.financed, color: '#244373' },
        { key: 'interest', label: t('property_details.pp.interest', 'Interest'), amount: p.total_interest, color: '#f5a623' },
        { key: 'final', label: t('property_details.pp.final', 'Final payment'), amount: p.final, color: '#1f9d55' },
    ].filter((x) => x.amount > 0);
    const sum = parts.reduce((s, x) => s + x.amount, 0) || 1;
    return parts.map((x) => ({ ...x, pct: x.amount / sum * 100 }));
});
const maxPaid = computed(() => Math.max(1, ...(props.plan.schedule ?? []).map((r) => r.paid)));
</script>

<style>
.mw-pp__head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;margin-bottom:18px}
.mw-pp .mw-pp__title{margin-bottom:6px}
.mw-pp .mw-pp__lead{margin:0;max-width:720px;font-size:15px;line-height:1.6;color:#3a4256}
.mw-pp__badge{flex:none;padding:6px 14px;border-radius:999px;background:linear-gradient(135deg,#c1263f,#244373);color:#fff;font-size:13px;font-weight:800;white-space:nowrap}

.mw-pp__cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin-bottom:18px}
.mw-pp__card{position:relative;display:flex;flex-direction:column;gap:3px;padding:16px;border:1px solid #e6ebf3;border-radius:16px;background:#fff;box-shadow:0 6px 18px rgba(20,35,70,.05)}
.mw-pp__card.is-main{background:linear-gradient(160deg,#f4f7fd,#fff);border-color:#cfdcf3}
.mw-pp__card.is-total{background:linear-gradient(135deg,#244373,#16294a);border:0;color:#fff}
.mw-pp__step{position:absolute;top:12px;right:12px;display:grid;place-items:center;width:22px;height:22px;border-radius:50%;background:#fde8ec;color:#c1263f;font-size:12px;font-weight:800}
.mw-pp__label{font-size:12px;font-weight:700;letter-spacing:.03em;text-transform:uppercase;color:#6b7385}
.mw-pp__card strong{font-size:20px;font-weight:800;color:#131a2a}
.mw-pp__card small{font-size:12.5px;color:#6b7385}
.mw-pp__card.is-total .mw-pp__label,.mw-pp__card.is-total small{color:rgba(255,255,255,.75)}
.mw-pp__card.is-total strong{color:#fff}

.mw-pp__split{display:flex;height:12px;margin:4px 0 10px;overflow:hidden;border-radius:999px;background:#eef1f7}
.mw-pp__split span{height:100%;transform-origin:left;animation:mwPpGrow 1s cubic-bezier(.2,.8,.3,1) both}
.mw-pp__split span+span{border-left:2px solid #fff}
@keyframes mwPpGrow{from{transform:scaleX(0)}}
.mw-pp__legend{display:flex;flex-wrap:wrap;gap:8px 18px;margin:0 0 22px;padding:0;list-style:none;font-size:13px;color:#4a5266}
.mw-pp__legend i{display:inline-block;width:10px;height:10px;margin-right:6px;border-radius:3px;vertical-align:-1px}
.mw-pp__legend b{color:#131a2a}

.mw-pp__table-wrap{overflow-x:auto;border:1px solid #e6ebf3;border-radius:14px}
.mw-pp__table{width:100%;border-collapse:collapse;font-size:14px}
.mw-pp__table th{padding:10px 14px;background:#f6f8fc;font-size:12px;font-weight:700;letter-spacing:.03em;text-align:left;text-transform:uppercase;color:#6b7385}
.mw-pp__table td{padding:10px 14px;border-top:1px solid #eef1f7;color:#2c3446;white-space:nowrap}
.mw-pp__table td:first-child{font-weight:700;color:#244373}
.mw-pp__mini{display:block;width:120px;height:4px;margin-top:4px;border-radius:2px;background:#eef1f7}
.mw-pp__mini i{display:block;height:100%;border-radius:2px;background:#244373}

.mw-pp__timeline{position:relative;display:flex;flex-direction:column;gap:14px;margin:14px 0 0;padding:0;list-style:none}
.mw-pp__timeline::before{content:"";position:absolute;left:23px;top:24px;bottom:24px;width:2px;background:#e6ebf3}
.mw-pp__timeline li{position:relative;display:flex;align-items:center;gap:14px}
.mw-pp__node{z-index:1;display:grid;place-items:center;width:48px;height:48px;flex:none;border-radius:50%;color:#fff;font-size:13px;font-weight:800;box-shadow:0 0 0 4px #fff}
.mw-pp__node-body{flex:1;display:flex;flex-direction:column}
.mw-pp__node-body strong{font-size:15px;color:#131a2a}
.mw-pp__node-body small{font-size:13px;color:#6b7385}
.mw-pp__node-amt{font-size:15px;color:#131a2a;white-space:nowrap}

.mw-pp .mw-pp__note,.mw-pp .mw-pp__about{margin:16px 0 0;font-size:14px;line-height:1.6;color:#3a4256}
.mw-pp .mw-pp__about{padding:12px 14px;border-radius:12px;background:#f6f8fc}
.mw-pp .mw-pp__disclaimer{margin:12px 0 0;font-size:12px;color:#8a92a5}
@media (max-width:640px){.mw-pp__head{flex-direction:column}}
@media (prefers-reduced-motion:reduce){.mw-pp__split span{animation:none}}
</style>
