<template>
    <div class="mw-aio" :class="{ 'is-loading': loading }">
        <!-- Header: AI badge, title, source line. -->
        <div class="mw-aio__head">
            <span class="mw-aio__spark" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M12 2.5l2.1 5.7a3 3 0 0 0 1.8 1.8l5.6 2-5.6 2a3 3 0 0 0-1.8 1.8L12 21.5l-2.1-5.7a3 3 0 0 0-1.8-1.8l-5.6-2 5.6-2a3 3 0 0 0 1.8-1.8z" /></svg>
            </span>
            <div class="mw-aio__titles">
                <h3 class="mw-aio__title">{{ t('property_details.ai.title', 'AI Overview') }}</h3>
                <p class="mw-aio__by">{{ t('property_details.ai.by', 'Analysed by {name} from this listing, market data and Dubai buying rules').replace('{name}', botName) }}</p>
            </div>
            <span class="mw-aio__chip"><i aria-hidden="true"></i>{{ data?.source === 'ai' ? t('property_details.ai.live', 'AI insight') : t('property_details.ai.quick', 'Quick insight') }}</span>
        </div>

        <!-- Loading: Noor "thinking". -->
        <div v-if="loading" class="mw-aio__loading" role="status">
            <p class="mw-aio__thinking">{{ t('property_details.ai.thinking', '{name} is analysing this property').replace('{name}', botName) }}<span class="mw-aio__dots"><i></i><i></i><i></i></span></p>
            <span v-for="n in 4" :key="n" class="mw-aio__shimmer" :style="{ width: `${[92, 78, 85, 60][n - 1]}%` }"></span>
        </div>

        <p v-else-if="failed" class="mw-aio__fail">{{ t('property_details.ai.failed', 'The AI overview is not available right now. Please try again in a moment.') }}</p>

        <template v-else-if="data">
            <!-- Headline + summary. -->
            <div class="mw-aio__lead mw-aio__in" style="--d: 0">
                <p v-if="data.headline" class="mw-aio__headline">{{ data.headline }}</p>
                <p class="mw-aio__summary">{{ data.summary }}</p>
            </div>

            <!-- Key numbers. -->
            <div v-if="tiles.length" class="mw-aio__tiles">
                <div v-for="(tile, i) in tiles" :key="tile.key" class="mw-aio__tile mw-aio__in" :class="`is-${tile.tone}`" :style="{ '--d': i + 1 }">
                    <span class="mw-aio__tile-label">{{ tile.label }}</span>
                    <strong class="mw-aio__tile-value">{{ tile.value }}</strong>
                    <span v-if="tile.note" class="mw-aio__tile-note">{{ tile.note }}</span>
                </div>
            </div>

            <!-- Why buy. -->
            <div v-if="data.why_buy?.length" class="mw-aio__block mw-aio__in" style="--d: 3">
                <h4 class="mw-aio__h">{{ isRent ? t('property_details.ai.why_rent', 'Why rent this home') : t('property_details.ai.why_buy', 'Why buy this property') }}</h4>
                <ul class="mw-aio__why">
                    <li v-for="(reason, i) in data.why_buy" :key="i" :style="{ '--d': i + 4 }" class="mw-aio__in">
                        <span class="mw-aio__tick" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg></span>{{ reason }}
                    </li>
                </ul>
            </div>

            <!-- Investment + future outlook. -->
            <div v-if="data.investment || data.future" class="mw-aio__grid">
                <div v-if="data.investment" class="mw-aio__card mw-aio__in" style="--d: 6">
                    <h4 class="mw-aio__h"><span class="mw-aio__ic mw-aio__ic--invest" aria-hidden="true"></span>{{ t('property_details.ai.investment', 'Investment view') }}</h4>
                    <p>{{ data.investment }}</p>
                </div>
                <div v-if="data.future" class="mw-aio__card mw-aio__in" style="--d: 7">
                    <h4 class="mw-aio__h"><span class="mw-aio__ic mw-aio__ic--future" aria-hidden="true"></span>{{ t('property_details.ai.future', 'Future outlook') }}</h4>
                    <p>{{ data.future }}</p>
                </div>
            </div>

            <!-- How to pay: payment plan and / or mortgage route. -->
            <div v-if="plan || mortgage" class="mw-aio__block mw-aio__in" style="--d: 8">
                <h4 class="mw-aio__h">{{ t('property_details.ai.how_to_pay', 'How you can pay') }}</h4>
                <p v-if="data.payment" class="mw-aio__text">{{ data.payment }}</p>

                <div class="mw-aio__pay">
                    <div v-if="plan" class="mw-aio__plan">
                        <div class="mw-aio__plan-head">
                            <strong>{{ t('property_details.ai.payment_plan', 'Payment plan') }} <em>{{ plan.label }}</em></strong>
                            <span v-if="plan.source === 'default'" class="mw-aio__plan-note">{{ t('property_details.ai.typical_plan', 'Typical off-plan plan — the developer confirms the final one') }}</span>
                        </div>
                        <!-- Instalments: initial, payment per cycle, total. -->
                        <dl v-if="plan.type === 'installments'" class="mw-aio__inst">
                            <div><dt>{{ t('property_details.ai.initial', 'Initial payment') }} ({{ plan.down_percent }}%)</dt><dd>{{ money(plan.initial) }}</dd></div>
                            <div><dt>{{ plan.payments }} × {{ t(`property_details.ai.freq_${plan.frequency}`, plan.frequency.replace('_', '-')) }}</dt><dd>{{ money(plan.payment) }}</dd></div>
                            <div v-if="plan.final"><dt>{{ t('property_details.ai.final', 'Final payment') }} ({{ plan.handover_percent }}%)</dt><dd>{{ money(plan.final) }}</dd></div>
                            <div><dt>{{ t('property_details.ai.interest', 'Interest') }}</dt><dd>{{ plan.interest_rate > 0 ? `${plan.interest_rate}% / yr` : '0%' }}</dd></div>
                            <div class="is-total"><dt>{{ t('property_details.ai.total', 'Total payable') }}</dt><dd>{{ money(plan.total) }}</dd></div>
                        </dl>
                        <template v-else>
                            <!-- Bar split by step. -->
                            <div class="mw-aio__bar" aria-hidden="true">
                                <span v-for="(step, i) in plan.steps" :key="i" :style="{ width: `${step.percent}%`, '--c': stepColors[i % stepColors.length] }"></span>
                            </div>
                            <ol class="mw-aio__steps">
                                <li v-for="(step, i) in plan.steps" :key="i">
                                    <span class="mw-aio__dot" :style="{ '--c': stepColors[i % stepColors.length] }"></span>
                                    <span class="mw-aio__step-main"><strong>{{ step.percent }}%</strong> {{ step.label }}<small v-if="step.due">{{ step.due }}</small></span>
                                    <span class="mw-aio__step-amt">{{ money(step.amount) }}</span>
                                </li>
                            </ol>
                        </template>
                        <p v-if="numbers.handover" class="mw-aio__handover">{{ t('property_details.ai.handover', 'Expected handover') }}: <strong>{{ numbers.handover }}</strong></p>
                        <a v-if="hasPlanSection" href="#payment-plan" class="mw-aio__more" @click.prevent="goToPlan">{{ t('property_details.ai.full_schedule', 'See the full payment schedule') }} →</a>
                    </div>

                    <div v-if="mortgage" class="mw-aio__mortgage">
                        <strong class="mw-aio__mortgage-title">{{ t('property_details.ai.with_mortgage', 'With a mortgage') }}</strong>
                        <dl>
                            <div><dt>{{ t('property_details.ai.down_payment', 'Down payment') }} ({{ mortgage.down_pct }}%)</dt><dd>{{ money(mortgage.down_payment) }}</dd></div>
                            <div><dt>{{ t('property_details.ai.fees', 'Purchase fees (DLD, trustee, agency)') }}</dt><dd>{{ money(numbers.fees_total) }}</dd></div>
                            <div class="is-total"><dt>{{ t('property_details.ai.cash_needed', 'Cash needed upfront') }}</dt><dd>{{ money(mortgage.cash_needed) }}</dd></div>
                            <div><dt>{{ t('property_details.ai.monthly', 'Monthly payment') }} <small>({{ mortgage.years }} {{ t('property_details.ai.years', 'yrs') }}, {{ mortgage.rate_pct }}%)</small></dt><dd>{{ money(mortgage.monthly) }}</dd></div>
                        </dl>
                        <div class="mw-aio__buyers">
                            <span v-for="b in mortgage.by_buyer" :key="b.key">{{ buyerLabel(b.key) }} <strong>{{ b.down_pct }}%</strong></span>
                        </div>
                        <small class="mw-aio__min">{{ t('property_details.ai.min_down', 'Minimum down payment by buyer type (UAE Central Bank rules)') }}</small>
                    </div>
                </div>
            </div>

            <!-- Lifestyle: nearby places. -->
            <div v-if="data.lifestyle || nearbyTop.length" class="mw-aio__block mw-aio__in" style="--d: 9">
                <h4 class="mw-aio__h">{{ t('property_details.ai.nearby', 'Living here') }}</h4>
                <p v-if="data.lifestyle" class="mw-aio__text">{{ data.lifestyle }}</p>
                <div v-if="nearbyTop.length" class="mw-aio__places">
                    <span v-for="place in nearbyTop" :key="place.id" class="mw-aio__place"><em>{{ place.group }}</em>{{ place.name }}<b v-if="place.distance_km !== null">{{ place.distance_km }} km</b></span>
                </div>
            </div>

            <!-- Keep in mind. -->
            <div v-if="data.consider?.length" class="mw-aio__consider mw-aio__in" style="--d: 10">
                <h4 class="mw-aio__h">{{ t('property_details.ai.consider', 'Good to keep in mind') }}</h4>
                <ul><li v-for="(c, i) in data.consider" :key="i">{{ c }}</li></ul>
            </div>

            <p class="mw-aio__disclaimer">{{ t('property_details.ai.disclaimer', 'AI-generated from the listing, market data and current Dubai buying rules. Figures are estimates, not financial advice — confirm with the agent, developer or your bank.') }}</p>
        </template>
    </div>
</template>

<script setup>
/**
 * Property page › AI Overview (GET /api/properties/{slug}/ai-overview): why this home, investment
 * view, future outlook, how to pay (payment plan from the CRM listing form / admin default, mortgage
 * with the admin buying rules), nearby places and points to keep in mind. Every figure comes from the
 * server (PropertyAiOverview); the AI only writes the words. Re-asked when the language changes.
 */
import { computed, ref, watch } from 'vue';
import { useStaticText } from '../../composables/useStaticText';

const props = defineProps({
    slug: { type: String, required: true },
    lang: { type: String, default: 'en' },
    nearby: { type: Array, default: () => [] },
    // AED → display text in the visitor's currency (from the page).
    money: { type: Function, required: true },
    botName: { type: String, default: 'Noor' },
});

const { t } = useStaticText();
const data = ref(null);
const loading = ref(false);
const failed = ref(false);
let request = 0;

watch(() => [props.slug, props.lang], ([slug, lang]) => {
    const id = ++request;
    data.value = null;
    failed.value = false;
    if (!slug) return;
    loading.value = true;
    window.axios.get(`/api/properties/${slug}/ai-overview`, { params: { lang } })
        .then(({ data: body }) => { if (id === request) data.value = body; })
        .catch(() => { if (id === request) failed.value = true; })
        .finally(() => { if (id === request) loading.value = false; });
}, { immediate: true });

const numbers = computed(() => data.value?.numbers ?? {});
const isRent = computed(() => numbers.value.purpose === 'rent');
const plan = computed(() => numbers.value.payment_plan ?? null);
const mortgage = computed(() => numbers.value.mortgage ?? null);
const hasPlanSection = computed(() => !!plan.value && plan.value.source !== 'default');
function goToPlan() {
    document.querySelector('[data-property-tab="payment-plan"]')?.click();
}
const stepColors = ['#c1263f', '#e0566c', '#244373', '#3d6bb3', '#1f9d55', '#f5a623'];

const pct = (v) => `${v > 0 ? '+' : ''}${v}%`;
const tiles = computed(() => {
    const n = numbers.value;
    const m = n.market ?? {};
    const out = [];
    if (n.price_psf) out.push({ key: 'psf', label: t('property_details.ai.price_psf', 'Price per sq.ft'), value: props.money(n.price_psf), tone: 'neutral' });
    if (m.vs_market_pct !== undefined) {
        const v = m.vs_market_pct;
        out.push({
            key: 'market', label: t('property_details.ai.vs_market', 'vs similar homes'), value: Math.abs(v) < 3 ? t('property_details.ai.fair', 'Fair price') : pct(v),
            note: Math.abs(v) < 3 ? '' : (v < 0 ? t('property_details.ai.below', 'below market') : t('property_details.ai.above', 'above market')),
            tone: v <= -3 ? 'good' : (v >= 5 ? 'warn' : 'neutral'),
        });
    }
    if (m.gross_yield_pct) out.push({ key: 'yield', label: t('property_details.ai.yield', 'Rental yield'), value: `${m.gross_yield_pct}%`, note: m.net_yield_pct ? `${m.net_yield_pct}% ${t('property_details.ai.net', 'net')}` : '', tone: m.gross_yield_pct >= 6 ? 'good' : 'neutral' });
    if (m.growth_12m_pct !== undefined) out.push({ key: 'growth', label: t('property_details.ai.growth', 'Area prices, 12 months'), value: pct(m.growth_12m_pct), tone: m.growth_12m_pct > 0 ? 'good' : 'warn' });
    if (m.annual_rent) out.push({ key: 'rent', label: t('property_details.ai.rent', 'Estimated rent / year'), value: props.money(m.annual_rent), tone: 'neutral' });
    if (n.golden_visa?.eligible) out.push({ key: 'visa', label: t('property_details.ai.golden_visa', 'Golden Visa'), value: t('property_details.ai.eligible', 'Eligible'), note: t('property_details.ai.ten_years', '10-year UAE residency'), tone: 'good' });
    return out.slice(0, 6);
});

// The closest places, one or two per category.
const nearbyTop = computed(() => props.nearby.flatMap((g) => (g.places ?? []).slice(0, 2).map((p) => ({ ...p, group: g.label }))).slice(0, 8));

function buyerLabel(key) {
    return {
        resident: t('property_details.ai.resident', 'UAE resident'),
        national: t('property_details.ai.national', 'UAE national'),
        non_resident: t('property_details.ai.non_resident', 'Non-resident'),
    }[key] ?? key;
}
</script>

<style>
/* AI Overview: white card with a slowly turning brand-gradient border (red → navy → cyan). */
.mw-aio{--red:#c1263f;--navy:#244373;position:relative;padding:26px 26px 20px;border-radius:20px;background:#fff;isolation:isolate;font-family:"Plus Jakarta Sans",sans-serif;color:#1d2433}
.mw-aio::before{content:"";position:absolute;inset:0;z-index:-1;padding:2px;border-radius:inherit;background:conic-gradient(from var(--mw-aio-a,0deg),#f6c1cb,#c7d6f4,#bfe8fb,#ddd0f7,#f6c1cb);-webkit-mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);-webkit-mask-composite:xor;mask-composite:exclude;animation:mwAioTurn 6s linear infinite}
.mw-aio::after{content:"";position:absolute;inset:0;z-index:-2;border-radius:inherit;box-shadow:0 18px 50px rgba(36,67,115,.12),0 4px 14px rgba(193,38,63,.08)}
@property --mw-aio-a{syntax:"<angle>";initial-value:0deg;inherits:false}
@keyframes mwAioTurn{to{--mw-aio-a:360deg}}

.mw-aio__head{display:flex;align-items:center;gap:12px;margin-bottom:18px}
.mw-aio__spark{display:grid;place-items:center;width:44px;height:44px;flex:none;border-radius:14px;background:linear-gradient(135deg,var(--red),var(--navy));box-shadow:0 6px 16px rgba(193,38,63,.3)}
.mw-aio__spark svg{width:24px;height:24px;fill:#fff;animation:mwAioTwinkle 2.4s ease-in-out infinite}
@keyframes mwAioTwinkle{50%{transform:scale(1.15) rotate(12deg)}}
.mw-aio__titles{flex:1;min-width:0}
.mw-aio .mw-aio__title{margin:0;font-size:20px;font-weight:800;line-height:1.2;background:linear-gradient(90deg,var(--red),var(--navy));-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}
.mw-aio .mw-aio__by{margin:2px 0 0;font-size:12.5px;color:#6b7385}
.mw-aio__chip{display:inline-flex;align-items:center;gap:6px;padding:5px 11px;border-radius:999px;background:#f2f5fb;color:var(--navy);font-size:11.5px;font-weight:700;white-space:nowrap}
.mw-aio__chip i{width:7px;height:7px;border-radius:50%;background:linear-gradient(135deg,var(--red),#7fd3ff);animation:mwAioPulse 1.6s ease-in-out infinite}
@keyframes mwAioPulse{50%{transform:scale(1.4);opacity:.6}}

/* Loading */
.mw-aio__thinking{margin:0 0 14px;font-size:14px;font-weight:700;color:var(--navy)}
.mw-aio__dots{display:inline-flex;gap:3px;margin-left:6px}
.mw-aio__dots i{width:5px;height:5px;border-radius:50%;background:var(--red);animation:mwAioDot 1s ease-in-out infinite}
.mw-aio__dots i:nth-child(2){animation-delay:.15s}.mw-aio__dots i:nth-child(3){animation-delay:.3s}
@keyframes mwAioDot{0%,100%{opacity:.25;transform:translateY(0)}50%{opacity:1;transform:translateY(-3px)}}
.mw-aio__shimmer{display:block;height:12px;margin:10px 0;border-radius:6px;background:linear-gradient(90deg,#eef1f7 25%,#f8e9ec 50%,#eef1f7 75%);background-size:200% 100%;animation:mwAioShimmer 1.4s linear infinite}
@keyframes mwAioShimmer{to{background-position:-200% 0}}
.mw-aio__fail{margin:0;color:#6b7385;font-size:14px}

/* Reveal, one after another */
.mw-aio__in{animation:mwAioIn .55s cubic-bezier(.2,.8,.3,1) both;animation-delay:calc(var(--d,0) * 90ms)}
@keyframes mwAioIn{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:none}}

.mw-aio .mw-aio__headline{margin:0 0 6px;font-size:19px;font-weight:800;line-height:1.35;color:#131a2a}
.mw-aio .mw-aio__summary,.mw-aio .mw-aio__text,.mw-aio__card p{margin:0;font-size:14.5px;line-height:1.65;color:#3a4256}
.mw-aio__lead{margin-bottom:18px}

/* Tiles */
.mw-aio__tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin-bottom:20px}
.mw-aio__tile{display:flex;flex-direction:column;gap:2px;padding:12px 14px;border-radius:14px;background:#f6f8fc;border:1px solid #e8edf6}
.mw-aio__tile.is-good{background:#effaf3;border-color:#cdeedb}
.mw-aio__tile.is-warn{background:#fff6ec;border-color:#fbe0bd}
.mw-aio__tile-label{font-size:11.5px;font-weight:700;color:#6b7385;text-transform:uppercase;letter-spacing:.03em}
.mw-aio__tile-value{font-size:18px;font-weight:800;color:#131a2a}
.mw-aio__tile.is-good .mw-aio__tile-value{color:#16824a}
.mw-aio__tile.is-warn .mw-aio__tile-value{color:#c26a00}
.mw-aio__tile-note{font-size:12px;color:#6b7385}

.mw-aio__block{margin-bottom:20px}
.mw-aio .mw-aio__h{display:flex;align-items:center;gap:8px;margin:0 0 10px;font-size:15.5px;font-weight:800;color:var(--navy)}

/* Why buy */
.mw-aio__why{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:8px 18px;margin:0;padding:0;list-style:none}
.mw-aio__why li{display:flex;align-items:flex-start;gap:10px;font-size:14.5px;line-height:1.5;color:#2c3446}
.mw-aio__tick{display:grid;place-items:center;width:22px;height:22px;flex:none;margin-top:1px;border-radius:50%;background:linear-gradient(135deg,#34c97a,#138346)}
.mw-aio__tick svg{width:13px;height:13px;fill:none;stroke:#fff;stroke-width:3;stroke-linecap:round;stroke-linejoin:round}

/* Investment / future */
.mw-aio__grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-bottom:20px}
.mw-aio__card{padding:16px;border-radius:16px;background:linear-gradient(160deg,#f7f9fd,#fdf4f6)}
.mw-aio__ic{width:22px;height:22px;border-radius:7px;background:var(--navy) center/14px no-repeat}
.mw-aio__ic--invest{background-color:#1f9d55;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M3 17l6-6 4 4 8-8'/%3E%3Cpath d='M15 7h6v6'/%3E%3C/svg%3E")}
.mw-aio__ic--future{background-color:var(--red);background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Ccircle cx='12' cy='12' r='9'/%3E%3Cpath d='M12 7v5l3 2'/%3E%3C/svg%3E")}

/* Payment */
.mw-aio__pay{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px;margin-top:12px}
.mw-aio__plan,.mw-aio__mortgage{padding:16px;border-radius:16px;border:1px solid #e8edf6;background:#fff}
.mw-aio__plan-head{display:flex;flex-direction:column;gap:2px;margin-bottom:12px}
.mw-aio__plan-head strong{font-size:14.5px;color:#131a2a}
.mw-aio__plan-head em{margin-left:6px;padding:2px 8px;border-radius:999px;background:#fde8ec;color:var(--red);font-style:normal;font-size:12.5px}
.mw-aio__plan-note{font-size:12px;color:#8a6200}
.mw-aio__bar{display:flex;height:10px;margin-bottom:12px;overflow:hidden;border-radius:999px;background:#eef1f7}
.mw-aio__bar span{height:100%;background:var(--c);transform-origin:left;animation:mwAioGrow .9s cubic-bezier(.2,.8,.3,1) both .3s}
.mw-aio__bar span+span{border-left:2px solid #fff}
@keyframes mwAioGrow{from{transform:scaleX(0)}}
.mw-aio__steps{display:flex;flex-direction:column;gap:8px;margin:0;padding:0;list-style:none}
.mw-aio__steps li{display:flex;align-items:center;gap:10px;font-size:13.5px}
.mw-aio__dot{width:10px;height:10px;flex:none;border-radius:50%;background:var(--c)}
.mw-aio__step-main{flex:1;min-width:0;color:#2c3446}
.mw-aio__step-main small{display:block;font-size:12px;color:#8a92a5}
.mw-aio__step-amt{font-weight:800;color:#131a2a;white-space:nowrap}
.mw-aio__inst{margin:0}
.mw-aio__inst div{display:flex;justify-content:space-between;gap:10px;padding:7px 0;border-bottom:1px dashed #e8edf6;font-size:13.5px}
.mw-aio__inst dt{font-weight:600;color:#4a5266}
.mw-aio__inst dd{margin:0;font-weight:800;color:#131a2a;white-space:nowrap}
.mw-aio__inst div.is-total dd{color:var(--red)}
.mw-aio .mw-aio__more{display:inline-block;margin-top:10px;font-size:13px;font-weight:700;color:var(--navy);text-decoration:none}
.mw-aio .mw-aio__more:hover{color:var(--red)}
.mw-aio__handover{margin:12px 0 0;font-size:13px;color:#3a4256}
.mw-aio__mortgage-title{display:block;margin-bottom:8px;font-size:14.5px;color:#131a2a}
.mw-aio__mortgage dl{margin:0}
.mw-aio__mortgage dl div{display:flex;justify-content:space-between;gap:10px;padding:7px 0;border-bottom:1px dashed #e8edf6;font-size:13.5px}
.mw-aio__mortgage dt{font-weight:600;color:#4a5266}
.mw-aio__mortgage dt small{font-weight:500;color:#8a92a5}
.mw-aio__mortgage dd{margin:0;font-weight:800;color:#131a2a;white-space:nowrap}
.mw-aio__mortgage dl div.is-total dd{color:var(--red)}
.mw-aio__buyers{display:flex;flex-wrap:wrap;gap:6px;margin-top:12px}
.mw-aio__buyers span{padding:4px 10px;border-radius:999px;background:#f2f5fb;font-size:12px;color:#4a5266}
.mw-aio__buyers strong{color:var(--navy)}
.mw-aio__min{display:block;margin-top:6px;font-size:11.5px;color:#8a92a5}

/* Nearby */
.mw-aio__places{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}
.mw-aio__place{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:999px;background:#f6f8fc;border:1px solid #e8edf6;font-size:13px;color:#2c3446}
.mw-aio__place em{font-style:normal;font-size:11px;font-weight:700;color:var(--red);text-transform:uppercase;letter-spacing:.03em}
.mw-aio__place b{color:var(--navy)}

/* Keep in mind */
.mw-aio__consider{margin-bottom:16px;padding:14px 16px;border-radius:14px;background:#fff8ef;border:1px solid #fbe3c3}
.mw-aio__consider .mw-aio__h{color:#a35a00}
.mw-aio__consider ul{margin:0;padding-left:18px}
.mw-aio__consider li{font-size:14px;line-height:1.55;color:#5c4a33}

.mw-aio .mw-aio__disclaimer{margin:0;padding-top:12px;border-top:1px solid #eef1f7;font-size:11.5px;line-height:1.5;color:#8a92a5}

@media (max-width:640px){
    .mw-aio{padding:20px 16px 16px}
    .mw-aio__head{flex-wrap:wrap}
    .mw-aio .mw-aio__headline{font-size:17px}
}
@media (prefers-reduced-motion:reduce){
    .mw-aio *,.mw-aio::before{animation:none !important}
}
</style>
