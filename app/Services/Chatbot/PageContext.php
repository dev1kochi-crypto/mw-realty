<?php

namespace App\Services\Chatbot;

use App\Services\MarketDemand\MarketDemandService;
use App\Services\PropertyInsightService;
use App\Services\PropertyPageService;
use App\Support\SearchFilterFields;
use Illuminate\Support\Str;

/**
 * Where the visitor is on the website while they chat. The widget sends which page this is (and, on
 * the listing page, the filters it shows; on a property page, its slug). Nothing the browser sends
 * is treated as fact: the property's details are loaded here from the database, the same data the
 * page shows. The AI uses this to answer "this one" questions and to suggest the next step for the
 * page, and the reply's `listing_query` lets the widget apply a search to the listing page.
 */
class PageContext
{
    public const TYPES = [
        'home', 'listing', 'map', 'property', 'commercial', 'agents', 'agent', 'agencies', 'agency',
        'calculator', 'market_insights', 'compare', 'blog', 'contact', 'other',
    ];

    /** Listing-page query keys the assistant reads and writes (PropertiesDubai.vue's own URL keys). */
    public const LISTING_KEYS = [
        'listing_type', 'location', 'city', 'community', 'property_type', 'bedrooms', 'bathrooms',
        'completion_status', 'furnishing', 'category', 'min_price', 'max_price', 'min_sqft', 'max_sqft',
    ];

    /** Of those, the ones that hold a number. */
    private const NUMBER_KEYS = ['min_price', 'max_price', 'min_sqft', 'max_sqft'];

    /** Each search_properties requirement the listing page can show, with the URL keys it is held in there. */
    private const REQUIREMENT_KEYS = [
        'category' => ['listing_type', 'completion_status'],
        'location' => ['location', 'city', 'community'],
        'property_type' => ['property_type'],
        'bedrooms' => ['bedrooms'],
        'bathrooms' => ['bathrooms'],
        'min_price' => ['min_price'],
        'max_price' => ['max_price'],
        'min_area' => ['min_sqft'],
        'furnished' => ['furnishing'],
    ];

    /** Listing pages that show only part of the listings (the router's meta), in words for the AI. */
    public const SCOPES = [
        'premium' => 'This page lists only premium listings.',
        'marketing' => 'This page lists only a hand-picked selection of listings.',
    ];

    public function __construct(
        private readonly PropertyPageService $pages,
        private readonly PropertyInsightService $insights,
        private readonly MarketDemandService $demand,
    ) {
    }

    /** The request's `page` field, cleaned: unknown types become `other`, unknown filter keys are dropped. */
    public static function sanitize(mixed $page): array
    {
        if (!is_array($page)) {
            return [];
        }
        $type = in_array($page['type'] ?? null, self::TYPES, true) ? $page['type'] : 'other';
        $clean = ['type' => $type];

        if (is_string($page['slug'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,191}$/', $page['slug'])) {
            $clean['slug'] = $page['slug'];
        }
        if (is_string($page['title'] ?? null)) {
            $clean['title'] = Str::limit(strip_tags($page['title']), 120, '');
        }
        if (is_array($page['filters'] ?? null)) {
            $filters = [];
            foreach (self::LISTING_KEYS as $key) {
                $value = $page['filters'][$key] ?? null;
                $value = is_scalar($value) ? trim((string) $value) : '';
                if ($value === '' || (in_array($key, self::NUMBER_KEYS, true) && !is_numeric($value))) {
                    continue;
                }
                // The text comes from the URL and is shown to the AI, so free text is kept short. A list of ticked
                // values (option keys, no spaces) goes back into the page's URL as it is, so it isn't cut short.
                $isList = !in_array($key, self::REQUIREMENT_KEYS['location'], true) && preg_match('/^[\w+,.-]+$/u', $value);
                $filters[$key] = Str::limit($value, $isList ? 500 : 100, '');
            }
            if ($filters) {
                $clean['filters'] = $filters;
            }
        }
        // Names of the page's other active filters (amenities, admin filters …): the chat can't set them, only say they stay.
        if (is_array($page['other_filters'] ?? null)) {
            $known = [...array_keys(SearchFilterFields::all()), 'floor_plans', 'open_house', 'agent', 'agency'];
            $clean['other_filters'] = collect($page['other_filters'])->filter(fn ($k) => is_string($k))
                ->map(fn ($k) => preg_replace('/^(min|max)_/', '', $k))
                ->intersect($known)->unique()->values()->all();
        }
        if (is_string($page['scope'] ?? null) && isset(self::SCOPES[$page['scope']])) {
            $clean['scope'] = $page['scope'];
        }
        // Filters they removed on the listing page by hand since their last message, as the requirements those held.
        if (is_array($page['removed'] ?? null)) {
            $gone = array_filter($page['removed'], 'is_string');
            $clean['removed'] = array_keys(array_filter(self::REQUIREMENT_KEYS, fn ($keys) => (bool) array_intersect($keys, $gone)));
        }
        // The website's pages (from the site's own router) — where open_page may take them.
        if (is_array($page['site_pages'] ?? null)) {
            $clean['site_pages'] = collect($page['site_pages'])
                ->filter(fn ($p) => is_array($p) && is_string($p['path'] ?? null) && preg_match('#^/[A-Za-z0-9/_-]*$#', $p['path']) && is_string($p['title'] ?? null))
                ->map(fn ($p) => array_filter([
                    'path' => $p['path'],
                    'title' => Str::limit(strip_tags($p['title']), 80, ''),
                    'query' => self::queryOptions($p['query'] ?? null),
                ]))
                ->unique('path')->take(60)->values()->all();
        }
        // The parts of the current page the assistant can point at (search box, filters, calculator …).
        if (is_array($page['sections'] ?? null)) {
            $clean['sections'] = collect($page['sections'])
                ->filter(fn ($s) => is_array($s) && is_string($s['key'] ?? null) && preg_match('/^[a-z0-9_-]{1,40}$/', $s['key']) && is_string($s['label'] ?? null))
                ->map(fn ($s) => ['key' => $s['key'], 'label' => Str::limit(strip_tags($s['label']), 160, '')])
                ->unique('key')->take(20)->values()->all();
        }
        // The part of the page they asked from (the spot helper that opens where the mouse rests).
        if (is_array($page['focus'] ?? null) && is_string($page['focus']['key'] ?? null) && preg_match('/^[a-z0-9_-]{1,40}$/', $page['focus']['key'])) {
            $clean['focus'] = [
                'key' => $page['focus']['key'],
                'label' => Str::limit(strip_tags((string) ($page['focus']['label'] ?? '')), 160, ''),
            ];
        }

        return $clean;
    }

    /**
     * A page's URL options (router meta.assistantQuery): key => list of allowed values, or 'number'.
     * Anything else is dropped.
     */
    private static function queryOptions(mixed $options): ?array
    {
        if (!is_array($options)) {
            return null;
        }
        $clean = [];
        foreach (array_slice($options, 0, 5, true) as $key => $values) {
            if (!is_string($key) || !preg_match('/^[a-z_]{1,30}$/', $key)) {
                continue;
            }
            if ($values === 'number') {
                $clean[$key] = 'number';
            } elseif (is_array($values)) {
                $list = array_values(array_filter($values, fn ($v) => is_string($v) && preg_match('/^[a-z0-9_-]{1,30}$/', $v)));
                if ($list) {
                    $clean[$key] = array_slice($list, 0, 10);
                }
            }
        }

        return $clean ?: null;
    }

    /** "type=agent&price=900000" → the options that page allows, others dropped. */
    public static function allowedQuery(?string $query, array $options): array
    {
        parse_str((string) $query, $pairs);
        $clean = [];
        foreach ($options as $key => $allowed) {
            $value = $pairs[$key] ?? null;
            if (!is_string($value)) {
                continue;
            }
            if ($allowed === 'number' && is_numeric($value) && $value > 0) {
                $clean[$key] = (string) (0 + $value);
            } elseif (is_array($allowed) && in_array($value, $allowed, true)) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * The `open_page` tool: take the visitor to a page of the website, or point at a part of the page
     * they're on. Null when the widget sent neither pages nor sections (an app client, say).
     */
    public static function openPageDeclaration(array $page): ?array
    {
        $paths = array_column($page['site_pages'] ?? [], 'path');
        $sections = array_column($page['sections'] ?? [], 'key');
        if (!$paths && !$sections) {
            return null;
        }

        return [
            'name' => 'open_page',
            'description' => 'Website guide. Takes the visitor to a page of the MW Realty website (a calculator, agents, '
                . 'agencies, market insights, compare, contact, sign up to list a property, …) and/or points at a part of '
                . 'the page they are on. Use it whenever they want to go somewhere, use a tool, or ask where / how to do '
                . 'something on the site. For finding properties use search_properties instead.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => array_filter([
                    'path' => $paths ? [
                        'type' => 'STRING',
                        'enum' => $paths,
                        'description' => 'The page to open. Leave out to stay on the current page.',
                    ] : null,
                    'section' => $sections ? [
                        'type' => 'STRING',
                        'enum' => $sections,
                        'description' => 'A part of the CURRENT page to point at (only when not opening another page).',
                    ] : null,
                    'query' => collect($page['site_pages'] ?? [])->contains(fn ($p) => !empty($p['query'])) ? [
                        'type' => 'STRING',
                        'description' => 'Opens the page in a particular state, as key=value&key=value, using ONLY the options '
                            . 'listed for that page — e.g. "type=agent" on sign up to register as an agent, "type=agency" for an '
                            . 'agency, "price=1500000" on the mortgage calculator. Leave out when no option fits. When you set one, say in reply that it is already done for them (the agent tab is selected, the price is filled in).',
                    ] : null,
                    'reply' => [
                        'type' => 'STRING',
                        'description' => 'What you tell the visitor, in the chat language: one or two short sentences on '
                            . 'where you are taking them and what to do there.',
                    ],
                ]),
                'required' => ['reply'],
            ],
        ];
    }

    /** The part of the system prompt that says where the visitor is and what helps there. */
    public function describe(array $page, string $lang): string
    {
        $type = $page['type'] ?? null;
        if (!$type) {
            return '';
        }

        $where = match ($type) {
            'home' => 'the home page',
            'listing', 'map' => 'the property listing (search results) page' . ($type === 'map' ? ', map view' : ''),
            'commercial' => 'the commercial properties page',
            'property' => 'a property details page',
            'agents', 'agent' => 'the agents ' . ($type === 'agent' ? 'profile' : 'directory') . ' page',
            'agencies', 'agency' => 'the agencies ' . ($type === 'agency' ? 'profile' : 'directory') . ' page',
            'calculator' => 'a mortgage / property calculator page',
            'market_insights' => 'the market insights page',
            'compare' => 'the compare properties page',
            'blog' => 'a blog article',
            'contact' => 'the contact page',
            default => 'the website',
        };
        $text = " PAGE: the visitor is on {$where}" . (!empty($page['title']) ? " (\"{$page['title']}\")" : '') . '.';

        if (!empty($page['site_pages'])) {
            $text .= ' You are also the guide to this website and know all of it. Its pages: '
                . collect($page['site_pages'])->map(fn ($p) => "{$p['path']} = {$p['title']}" . (!empty($p['query'])
                    ? ' [options: ' . collect($p['query'])->map(fn ($v, $k) => $k . '=' . (is_array($v) ? implode('|', $v) : $v))->implode(', ') . ']' : ''))->implode('; ')
                . '. When the visitor wants to go somewhere or use something (e.g. "calculate my mortgage", "find an agent", '
                . '"list my property", "compare"), call open_page — do not just describe where it is. Visitors may be new to '
                . 'property websites: explain simply.';
        }
        if (!empty($page['sections'])) {
            $text .= ' On this page you can point at: '
                . collect($page['sections'])->map(fn ($s) => "{$s['key']} = {$s['label']}")->implode('; ')
                . '. When they ask where or how to do something here, call open_page with that section.';
        }

        if (($page['focus']['key'] ?? null) === 'property-worth') {
            $text .= ' The visitor opened this listing from its card asking whether it is worth buying. Give a short, honest '
                . 'verdict on THIS property from its facts only: price versus the market (the assessment, called an estimate), '
                . 'rental yield, buyer demand and its strongest features, then one or two things to check, and a next step '
                . '(book a viewing, ask the agent, see the mortgage estimate). Four or five short lines. Do not search for other properties.';
        } elseif (!empty($page['focus'])) {
            $text .= " The visitor asked from a helper opened right on one part of the page: {$page['focus']['key']}"
                . ($page['focus']['label'] !== '' ? " (\"{$page['focus']['label']}\")" : '')
                . '. Their question is most likely about that part — answer for it, in one to three short sentences. '
                . 'When they describe a property they want (area, bedrooms, bathrooms, budget, type), call search_properties '
                . 'straight away — the website fills in the filters and opens the results for them.';
        }

        if (!empty($page['filters'])) {
            $text .= ' The listing page currently shows these filters: ' . json_encode($page['filters'])
                . '. When they refine the search, call search_properties with the change — the listing page is updated to match.';
        }

        if ($type === 'property' && !empty($page['slug']) && ($facts = $this->propertyFacts($page['slug'], $lang))) {
            $text .= ' They are looking at THIS listing (when they say "this property", "it", "here", they mean it): '
                . json_encode($facts, JSON_UNESCAPED_UNICODE)
                . '. Answer questions about it from these facts only. `assessment` and `buyer_demand` are automated '
                . 'estimates from comparable listings and site activity — call them estimates. Point out what makes it '
                . 'attractive when it is true (below market price, good yield, high demand, features), and suggest a '
                . 'next step: book a viewing, ask the agent, see the mortgage estimate or compare similar listings. '
                . 'Only call search_properties when they ask for OTHER or similar properties.';
        }

        return $text;
    }

    /**
     * The facts the AI may use about one published listing — a compact view of the property page's own
     * data plus its market assessment and buyer-demand findings. Null when it isn't a published listing.
     */
    public function propertyFacts(string $slug, string $lang): ?array
    {
        $p = $this->pages->getPropertyDetail($lang, $slug);
        if (!$p) {
            return null;
        }

        $nearby = collect($p['nearby'] ?? [])->flatMap(fn ($group) => collect($group['places'] ?? [])->take(2)->map(fn ($place) => trim(
            ($place['name'] ?? '') . ' (' . ($group['label'] ?? '') . (isset($place['distance_km']) ? ', ' . $place['distance_km'] . ' km' : '') . ')'
        )))->take(10)->values()->all();

        return array_filter([
            'name' => $p['name'],
            'purpose' => $p['listing_type'] === 'rent' ? 'rent' : 'sale',
            'price_aed' => $p['price_value'],
            'rental_period' => $p['rental_period_label'] ?? null,
            'type' => $p['type'],
            'location' => $p['location'],
            'bedrooms' => $p['beds'],
            'bathrooms' => $p['baths'],
            'size_sqft' => $p['sqft'],
            'completion' => $p['completion_status_label'],
            'furnishing' => $p['furnishing'],
            'view' => $p['view'],
            'developer' => $p['developer'],
            'year_built' => $p['year_built'],
            'parking' => $p['parking'],
            'key_features' => array_slice($p['key_features'] ?? [], 0, 8),
            'amenities' => collect($p['amenities'] ?? [])->pluck('label')->take(12)->values()->all(),
            'nearby' => $nearby,
            'available' => ($p['availability']['immediate'] ?? false) ? 'immediately' : ($p['availability']['dates'] ?? null),
            'virtual_tour' => !empty($p['tours']) ? true : null,
            'description' => Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags((string) $p['description']))), 500),
            'assessment' => $this->assessment($slug),
            'buyer_demand' => $this->demandFindings($slug),
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** The Market & Investment panel's figures and automated verdict (PropertyInsightService), compact. */
    public function assessment(string $slug): ?array
    {
        $i = $this->insights->forSlug($slug);
        if (!$i) {
            return null;
        }
        $e = self::plausibleEstimates($i);
        if (!$e) {
            return null; // the figures don't add up (e.g. a mistyped price) — say nothing rather than nonsense
        }
        $signals = self::plausibleSignals($i['assessment']['signals'] ?? []);

        return array_filter([
            'verdict' => count($signals) === count($i['assessment']['signals'] ?? []) ? ($i['assessment']['headline']['key'] ?? null) : null,
            'signals' => collect($signals)->map(fn ($s) => "{$s['key']} ({$s['value']})")->all(),
            'estimated_market_value_aed' => ($i['purpose'] === 'sale' ? $e['value'] : null),
            'estimated_annual_rent_aed' => $i['purpose'] === 'sale' ? $e['annual_rent'] : $e['value'],
            'gross_yield_pct' => $e['gross_yield_pct'],
            // Worded, not a signed number — models misread "+4.7" as "below".
            'price_vs_market' => $e['price_vs_market_pct'] === null ? null : (abs($e['price_vs_market_pct']) < 1
                ? 'about the same as the estimated market value'
                : abs($e['price_vs_market_pct']) . '% ' . ($e['price_vs_market_pct'] < 0 ? 'BELOW' : 'ABOVE') . ' the estimated market value'),
            'price_per_sqft_change_1y_pct' => $e['growth_pct'],
            'based_on_listings' => $e['count'],
        ], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * The insight estimates the assistant may quote, or null when the listing's own figures can't be
     * right (a price of a few dirhams makes a "yield" of thousands of percent). Outside these bounds an
     * estimate is dropped: gross yield 0–20 %, price vs market ±60 %, yearly growth ±50 %.
     */
    public static function plausibleEstimates(array $insights): ?array
    {
        $e = $insights['estimates'] ?? [];
        $yield = $e['gross_yield']['pct'] ?? null;
        $vsMarket = isset($e['price_ratio']['ratio']) ? round(($e['price_ratio']['ratio'] - 1) * 100, 1) : null;
        $growth = $e['growth']['pct'] ?? null;
        if (($yield !== null && $yield > 20) || ($vsMarket !== null && abs($vsMarket) > 60)) {
            return null;
        }

        return [
            'value' => $e['value']['amount'] ?? null,
            'annual_rent' => $e['annual_rent']['amount'] ?? null,
            'gross_yield_pct' => $yield,
            'price_vs_market_pct' => $vsMarket,
            'growth_pct' => $growth !== null && abs($growth) <= 50 ? $growth : null,
            'count' => $e['value']['count'] ?? null,
        ];
    }

    /** Assessment signals whose value is believable (same bounds as plausibleEstimates()). */
    public static function plausibleSignals(array $signals): array
    {
        $max = ['high_yield' => 20, 'steady_yield' => 20, 'low_yield' => 20, 'strong_growth' => 50, 'falling_prices' => 50];

        return array_values(array_filter($signals, fn ($s) => abs((float) ($s['value'] ?? 0)) <= ($max[$s['key']] ?? 60)));
    }

    /** Buyer Demand's key findings (MarketDemandService) as short key/value strings. */
    public function demandFindings(string $slug): ?array
    {
        $d = $this->demand->forSlug($slug);
        if (!($d['available'] ?? false)) {
            return null;
        }

        return array_filter([
            'area' => $d['area']['name'] ?? null,
            'demand_level' => $d['segment']['level']['key'] ?? ($d['area_demand']['level']['key'] ?? null),
            // e.g. "segment_searches_up: value=35", "band_underserved: range=1000000-2000000, demand=30, supply=12".
            'findings' => collect($d['insights'] ?? [])->take(5)->map(fn ($f) => $f['key'] . ': ' . collect($f)->except(['key', 'tone'])
                ->map(fn ($v, $k) => $k . '=' . (is_array($v) ? ($k === 'label' ? ($v['en'] ?? reset($v)) : implode('-', array_map('strval', $v))) : $v))
                ->implode(', '))->all(),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** The listing page's filters as search_properties arguments — the reverse of listingQuery(). */
    public static function briefFromListing(array $filters): array
    {
        $brief = [];
        if (in_array($filters['listing_type'] ?? null, ['sale', 'rent', 'off_plan'], true)) {
            $brief['category'] = $filters['listing_type'];
        } elseif (($filters['completion_status'] ?? null) === 'off_plan') {
            $brief['category'] = 'off_plan';
        }
        if ($location = $filters['location'] ?? $filters['community'] ?? $filters['city'] ?? null) {
            $brief['location'] = $location;
        }
        foreach (['property_type', 'bedrooms', 'bathrooms', 'min_price', 'max_price'] as $key) {
            if (isset($filters[$key])) {
                $brief[$key] = in_array($key, ['min_price', 'max_price'], true) ? (float) $filters[$key] : $filters[$key];
            }
        }
        if (isset($filters['min_sqft'])) {
            $brief['min_area'] = (float) $filters['min_sqft'];
        }
        if (in_array($filters['furnishing'] ?? null, ['furnished', 'unfurnished'], true)) {
            $brief['furnished'] = $filters['furnishing'] === 'furnished';
        }

        return $brief;
    }

    /** The buyer's brief as the listing page's own URL filters (PropertiesDubai.vue readQuery()). */
    public static function listingQuery(array $brief): array
    {
        $query = [];
        if (in_array($brief['category'] ?? null, ['sale', 'rent'], true)) {
            $query['listing_type'] = $brief['category'];
        } elseif (($brief['category'] ?? null) === 'off_plan') {
            $query['completion_status'] = 'off_plan';
        }
        foreach (['location', 'property_type', 'bedrooms', 'bathrooms'] as $key) {
            if (!empty($brief[$key])) {
                $query[$key] = (string) $brief[$key];
            }
        }
        foreach (['min_price' => 'min_price', 'max_price' => 'max_price', 'min_area' => 'min_sqft'] as $from => $to) {
            if (!empty($brief[$from])) {
                $query[$to] = (string) (int) $brief[$from];
            }
        }
        if (is_bool($brief['furnished'] ?? null)) {
            $query['furnishing'] = $brief['furnished'] ? 'furnished' : 'unfurnished';
        }

        return $query;
    }

    /** The page's own filters that hold one requirement. "Ready" is not one the chat can ask for, so it isn't the purpose's. */
    private static function heldBy(string $requirement, array $filters): array
    {
        $held = array_intersect_key($filters, array_flip(self::REQUIREMENT_KEYS[$requirement]));
        if (($held['completion_status'] ?? 'off_plan') !== 'off_plan') {
            unset($held['completion_status']);
        }

        return $held;
    }

    /** The earlier brief without what the listing page now shows its own value for (also a value the brief can't hold, e.g. two bedroom counts). */
    public static function withoutShown(array $brief, array $filters): array
    {
        $brief = array_filter($brief, fn ($key) => !isset(self::REQUIREMENT_KEYS[$key]) || !self::heldBy($key, $filters), ARRAY_FILTER_USE_KEY);
        if (isset($filters['completion_status']) && $filters['completion_status'] !== 'off_plan' && ($brief['category'] ?? null) === 'off_plan') {
            unset($brief['category']);
        }

        return $brief;
    }

    /**
     * listingQuery() for a listing page that already has filters: only what this turn changed or dropped is
     * rewritten, every other filter keeps the page's own key and value (?community=, two bedroom counts …).
     *
     * @param array $brief   the search after this turn
     * @param array $shown   what the page showed, as (cleaned) requirements
     * @param array $args    this turn's raw search_properties arguments
     * @param array $dropped requirements they no longer have, as keys
     */
    public static function updatedQuery(array $brief, array $filters, array $shown, array $args, array $dropped): array
    {
        $query = [];
        foreach (array_keys(self::REQUIREMENT_KEYS) as $key) {
            $held = self::heldBy($key, $filters);
            $same = is_string($brief[$key] ?? null) && is_string($shown[$key] ?? null)
                ? mb_strtolower($brief[$key]) === mb_strtolower($shown[$key])
                : ($brief[$key] ?? null) === ($shown[$key] ?? null);
            // 6 on the page and "5 or more" asked for are the same requirement (5+) but not the same filter.
            if (in_array($key, ['bedrooms', 'bathrooms'], true) && is_scalar($args[$key] ?? null) && isset($brief[$key])) {
                $same = $same && (string) $args[$key] === ($held[$key] ?? null);
            }
            $query += $held && $same && !isset($dropped[$key]) ? $held : self::listingQuery(array_intersect_key($brief, [$key => true]));
        }

        return $query;
    }

    /** Filters the visitor set on the page that stay there but aren't part of the chat's search, for the AI to mention. */
    public static function keptFilters(array $page, array $brief, array $query): array
    {
        $filters = $page['filters'] ?? [];
        $kept = array_diff_assoc($query, self::listingQuery($brief));
        if (isset($brief['location'])) {
            $kept = array_diff_key($kept, array_flip(self::REQUIREMENT_KEYS['location']));
        }
        $kept += array_intersect_key($filters, ['category' => true]);
        if (isset($filters['completion_status']) && $filters['completion_status'] !== 'off_plan' && !isset($query['completion_status'])) {
            $kept['completion_status'] = $filters['completion_status'];
        }
        if (isset($filters['max_sqft']) && (float) $filters['max_sqft'] >= (float) ($query['min_sqft'] ?? 0)) {
            $kept['max_sqft'] = $filters['max_sqft'];
        }

        return [...array_map(fn ($k) => "{$k}={$kept[$k]}", array_keys($kept)), ...($page['other_filters'] ?? [])];
    }
}
