<?php

namespace App\Services\Properties;

use App\Models\CalculatorPage;
use App\Models\Property;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\MarketDemand\MarketDemandService;
use App\Services\PropertyInsightService;
use App\Services\PropertyPageService;
use Illuminate\Support\Facades\Cache;

/**
 * The property page's "AI Overview": why this home is worth a look, how it works as an investment,
 * how to pay for it, what is nearby and what to keep in mind.
 *
 * Every number is worked out here, never by the AI: price per sq.ft, purchase costs (DLD etc., from
 * config/property_compare.php), down payment and example mortgage (admin "Buying rules" in CMS ›
 * Calculators › Mortgage, defaults in config/ai_overview.php), the payment plan in AED (the listing's
 * own plan from the CRM, or the admin default for off-plan, which is only an example: the page labels
 * it "typical" and the text never gets it as a fact), market estimates (PropertyInsightService),
 * buyer demand (MarketDemandService) and nearby places with distances. The AI only writes the words
 * around those facts and is told to invent nothing. One overview is cached per listing facts +
 * language. With no AI configured, or on failure, the text is put together from the same facts
 * (`source: rules`).
 */
class PropertyAiOverview
{
    public function __construct(
        private readonly ChatbotProvider $provider,
        private readonly PropertyPageService $page,
        private readonly PropertyInsightService $insights,
        private readonly MarketDemandService $demand,
    ) {
    }

    public function forSlug(string $slug, string $lang): ?array
    {
        $property = Property::where('status', true)->where('slug', $slug)->with('details')->first();
        if (!$property) {
            return null;
        }
        $page = $this->page->getPropertyDetail($lang, $slug);
        if (!$page) {
            return null;
        }

        $numbers = $this->numbers($property, $page);
        $facts = $this->facts($property, $page, $numbers);
        $key = 'ai-overview:' . $property->id . ':' . md5(json_encode($facts)) . ":{$lang}";

        $text = Cache::get($key);
        if (!$text) {
            $text = $this->provider->isConfigured() ? $this->fromAi($facts, $lang) : null;
            if ($text) {
                Cache::put($key, $text, (int) config('ai_overview.cache_ttl'));
            } else {
                $text = $this->fromRules($facts, $numbers);
            }
        }

        return [...$text, 'numbers' => $numbers, 'generated_at' => now()->toIso8601String()];
    }

    /** Admin buying rules merged over the defaults. */
    public function buyingRules(): array
    {
        return Cache::remember('ai-overview:buying-rules', 3600, function () {
            $saved = CalculatorPage::where('key', 'mortgage')->value('settings');
            $saved = is_array($saved) ? $saved : (json_decode((string) $saved, true) ?: []);

            return array_merge(config('ai_overview.buying_rules'), $saved['buying'] ?? []);
        });
    }

    /* ------------------------------------------------------------------ numbers */

    private function numbers(Property $property, array $page): array
    {
        $isRent = $property->listing_type === 'rent';
        $price = (float) $property->price;
        $sqft = (int) $property->sqft;
        $rules = $this->buyingRules();
        $insights = $this->safe(fn () => $this->insights->forSlug($property->slug));
        $estimates = $insights['estimates'] ?? [];

        $out = [
            'purpose' => $isRent ? 'rent' : 'sale',
            'price' => $price ?: null,
            'price_psf' => $price > 0 && $sqft > 0 ? round($price / $sqft) : null,
            'off_plan' => $property->completion_status === 'off_plan',
            'handover' => $property->details?->handover_date,
        ];

        // Market: price vs similar homes, rent estimate, yields, 12-month growth.
        $ratio = $estimates['price_ratio']['ratio'] ?? null;
        $annualRent = $estimates['annual_rent']['amount'] ?? null;
        $grossYield = $estimates['gross_yield']['pct'] ?? null;
        $out['market'] = array_filter([
            'vs_market_pct' => $ratio ? round(($ratio - 1) * 100, 1) : null,          // + = above similar homes
            'market_value' => $estimates['value']['amount'] ?? null,
            'annual_rent' => $isRent ? null : $annualRent,
            'gross_yield_pct' => $isRent ? null : $grossYield,
            'net_yield_pct' => !$isRent && $annualRent && $price > 0 ? $this->netYield($insights, (float) $annualRent, $price, $sqft) : null,
            'growth_12m_pct' => $estimates['growth']['pct'] ?? null,
            'source' => $estimates['value']['source'] ?? null,                          // verified | asking
        ], fn ($v) => $v !== null);

        $demand = $this->safe(fn () => $this->demand->forSlug($property->slug));
        $out['demand_level'] = $demand['segment']['level']['key'] ?? $demand['area_demand']['level']['key'] ?? null;

        if ($isRent || $price <= 0) {
            return $out;
        }

        // Upfront purchase costs for the emirate.
        $emirate = $this->emirateKey($property->emirate);
        $fees = collect(config("property_compare.purchase_fees.{$emirate}", []))->map(function ($fee) use ($price) {
            $amount = $price * ($fee['pct'] / 100) + $fee['fixed'];

            return ['label' => $fee['label'], 'amount' => round(!empty($fee['vat']) ? $amount * 1.05 : $amount)];
        })->values()->all();
        $out['fees'] = $fees;
        $out['fees_total'] = array_sum(array_column($fees, 'amount'));

        // Mortgage route (ready homes): minimum cash down payment by buyer type, example monthly payment.
        $over = $price > (float) $rules['price_limit'];
        $downPct = (float) ($over ? $rules['resident_down_pct_over_limit'] : $rules['resident_down_pct']);
        $loan = $price * (1 - $downPct / 100);
        $out['mortgage'] = [
            'down_pct' => $downPct,
            'down_payment' => round($price * $downPct / 100),
            'loan' => round($loan),
            'rate_pct' => (float) $rules['mortgage_rate_pct'],
            'years' => (int) $rules['mortgage_years'],
            'monthly' => round($this->monthly($loan, (float) $rules['mortgage_rate_pct'], (int) $rules['mortgage_years'])),
            'cash_needed' => round($price * $downPct / 100 + $out['fees_total']),
            'by_buyer' => [
                ['key' => 'resident', 'down_pct' => $downPct],
                ['key' => 'national', 'down_pct' => (float) ($over ? $rules['national_down_pct_over_limit'] : $rules['national_down_pct'])],
                ['key' => 'non_resident', 'down_pct' => (float) $rules['non_resident_down_pct']],
            ],
        ];

        // Payment plan: the listing's own (instalments or milestones), or the admin default for off-plan.
        $plan = \App\Support\PaymentPlan::normalize($property->details?->payment_plan);
        $planSource = 'listing';
        if (!$plan && $out['off_plan']) {
            $plan = \App\Support\PaymentPlan::normalize(['type' => 'milestones', 'steps' => $this->parsePlan((string) $rules['default_offplan_plan'])]);
            $planSource = 'default';
        }
        if ($plan) {
            $out['payment_plan'] = ['source' => $planSource, ...\App\Support\PaymentPlan::schedule($plan, $price)];
        }

        $goldenVisa = (float) config('property_compare.golden_visa_min_aed');
        $out['golden_visa'] = $goldenVisa > 0 ? ['eligible' => $price >= $goldenVisa, 'min' => $goldenVisa] : null;

        return $out;
    }

    private function netYield(?array $insights, float $rent, float $price, int $sqft): ?float
    {
        $a = $insights['assumptions'] ?? null;
        if (!$a) {
            return null;
        }
        // Maintenance is a share of the price per year, vacancy a share of the rent (config/property_insights.php).
        $costs = ($a['service_charge_psf'] ?? 0) * $sqft + $price * ($a['maintenance_pct'] ?? 0) / 100 + $rent * ($a['vacancy_pct'] ?? 0) / 100;

        return round(max(0, $rent - $costs) / $price * 100, 2);
    }

    private function monthly(float $loan, float $ratePct, int $years): float
    {
        $n = $years * 12;
        $r = $ratePct / 100 / 12;

        return $r > 0 ? $loan * $r / (1 - (1 + $r) ** -$n) : $loan / max(1, $n);
    }

    /** "label | percent | when" lines. */
    private function parsePlan(string $text): array
    {
        return collect(preg_split('/\r\n|\r|\n/', $text))->map(function ($line) {
            $parts = array_map('trim', explode('|', $line));

            return count($parts) >= 2 && $parts[0] !== '' && is_numeric($parts[1])
                ? ['label' => $parts[0], 'percent' => (float) $parts[1], 'due' => $parts[2] ?? '']
                : null;
        })->filter()->values()->all();
    }

    private function emirateKey(?string $emirate): string
    {
        $e = strtolower((string) $emirate);

        return match (true) {
            str_contains($e, 'dubai') => 'dubai',
            str_contains($e, 'abu') => 'abu_dhabi',
            $e === '' => config('property_compare.default_emirate', 'dubai'),
            default => 'northern_emirates',
        };
    }

    /* ------------------------------------------------------------------ facts for the AI */

    private function facts(Property $property, array $page, array $n): array
    {
        $money = fn ($v) => $v === null ? null : 'AED ' . number_format((float) $v);
        $pct = fn ($v) => $v === null ? null : (($v > 0 ? '+' : '') . $v . '%');
        $nearby = collect($page['nearby'] ?? [])->map(fn ($g) => $g['label'] . ': ' . collect($g['places'])
            ->take((int) config('ai_overview.nearby_per_category'))
            ->map(fn ($p) => $p['name'] . ($p['distance_km'] !== null ? " ({$p['distance_km']} km)" : ''))->implode(', '))->values()->all();
        $m = $n['market'] ?? [];
        $rules = $this->buyingRules();

        return array_filter([
            'listing' => array_filter([
                'title' => $page['name'] ?? null,
                'purpose' => $n['purpose'] === 'rent' ? 'for rent' : 'for sale',
                'type' => $page['type'] ?? null,
                'bedrooms' => $page['beds'] ?? null,
                'bathrooms' => $page['baths'] ?? null,
                'size_sqft' => $page['sqft'] ?? null,
                'location' => $page['location'] ?? null,
                'status' => $n['off_plan'] ? 'off-plan (under construction)' : ($page['completion_status_label'] ?? null),
                'handover' => $n['handover'],
                'developer' => $page['developer'] ?? null,
                'furnishing' => $page['furnishing'] ?? null,
                'view' => $page['view'] ?? null,
                'year_built' => $page['year_built'] ?? null,
                'price' => $money($n['price']),
                'price_per_sqft' => $money($n['price_psf']),
                'amenities' => collect($page['amenities'] ?? [])->pluck('label')->filter()->take(12)->values()->all(),
                'key_features' => array_slice($page['key_features'] ?? [], 0, 8),
            ], fn ($v) => $v !== null && $v !== [] && $v !== ''),
            'market' => array_filter([
                'price_vs_similar_homes' => isset($m['vs_market_pct'])
                    ? (abs($m['vs_market_pct']) < 3 ? 'in line with similar homes' : abs($m['vs_market_pct']) . '% ' . ($m['vs_market_pct'] > 0 ? 'ABOVE' : 'BELOW') . ' similar homes')
                    : null,
                'estimated_annual_rent' => $money($m['annual_rent'] ?? null),
                'gross_rental_yield' => isset($m['gross_yield_pct']) ? $m['gross_yield_pct'] . '%' : null,
                'net_rental_yield_after_costs' => isset($m['net_yield_pct']) ? $m['net_yield_pct'] . '%' : null,
                'area_price_change_12_months' => $pct($m['growth_12m_pct'] ?? null),
                'figures_based_on' => isset($m['source']) ? ($m['source'] === 'verified' ? 'closed deals' : 'asking prices of live listings') : null,
                'buyer_demand_for_this_kind_of_home' => $n['demand_level'] ? $n['demand_level'] . ' (compared with the city average on MW Realty)' : null,
            ], fn ($v) => $v !== null),
            'buying' => $n['purpose'] === 'sale' && isset($n['mortgage']) ? array_filter([
                'upfront_fees' => $money($n['fees_total'] ?? null),
                'minimum_down_payment_uae_resident' => $n['mortgage']['down_pct'] . '% = ' . $money($n['mortgage']['down_payment']),
                'cash_needed_with_mortgage' => $money($n['mortgage']['cash_needed']),
                'example_mortgage' => $money($n['mortgage']['monthly']) . " a month over {$n['mortgage']['years']} years at {$n['mortgage']['rate_pct']}%",
                'payment_plan' => $this->hasOwnPlan($n) ? $this->planFact($n['payment_plan'], $money) : null,
                'golden_visa' => ($n['golden_visa']['eligible'] ?? false) ? 'price meets the AED ' . number_format($n['golden_visa']['min']) . ' Golden Visa threshold' : null,
                'tax' => config('property_compare.uae_tax_note'),
                'admin_notes' => trim((string) ($rules['notes'] ?? '')) ?: null,
            ], fn ($v) => $v !== null) : null,
            'nearby_places' => $nearby ?: null,
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** Is the payment plan the listing's own (not the typical example for off-plan homes)? */
    private function hasOwnPlan(array $n): bool
    {
        return ($n['payment_plan']['source'] ?? null) === 'listing';
    }

    /** The listing's own payment plan in words for the AI. */
    private function planFact(array $p, callable $money): string
    {
        $prefix = 'payment plan: ';
        if ($p['type'] === 'installments') {
            $freq = str_replace('_', '-', $p['frequency']);

            return $prefix . "{$p['down_percent']}% initial payment (" . $money($p['initial']) . "), then {$p['payments']} {$freq} instalments of " . $money($p['payment'])
                . ' over ' . $p['years'] . ' years at ' . ($p['interest_rate'] > 0 ? "{$p['interest_rate']}% interest a year" : '0% interest')
                . ($p['final'] > 0 ? ', plus ' . $money($p['final']) . " ({$p['handover_percent']}%) at the end" : '')
                . '; total payable ' . $money($p['total']) . ($p['total_interest'] > 0 ? ' including ' . $money($p['total_interest']) . ' interest' : '')
                . ($p['notes'] ? '. Notes: ' . $p['notes'] : '');
        }

        return $prefix . $p['label'] . ' — ' . collect($p['steps'])->map(fn ($s) => "{$s['percent']}% {$s['label']}" . ($s['due'] ? " ({$s['due']})" : ''))->implode(', ')
            . ($p['notes'] ? '. Notes: ' . $p['notes'] : '');
    }

    private function fromAi(array $facts, string $lang): ?array
    {
        $system = <<<TXT
You write the "AI Overview" at the top of a property listing on MW Realty, a UAE property portal. It helps a buyer (or tenant) decide whether this home deserves serious thought.
Use ONLY the facts in the JSON. Never invent numbers, prices, returns, places, distances, schools, amenities, developer claims or future events. If a fact is missing, leave the topic out.
Be warm, confident and specific: lead with the real strengths (location, nearby places, price vs similar homes, yield, demand, payment plan, Golden Visa, no property tax). Only mention buyer or rental demand when "buyer_demand_for_this_kind_of_home" is given. Only mention places, transport or schools listed in "nearby_places" or the listing's key features. Only state payment plan terms (split, percentages, instalments) that are in "payment_plan" or in the listing's own title or key features; otherwise never name or guess any.
Be honest about cautions (e.g. price above similar homes, low yield, off-plan delivery risk) — one or two, briefly.
"Future outlook" may only reason from the facts given (12-month price change, demand, off-plan handover, nearby places); never promise growth or returns. No financial advice wording like "guaranteed".
Write in the language with code "{$lang}". Plain text inside the JSON strings, no markdown, no emojis.
Reply with JSON only, exactly this shape:
{"headline": "one punchy sentence, max 16 words",
 "summary": "2 or 3 sentences: what this home is and why it stands out",
 "why_buy": ["3 to 5 short reasons, each grounded in a fact"],
 "investment": "2 or 3 sentences on value and returns (price vs similar homes, rent, yield, demand, 12-month change)",
 "future": "1 or 2 sentences on the outlook, reasoning only from the facts",
 "payment": "1 or 2 sentences on how to pay (the payment plan if given, or mortgage + cash needed)",
 "lifestyle": "1 or 2 sentences on what is nearby (schools, transport, shopping…) with distances",
 "consider": ["1 or 2 honest points to keep in mind"]}
TXT;

        $reply = $this->provider->complete($system, json_encode($facts, JSON_UNESCAPED_UNICODE), 1100);
        $json = $reply && preg_match('/\{.*\}/s', $reply, $m) ? json_decode($m[0], true) : null;
        if (!is_array($json) || !is_string($json['summary'] ?? null) || trim($json['summary']) === '') {
            return null;
        }
        $clean = fn ($s) => is_string($s) ? trim(str_replace(['**', '__', '#'], '', $s)) : '';
        $list = fn ($v, $max) => array_slice(array_values(array_filter(array_map($clean, (array) $v))), 0, $max);

        return [
            'source' => 'ai',
            'headline' => $clean($json['headline'] ?? ''),
            'summary' => $clean($json['summary']),
            'why_buy' => $list($json['why_buy'] ?? [], 5),
            'investment' => $clean($json['investment'] ?? ''),
            'future' => $clean($json['future'] ?? ''),
            'payment' => $clean($json['payment'] ?? ''),
            'lifestyle' => $clean($json['lifestyle'] ?? ''),
            'consider' => $list($json['consider'] ?? [], 2),
        ];
    }

    /** Without AI: short English sentences from the same facts. */
    private function fromRules(array $facts, array $n): array
    {
        $l = $facts['listing'] ?? [];
        $m = $n['market'] ?? [];
        $why = [];
        if (($m['vs_market_pct'] ?? 0) <= -3) {
            $why[] = 'Priced ' . abs($m['vs_market_pct']) . '% below similar homes nearby.';
        }
        if (isset($m['gross_yield_pct']) && $m['gross_yield_pct'] >= 6) {
            $why[] = "Estimated gross rental yield of {$m['gross_yield_pct']}%.";
        }
        if (($m['growth_12m_pct'] ?? 0) > 0) {
            $why[] = "Area prices up {$m['growth_12m_pct']}% over the last 12 months.";
        }
        if (in_array($n['demand_level'] ?? null, ['high', 'very_high'], true)) {
            $why[] = 'High buyer demand for this kind of home.';
        }
        if ($n['golden_visa']['eligible'] ?? false) {
            $why[] = 'Qualifies for the UAE 10-year Golden Visa.';
        }
        if ($this->hasOwnPlan($n)) {
            $why[] = "Flexible {$n['payment_plan']['label']} payment plan.";
        }
        if (!empty($facts['nearby_places'])) {
            $why[] = 'Close to everyday places: ' . explode(':', $facts['nearby_places'][0])[0] . ' and more.';
        }

        return [
            'source' => 'rules',
            'headline' => trim(($l['type'] ?? 'Home') . ' in ' . ($l['location'] ?? 'the UAE')),
            'summary' => trim(($l['bedrooms'] ?? '') . ' bedroom ' . strtolower($l['type'] ?? 'home') . ' ' . ($l['purpose'] ?? '') . ' in ' . ($l['location'] ?? 'the UAE') . (!empty($l['price']) ? ' at ' . $l['price'] : '') . '.'),
            'why_buy' => array_slice($why, 0, 5),
            'investment' => '',
            'future' => '',
            'payment' => isset($n['mortgage']) ? 'With a mortgage, UAE residents put down at least ' . $n['mortgage']['down_pct'] . '% — about AED ' . number_format($n['mortgage']['cash_needed']) . ' in cash including fees.' : '',
            'lifestyle' => '',
            'consider' => ($m['vs_market_pct'] ?? 0) >= 5 ? ['Asking price is ' . $m['vs_market_pct'] . '% above similar homes — there may be room to negotiate.'] : [],
        ];
    }

    private function safe(callable $fn): ?array
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}
