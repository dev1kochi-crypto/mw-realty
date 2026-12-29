<?php

namespace App\Services;

use App\Models\Currency;
use App\Services\Chatbot\ChatbotProvider;
use CMS\SiteManager\Services\StaticTranslationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The /compare page's written summary: the key trade-offs between the listings (value for money,
 * size, running costs and yield, location, amenities, buying costs across emirates) and what each
 * one is best for. The AI only sees the PropertyCompareService facts — amounts already in the
 * visitor's currency — and is told to use nothing else. Which listing has the lower price per sq.ft is
 * never left to the AI: that sentence is written here (valueSentence) and the AI's own are dropped. With no AI configured, or when the call
 * fails, the same facts are summarised by fixed rules instead (`source: rules`).
 */
class PropertyCompareSummary
{
    public function __construct(
        private readonly ChatbotProvider $provider,
        private readonly StaticTranslationService $texts,
    ) {
    }

    /** @return array{source: string, overview: string, points: string[], best_for: array<int, string>} — best_for keyed by position (1..n) */
    public function summarize(array $compare, Currency $currency, string $lang): array
    {
        $facts = $this->facts($compare, $currency);
        $key = 'compare-summary:v3:' . md5(json_encode($facts)) . ":{$lang}";

        if ($cached = Cache::get($key)) {
            return $cached;
        }

        $summary = $this->provider->isConfigured() ? $this->fromAi($facts, $currency, $lang) : null;
        if ($summary) {
            Cache::put($key, $summary, (int) config('property_compare.summary_cache_ttl'));

            return $summary;
        }

        return $this->fromRules($facts, $currency);
    }

    /** The figures behind the summary: one compact record per listing, numbered 1..n, amounts in `currency`. */
    private function facts(array $compare, Currency $currency): array
    {
        $rate = $currency->isBase() ? 1.0 : (float) $currency->rate;
        $money = fn ($aed) => $aed === null ? null : round($aed * $rate);

        return [
            'currency' => $currency->code,
            'properties' => collect($compare['properties'])->values()->map(fn ($p, $i) => array_filter([
                'n' => $i + 1,
                'name' => $p['name'],
                'purpose' => $p['listing_type'],
                'type' => $p['type'],
                'status' => $p['completion_status'],
                'location' => $p['location'],
                'emirate' => $p['emirate_label'] ?? $p['emirate'],
                'price' => $money($p['price']),
                'annual_rent' => $money($p['annual_rent']),
                'size_sqft' => $p['sqft'],
                'price_per_sqft' => $p['price_psf'] === null ? null : round($p['price_psf'] * $rate, 2),
                'beds' => $p['beds'],
                'baths' => $p['baths'],
                'furnishing' => $p['furnishing'],
                'parking' => $p['parking'],
                'year_built' => $p['year_built'],
                'amenities' => $p['amenities'],
                'nearest' => collect($p['nearby'])->map(fn ($n) => "{$n['label']}: {$n['distance_km']} km")->values()->all(),
                'buying_or_move_in_costs' => $money($p['costs']['total'] ?? null),
                'total_cash_needed' => $money($p['total_outlay']),
                'estimated_annual_rent' => $money($p['market']['estimated_annual_rent'] ?? null),
                'gross_yield_pct' => $p['market']['gross_yield_pct'] ?? null,
                'net_yield_pct' => $p['market']['net_yield_pct'] ?? null,
                'price_vs_area_pct' => $p['market']['vs_market_pct'] ?? null,
                'area_price_growth_pct' => $p['market']['growth_pct'] ?? null,
                'service_charge_annual' => $money($p['market']['service_charge_annual'] ?? null),
                'golden_visa_eligible' => $p['golden_visa'] ?: null,
            ], fn ($v) => $v !== null && $v !== '' && $v !== [])),
        ];
    }

    /** How each fact is worded for the AI, so none of our field names can end up in its text. */
    private const AI_LABELS = [
        'n' => 'Listing number', 'name' => 'Name', 'purpose' => 'For', 'type' => 'Type', 'status' => 'Completion', 'location' => 'Location', 'emirate' => 'Emirate',
        'price' => 'Price', 'annual_rent' => 'Rent per year', 'size_sqft' => 'Size (sq.ft)', 'beds' => 'Bedrooms', 'baths' => 'Bathrooms',
        'furnishing' => 'Furnishing', 'parking' => 'Parking', 'year_built' => 'Year built', 'amenities' => 'Amenities', 'nearest' => 'Nearest places',
        'buying_or_move_in_costs' => 'Buying or move-in costs', 'total_cash_needed' => 'Total cash needed', 'estimated_annual_rent' => 'Estimated rent per year',
        'gross_yield_pct' => 'Gross rental yield (%, estimate)', 'net_yield_pct' => 'Net rental yield (%, estimate)',
        'price_vs_area_pct' => 'Price level against similar listings in its area (%, negative = cheaper)', 'area_price_growth_pct' => 'Area price growth over 1 year (%, estimate)',
        'service_charge_annual' => 'Service charge per year', 'golden_visa_eligible' => 'Qualifies for the Golden Visa',
    ];

    /** What the AI gets: the facts in plain words (without the price per sq.ft), plus who is cheaper / larger already worked out. */
    private function forAi(array $facts): array
    {
        return [
            'Currency' => $facts['currency'],
            'Listings' => array_map(fn ($p) => collect($p)->except('price_per_sqft')->mapWithKeys(fn ($v, $k) => [self::AI_LABELS[$k] ?? \Illuminate\Support\Str::headline($k) => $v])->all(), $facts['properties']->all()),
            'Comparisons' => $this->comparisons($facts),
        ];
    }

    /** Models get "which is cheaper" wrong now and then, so these sentences are written here for it to follow. */
    private function comparisons(array $facts): array
    {
        $props = $facts['properties'];
        $code = $facts['currency'];
        $sentence = function (string $field, string $lowest, string $highest, string $unit = '', string $before = '') use ($props) {
            $rows = $props->filter(fn ($p) => isset($p[$field]))->sortBy($field)->values();
            if ($rows->count() < 2) {
                return null;
            }
            $text = fn ($p) => "listing {$p['n']}, {$p['name']} (" . $before . number_format($p[$field]) . "{$unit})";
            if ($rows->first()[$field] == $rows->last()[$field]) {
                return 'Equal on this measure: ' . $rows->map($text)->implode('; ') . '.';
            }

            return "{$lowest}: {$text($rows->first())}. {$highest}: {$text($rows->last())}.";
        };
        return array_values(array_filter([
            $this->samePurpose($props) ? $sentence('price', 'Lowest price', 'Highest price', '', "{$code} ") : null,
            $sentence('size_sqft', 'Smallest', 'Largest', ' sq.ft'),
        ]));
    }

    /** A sale price against a yearly rent says nothing about value. */
    private function samePurpose(Collection $props): bool
    {
        return $props->pluck('purpose')->unique()->count() === 1;
    }

    private function fromAi(array $facts, Currency $currency, string $lang): ?array
    {
        // The checks below read English, so in any other language each text comes with its English version.
        $english = $lang === 'en';
        $text = fn (string $what) => $english ? "\"{$what}\"" : "{\"text\": \"{$what}\", \"en\": \"the same in English, word for word\"}";
        $system = <<<TXT
You compare property listings for buyers and tenants on MW Realty, a UAE property portal — many of them international.
Use ONLY the facts in the JSON you are given. Never invent prices, distances, amenities, fees or laws; if something isn't in the facts, don't mention it.
Amounts are already in {$currency->code}: write them in {$currency->code}, rounded (e.g. "{$currency->code} 1.25M", "{$currency->code} 850K").
Yields and growth are estimates — say so.
"Comparisons" is already worked out. Every "lower", "cheaper", "higher", "more expensive", "larger" or "smaller" claim must agree with it; when you quote two amounts, name them in the same order as the listings they belong to.
Never write about price per sq.ft (or per any area), value for money, or which listing gives more space for the price: the site adds that sentence itself.
Write for home buyers in everyday words: no field names, labels in the JSON or ranking numbers.
Write in the language with code "{$lang}". Plain text inside the JSON strings, no markdown.
Reply with JSON only, exactly this shape:
{"overview": {$text('2 sentences on the main trade-off')}, "points": [{$text('4 to 6 short points, each naming the listings it compares')}], "best_for": {"1": {$text('one short phrase: who listing 1 suits best')}, "2": {$text('...')}}}
TXT;

        $reply = $this->provider->complete($system, json_encode($this->forAi($facts), JSON_UNESCAPED_UNICODE), $english ? 1500 : 3000);
        $json = $reply && preg_match('/\{.*\}/s', $reply, $m) ? json_decode($m[0], true) : null;
        if (!is_array($json) || !isset($json['overview']) || !is_array($json['points'] ?? null)) {
            return null;
        }

        $clean = fn ($s) => trim(str_replace(['**', '__'], '', $s));
        $code = preg_quote($currency->code, '/');
        $names = $facts['properties']->pluck('name')->filter()->all();
        $trusted = fn (string $s) => $s !== '' && $this->consistent($s, $code) && !$this->aboutValue($s, $names) && !preg_match('/\b[a-z]+(_[a-z0-9]+)+\b/i', $s);
        // The text to show, or null when it (or its English version) fails a check or can't be checked.
        $checked = function ($entry) use ($clean, $trusted, $english) {
            $versions = $english ? [$entry] : [$entry['text'] ?? null, $entry['en'] ?? null];

            return collect($versions)->every(fn ($s) => is_string($s) && $trusted($clean($s))) ? $clean($versions[0]) : null;
        };

        $points = array_values(array_filter(array_map($checked, $json['points'])));
        if (!$points) {
            return null; // nothing trustworthy left — the rule-based summary is used instead
        }
        if ($value = $this->valueSentence($facts, $lang)) {
            array_unshift($points, $value);
        }

        return [
            'source' => 'ai',
            'overview' => $checked($json['overview']) ?? $this->overview($facts, $lang),
            'points' => $points,
            'best_for' => collect($json['best_for'] ?? [])->filter(fn ($v, $k) => is_numeric($k))
                ->mapWithKeys(fn ($v, $k) => [(int) $k => $checked($v)])->filter()->all(),
        ];
    }

    /**
     * True when an (English) sentence is about price per area or value for money — right or wrong, it's
     * dropped, because valueSentence() says it. Judged by its subject, not by who it credits, so the
     * wording doesn't matter. Listing names are ignored ("Great Value Studio" isn't a claim).
     */
    private function aboutValue(string $text, array $names): bool
    {
        $text = str_replace(['-', '‑', '–'], ' ', str_ireplace($names, 'listing', $text));
        $area = '(?:sq\b|sqft|sqm|psf|square\s+(?:foot|feet|met)|(?:ft|m)²|foot\b|ft\b|unit\s+(?:of\s+)?area)';

        return (bool) preg_match('~\bpsf\b|(?:\b(?:per|every|each|a|by\s+the|for\s+the)\s+|/\s*)' . $area
            . '|(?:sq\.?\s*ft\.?|sqft|square\s+(?:foot|metre|meter))\s+(?:price|rate|cost|basis)'
            // "market / property value" and "a value of AED 2M" are amounts, not a judgement.
            . '|(?<!market )(?<!property )(?<!capital )(?<!resale )\bvalue\b(?!\s+(?:of|above|over|below|under)\s+[A-Z]{3}\b)'
            . "|\\bfor\\s+(?:your|the|its|their)\\s+(?:money|price|cost|size)\\b|\\bmoney'?s\\s+worth\\b|\\bworth\\s+the\\s+(?:money|price)\\b"
            . '|\bbang\s+for\b|\b(?:good|better|best|great|greater)\s+deal\b|\bbargain\b|\bcost\s+(?:effective|efficient)~iu', $text);
    }

    /** The one sentence about price per sq.ft, from the figures: who has the lowest and the highest, or that they're the same. */
    private function valueSentence(array $facts, string $lang): ?string
    {
        $groups = $this->rateGroups($facts)->map(fn ($g) => $g->pluck('name')->implode(', '));
        if ($groups->isEmpty()) {
            return null;
        }
        if ($groups->count() === 1) {
            return $this->text('same_value', $lang, ['names' => $groups->first(), 'rate' => $groups->keys()->first()]);
        }

        return $this->text('best_value', $lang, [
            'best' => $groups->first(), 'best_rate' => $groups->keys()->first(),
            'worst' => $groups->last(), 'worst_rate' => $groups->keys()->last(),
        ]);
    }

    /**
     * Listings by price per sq.ft, lowest first, keyed by the figure as shown — so two that read the same
     * are never ranked against each other. Empty when there is nothing to compare.
     */
    private function rateGroups(array $facts): Collection
    {
        $props = $facts['properties']->filter(fn ($p) => isset($p['price_per_sqft']));
        if ($props->count() < 2 || !$this->samePurpose($facts['properties'])) {
            return collect();
        }

        return $props->sortBy('price_per_sqft')->groupBy(fn ($p) => $facts['currency'] . ' ' . number_format($p['price_per_sqft'], $p['price_per_sqft'] < 100 ? 2 : 0));
    }

    private function overview(array $facts, string $lang): string
    {
        $names = $facts['properties']->pluck('name');

        return $this->text('overview', $lang, ['count' => $names->count(), 'names' => $names->implode(', ')]);
    }

    /** A sentence from the static texts (compare.summary.*), English for a language without them. */
    private function text(string $key, string $lang, array $values): string
    {
        $template = data_get($this->texts->read($lang), "compare.summary.{$key}");

        return strtr($template, collect($values)->mapWithKeys(fn ($v, $k) => ['{' . $k . '}' => (string) $v])->all());
    }

    /**
     * False when a sentence says one amount is lower / higher but the amounts it quotes say the
     * opposite — e.g. "a lower price (AED 1.85M vs AED 1.45M)". The amounts are read in the order
     * written; sentences with both a "lower" and a "higher" word (or under two amounts) aren't judged.
     */
    private function consistent(string $text, string $code): bool
    {
        $lower = (bool) preg_match('/\b(lower|lowest|cheaper|cheapest|less expensive|more affordable|less than|undercuts?)\b/i', $text);
        $higher = (bool) preg_match('/\b(higher|highest|pricier|priciest|costlier|more expensive|most expensive|more than|premium over)\b/i', $text);
        if ($lower === $higher) {
            return true;
        }
        preg_match_all('/' . $code . '\s?([\d.,]+)\s?(m|million|k|thousand)?\b/i', $text, $m, PREG_SET_ORDER);
        if (count($m) < 2) {
            return true;
        }
        $amount = function (array $match) {
            $n = (float) str_replace(',', '', $match[1]);
            $unit = strtolower($match[2] ?? '');

            return $n * (str_starts_with($unit, 'm') ? 1e6 : (str_starts_with($unit, 'k') || $unit === 'thousand' ? 1e3 : 1));
        };
        [$first, $second] = [$amount($m[0]), $amount($m[1])];

        return $first === $second || ($lower ? $first < $second : $first > $second);
    }

    /** The same comparison without AI: cheapest, best value per sq.ft, largest, best yield, most amenities, closest metro. */
    private function fromRules(array $facts, Currency $currency): array
    {
        $props = collect($facts['properties']);
        $code = $currency->code;
        $money = fn ($n) => $code . ' ' . ($n >= 1e6 ? round($n / 1e6, 2) . 'M' : ($n >= 1e3 ? round($n / 1e3) . 'K' : $n));
        $points = [];
        $bestFor = [];
        $named = fn ($group) => $group->pluck('name')->implode(', ');

        $priced = $props->filter(fn ($p) => isset($p['price']));
        if ($priced->count() > 1 && $this->samePurpose($props)) {
            // Listings at the same price share the place; all the same → none is lowest or highest.
            $prices = $priced->sortBy('price')->groupBy(fn ($p) => $money($p['price']));
            if ($prices->count() === 1) {
                $points[] = ($priced->min('price') == $priced->max('price') ? 'Same' : 'About the same') . " asking price ({$prices->keys()->first()}): {$named($prices->first())}.";
            } else {
                $low = $prices->first();
                $points[] = "{$named($low)} " . ($low->count() > 1 ? 'have' : 'has') . " the lowest asking price ({$prices->keys()->first()}); {$named($prices->last())} the highest ({$prices->keys()->last()}).";
                foreach ($low as $p) {
                    $bestFor[$p['n']] = 'Lowest budget';
                }
            }
        }

        if ($value = $this->valueSentence($facts, 'en')) {
            $points[] = $value;
            $rates = $this->rateGroups($facts);
            foreach ($rates->count() > 1 ? $rates->first() : [] as $p) {
                $bestFor[$p['n']] ??= 'Most space for the money';
            }
        }

        $sized = $props->filter(fn ($p) => isset($p['size_sqft']));
        if ($sized->count() > 1) {
            $big = $sized->sortByDesc('size_sqft')->first();
        }
        if (isset($big) && $sized->where('size_sqft', $big['size_sqft'])->count() === 1) {
            $points[] = "{$big['name']} is the largest at " . number_format($big['size_sqft']) . ' sq.ft.';
            $bestFor[$big['n']] ??= 'Buyers who need the most space';
        }

        $yields = $props->filter(fn ($p) => isset($p['gross_yield_pct']));
        if ($yields->count()) {
            $pct = $yields->max('gross_yield_pct');
            $top = $yields->filter(fn ($p) => $p['gross_yield_pct'] == $pct);
            $allSame = $top->count() > 1 && $top->count() === $yields->count();
            $points[] = ($allSame ? 'Same' : 'Highest') . " estimated rental yield: {$named($top)} at about {$pct}% gross (an estimate from similar listings).";
            foreach ($allSame ? [] : $top as $p) {
                $bestFor[$p['n']] ??= 'Investors after rental income';
            }
        }

        $amenities = $props->map(fn ($p) => ['n' => $p['n'], 'name' => $p['name'], 'count' => count($p['amenities'] ?? [])])->filter(fn ($p) => $p['count']);
        if ($amenities->count() > 1) {
            $count = $amenities->max('count');
            $most = $amenities->where('count', $count);
            if ($most->count() === $amenities->count()) {
                $points[] = "Same number of amenities listed ({$count}): {$named($most)}.";
            } else {
                $points[] = "{$named($most)} " . ($most->count() > 1 ? 'list' : 'lists') . " the most amenities ({$count}).";
                foreach ($most as $p) {
                    $bestFor[$p['n']] ??= 'Lifestyle and amenities';
                }
            }
        }

        $emirates = $props->pluck('emirate')->filter()->unique();
        if ($emirates->count() > 1) {
            $points[] = 'These listings are in different emirates (' . $emirates->implode(', ') . '), so buying fees differ — see the costs rows.';
        }

        $visa = $props->filter(fn ($p) => !empty($p['golden_visa_eligible']));
        if ($visa->count()) {
            $points[] = $visa->pluck('name')->implode(', ') . ' ' . ($visa->count() > 1 ? 'are' : 'is') . ' priced high enough to qualify for the UAE 10-year Golden Visa.';
        }

        return [
            'source' => 'rules',
            'overview' => $this->overview($facts, 'en'),
            'points' => $points,
            'best_for' => $bestFor,
        ];
    }
}
