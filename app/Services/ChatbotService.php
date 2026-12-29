<?php

namespace App\Services;

use App\Models\FilterValue;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\PageContext;
use App\Services\Chatbot\PropertyMatcher;
use Illuminate\Support\Facades\Cache;

/**
 * Grounds the AI's replies in this site's own property data via function-calling: the model
 * never gets to invent a listing — it can only call `search_properties`, and can only talk about
 * whatever that returns. Which actual AI provider runs the two model round-trips is swappable
 * (see CHATBOT_PROVIDER in .env + AppServiceProvider's ChatbotProvider binding) — this class
 * owns everything that must stay identical regardless of provider: running the search, arg
 * sanitization, and the system prompt.
 *
 * The function's arguments double as the buyer's brief: whatever the visitor describes ("2 beds
 * in Abu Dhabi near schools, rental income, 20-minute commute") is captured, merged with what
 * they said earlier in the conversation, saved on it (Api\ChatbotController) and used to rank
 * listings by how well they fit (PropertyMatcher) rather than only filter them.
 */
class ChatbotService
{
    /** Listing category values — PropertyMatcher's own filter logic, not admin-editable data. */
    private const CATEGORY_VALUES = ['sale', 'rent', 'off_plan'];

    private const ROOM_VALUES = ['studio', '1', '2', '3', '4', '5+'];

    private const PURPOSE_VALUES = ['live', 'invest'];

    private const FINANCING_VALUES = ['cash', 'mortgage'];

    /** Captured requirements the buyer can take back (search_properties `clear`). */
    private const CLEARABLE = ['location', 'property_type', 'category', 'bedrooms', 'bathrooms', 'min_price', 'max_price', 'min_area', 'max_area', 'nearby',
        'places', 'keywords', 'furnished', 'purpose', 'financing', 'max_service_charge', 'commute', 'notes'];

    public function __construct(
        private readonly PropertyMatcher $matcher,
        private readonly ChatbotProvider $provider,
        private readonly PageContext $pageContext,
    ) {
    }

    /**
     * @param  array<int, array{role: string, text: string}>  $history  prior visible turns only —
     *         function-call/response turns are reconstructed fresh below, never carried by the client.
     * @param  array  $brief  the buyer's brief captured so far in this conversation
     * @param  string  $lang  language of the listing content on the result cards (a site language)
     * @param  string|null  $language  the chat language the visitor picked — see self::language()
     * @param  array  $page  where the visitor is on the site (PageContext::sanitize())
     * @return array{reply: string, properties: array, pagination: ?array, requirements: array, error: bool, listing_query: ?array, clear_listing?: bool, remove_filters?: array, open_listing: bool}
     */
    public function reply(string $message, array $history, string $lang, array $brief = [], ?string $language = null, array $page = []): array
    {
        $language = self::language($language);
        // Filters they removed on the listing page by hand don't come back with the next search.
        $earlier = $brief;
        $brief = array_diff_key($brief, array_flip($page['removed'] ?? []));

        if (!$this->provider->isConfigured()) {
            return $this->fallback(self::text($language, 'unavailable'), $brief, $language);
        }

        // On the listing page its current filters are the latest state (they may have changed them by
        // hand since), so they go over the earlier brief.
        $filters = $page['filters'] ?? [];
        $shown = $this->sanitizeArgs(PageContext::briefFromListing($filters));
        $before = self::mergeBrief(PageContext::withoutShown($brief, $filters), $shown);

        $tools = array_values(array_filter([$this->searchPropertiesDeclaration(), PageContext::openPageDeclaration($page)]));
        // The model tends to answer in the language the visitor typed in (often half-mixed with English),
        // whatever the system instruction says — so the picked language is restated right next to the
        // message. Only the model sees this note; the saved transcript keeps the visitor's own words.
        $languageName = config("chatbot.languages.{$language}.name");
        $forModel = $message . "\n\n[Reply only in {$languageName}, whatever language this message is in. Do not mix in other languages.]";
        $first = $this->provider->firstTurn($this->systemInstruction($before, $language, $page, $lang, (bool) $history), $history, $forModel, $tools);
        if ($first === null) {
            return $this->fallback(null, $brief, $language);
        }

        if ($first['functionCall'] === null) {
            return [
                'reply' => $first['text'] ?? self::text($language, 'error'),
                'properties' => [],
                'pagination' => null,
                'requirements' => $brief,
                'error' => false,
                'listing_query' => null,
                'open_listing' => false,
            ];
        }

        $args = is_array($first['functionCall']['args'] ?? null) ? $first['functionCall']['args'] : [];

        // Website guide: open a page / point at part of this one. The widget does it; no second model turn.
        if (($first['functionCall']['name'] ?? null) === 'open_page') {
            return $this->openPage($args, $page, $brief, $language);
        }

        // They asked to see it on the search page ("apply", "show me all", "take me there").
        // Asked from the on-page spot helper: they want it done there and then — the results open.
        $openListing = ($args['show_on_listing_page'] ?? false) === true
            || (!empty($page['focus']) && $page['focus']['key'] !== 'property-worth');

        // New details add to / replace what was captured earlier; anything not mentioned again is kept.
        $asked = $this->sanitizeArgs($args);
        // Requirements they no longer have ("any budget", "location doesn't matter"). The AI often sends the
        // old value along with the clear: that is still a removal, only a different value is a change.
        $dropped = array_flip(array_filter(is_array($args['clear'] ?? null) ? $args['clear'] : [], 'is_string'));
        $old = $before + $earlier;
        $asked = array_filter($asked, fn ($value, $key) => !isset($dropped[$key], $old[$key])
            || !$this->sameRequirement($key, $value, $old[$key]), ARRAY_FILTER_USE_BOTH);
        $dropped = array_diff_key($dropped, $asked);
        $clearedHere = array_diff_key($dropped, PageContext::withoutShown($dropped, $filters)); // the ones the listing page shows
        $brief = array_diff_key(self::mergeBrief($before, $asked), $dropped);
        $onListing = in_array($page['type'] ?? null, ['listing', 'map'], true);
        $listingQuery = PageContext::updatedQuery($brief, $filters, $shown, $args, $dropped);
        // The page's maximum size isn't part of the chat's search, but it can be taken off the page.
        $removeFilters = $onListing && isset($dropped['max_area'], $filters['max_sqft']) ? ['max_sqft'] : [];
        $kept = PageContext::keptFilters(['filters' => array_diff_key($filters, array_flip($removeFilters))] + $page, $brief, $listingQuery);
        $result = $this->matcher->match($brief, $lang, PropertyMatcher::nearbyLabels($lang));
        $properties = $result['properties'];

        $replyText = $this->provider->secondTurn($first['state'], [
            'buyer_brief' => $brief,
            // Really taken out of the search by this turn's `clear` (a value sent next to it wasn't used).
            'removed_requirements' => [...array_keys(array_intersect_key($dropped, $before + $clearedHere)), ...($removeFilters ? ['max_area'] : [])],
            // Ranked best match first; `match.score` is 0-100 (null when the brief has nothing to score).
            'properties' => array_map(fn ($card) => array_intersect_key($card, array_flip(['name', 'location', 'price', 'beds', 'baths', 'area', 'type', 'purpose_badge', 'match'])), $properties),
            'listings_considered' => $result['total'],
            // Requirements dropped to find any listing at all — these are the closest, not exact matches.
            'relaxed_requirements' => $result['relaxed'],
            // Landmarks the named places were matched to (distances in match.reasons are from these).
            'places_matched' => $result['places_found'],
            'not_in_listing_data' => array_values(array_intersect(['max_service_charge', 'commute'], array_keys($brief))),
            // The widget filters the listing page to this search — the reply can say so in a few words.
            'listing_page' => $openListing || $onListing
                ? 'The website listing page is now filtered to this search.' . ($kept
                    ? ' It also keeps other filters the visitor set there: ' . implode(', ', $kept) . '. This search did not use those, so the page '
                        . 'can show fewer homes than listings_considered — say so in a few words. Do not say they were removed; to drop one, the visitor clears it on the page.'
                    : '')
                    . ($onListing && isset($page['scope']) ? ' ' . PageContext::SCOPES[$page['scope']] . ' listings_considered counts the '
                        . 'homes on the whole website, so this page can show fewer — always say so in a few words when you give a number.' : '') : null,
        ]);

        return [
            'reply' => $replyText ?? self::text($language, $properties ? 'matches' : 'no_matches'),
            'properties' => $properties,
            'pagination' => ['current_page' => 1, 'last_page' => 1, 'total' => count($properties)],
            'requirements' => $brief,
            'error' => false,
            // The same search as listing-page filters: the widget applies them there (always when the
            // visitor is on that page; elsewhere when they asked, or from the "See all" button).
            'listing_query' => $listingQuery ?: null,
            // They dropped the last filter the listing page shows: its URL is cleared too, or the filter comes back with the next message.
            'clear_listing' => !$listingQuery && $onListing && $clearedHere,
            'remove_filters' => $removeFilters,
            'open_listing' => $openListing,
            'total' => $result['total'],
        ];
    }

    /** The open_page call as the reply's `navigate` action — only to a page / section the widget offered. */
    private function openPage(array $args, array $page, array $brief, string $language): array
    {
        $target = collect($page['site_pages'] ?? [])->firstWhere('path', $args['path'] ?? null);
        $path = $target['path'] ?? null;
        // e.g. sign up opened on its agent tab — only options that page declares.
        $query = $path && !empty($target['query']) && is_string($args['query'] ?? null) ? PageContext::allowedQuery($args['query'], $target['query']) : [];
        $section = !$path && in_array($args['section'] ?? null, array_column($page['sections'] ?? [], 'key'), true) ? $args['section'] : null;
        $reply = is_string($args['reply'] ?? null) && trim($args['reply']) !== '' ? mb_substr(trim($args['reply']), 0, 500) : null;

        return [
            'reply' => $reply ?? self::text($language, 'error'),
            'properties' => [],
            'pagination' => null,
            'requirements' => $brief,
            'error' => false,
            'listing_query' => null,
            'open_listing' => false,
            'navigate' => $path || $section ? array_filter(['path' => $path, 'section' => $section, 'query' => $query ?: null]) : null,
        ];
    }

    /** Newer details over older ones; an older price limit that contradicts a newer one ("2-3M", then "under 1.5M") goes. */
    private static function mergeBrief(array $older, array $newer): array
    {
        $brief = array_merge($older, $newer);
        if (!empty($brief['min_price']) && !empty($brief['max_price']) && $brief['min_price'] > $brief['max_price']) {
            unset($brief[isset($newer['min_price']) && !isset($newer['max_price']) ? 'max_price' : 'min_price']);
        }

        return $brief;
    }

    /** The same wish, maybe in other words ("Marina" for "Dubai Marina")? Both values are sanitizeArgs() ones. */
    private function sameRequirement(string $key, mixed $a, mixed $b): bool
    {
        return match (true) {
            $key === 'location' => $this->matcher->sameLocation($a, $b),
            is_array($a) => !array_diff($a, $b) && !array_diff($b, $a),
            is_string($a) => mb_strtolower($a) === mb_strtolower($b),
            default => $a === $b,
        };
    }

    /** Unknown keys dropped, out-of-enum / non-positive values treated as "not given" — degrades
     *  to a broader search instead of failing the whole turn on a malformed function-call arg. */
    private function sanitizeArgs(array $args): array
    {
        $clean = [];
        foreach (['location', 'commute', 'notes'] as $key) {
            if (!empty($args[$key]) && is_string($args[$key])) {
                $clean[$key] = mb_substr(trim($args[$key]), 0, 255);
            }
        }
        $enums = [
            'property_type' => $this->propertyTypeValues(),
            'category' => self::CATEGORY_VALUES,
            'bedrooms' => self::ROOM_VALUES,
            'bathrooms' => self::ROOM_VALUES,
            'purpose' => self::PURPOSE_VALUES,
            'financing' => self::FINANCING_VALUES,
        ];
        foreach ($enums as $key => $values) {
            // Some models send 2 rather than "2" for bedrooms.
            $value = is_int($args[$key] ?? null) ? (string) $args[$key] : ($args[$key] ?? null);
            // ...or "5"/"6" rather than "5+", "0" rather than "studio".
            if ($values === self::ROOM_VALUES && is_numeric($value)) {
                $value = (int) $value >= 5 ? '5+' : ((int) $value === 0 ? 'studio' : (string) (int) $value);
            }
            if (in_array($value, $values, true)) {
                $clean[$key] = $value;
            }
        }
        foreach (['min_price', 'max_price', 'min_area', 'max_service_charge'] as $key) {
            if (is_numeric($args[$key] ?? null) && $args[$key] > 0) {
                $clean[$key] = (float) $args[$key];
            }
        }
        if (!empty($clean['min_price']) && !empty($clean['max_price']) && $clean['min_price'] > $clean['max_price']) {
            unset($clean['min_price']);
        }
        if (is_bool($args['furnished'] ?? null)) {
            $clean['furnished'] = $args['furnished'];
        }
        foreach (['places', 'keywords'] as $key) {
            if (is_array($args[$key] ?? null)) {
                $terms = array_values(array_unique(array_filter(array_map(
                    fn ($t) => is_string($t) ? mb_substr(trim($t), 0, 80) : '',
                    $args[$key]
                ))));
                if ($terms) {
                    $clean[$key] = array_slice($terms, 0, 5);
                }
            }
        }
        if (is_array($args['nearby'] ?? null)) {
            $nearby = array_values(array_unique(array_intersect($args['nearby'], array_keys(PropertyMatcher::nearbyLabels('en')))));
            if ($nearby) {
                $clean['nearby'] = $nearby;
            }
        }

        return $clean;
    }

    /** Admin-editable data (Filter/FilterValue, same source PropertyFilterController reads) —
     *  cached so a newly-added property type shows up here without a deploy. */
    private function propertyTypeValues(): array
    {
        return Cache::remember('chatbot:property-type-enum', 3600, fn () => FilterValue::query()
            ->whereHas('filter', fn ($q) => $q->where('key', 'property_type'))
            ->active()
            ->pluck('value')
            ->all());
    }

    /** The real location names (from the listings + Master data, never a hand-kept list) for the
     *  AI to map the buyer's words onto; capped so a huge list can't bloat every request — past
     *  that, PropertyMatcher's own matching (short forms, typos) still resolves them. */
    private function locationHint(): string
    {
        $names = PropertyMatcher::knownLocations('en');

        return count($names) <= 400 ? implode(', ', $names) : "e.g. 'Dubai Marina', 'Jumeirah Village Circle', 'Abu Dhabi'";
    }

    /** The site's own name for off-plan in the chat language (Master data › Completion Status). */
    private function offPlanLabel(string $language): string
    {
        return Cache::remember("chatbot:off-plan-label:{$language}", 3600, fn () => FilterValue::query()
            ->whereHas('filter', fn ($q) => $q->where('key', 'completion_status'))
            ->where('value', 'off_plan')
            ->first()?->getTranslation('label', $language) ?: 'Off-Plan');
    }

    private function searchPropertiesDeclaration(): array
    {
        return [
            'name' => 'search_properties',
            'description' => 'Searches MW Realty\'s live property listings and ranks them against the buyer\'s brief. '
                . 'Always call this before describing any specific property to a user. Fill in EVERY detail the buyer '
                . 'has given about what they want — it is also saved as their requirements for the agent. Returns only '
                . 'real, currently active listings, best match first — never fabricate results.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'location' => [
                        'type' => 'STRING',
                        'description' => "Community/city/area name only. Short forms, nicknames and misspellings are fine, but when the "
                            . 'buyer means one of the locations we have listings in, pass that exact name: ' . $this->locationHint()
                            . '. A clinic, school, mall or building name goes in `places`, not here.',
                    ],
                    'property_type' => [
                        'type' => 'STRING',
                        'enum' => $this->propertyTypeValues(),
                        'description' => 'Exact property type.',
                    ],
                    'category' => [
                        'type' => 'STRING',
                        'enum' => self::CATEGORY_VALUES,
                        'description' => "'sale' (buy) or 'rent' for listing type, or 'off_plan' for under-construction properties.",
                    ],
                    'bedrooms' => [
                        'type' => 'STRING',
                        'enum' => self::ROOM_VALUES,
                        'description' => "Bedroom count, 'studio' for 0-bedroom, or '5+' for 5 or more.",
                    ],
                    'bathrooms' => [
                        'type' => 'STRING',
                        'enum' => self::ROOM_VALUES,
                        'description' => "Minimum bathroom count, or '5+' for 5 or more.",
                    ],
                    'min_price' => [
                        'type' => 'NUMBER',
                        'description' => 'Lowest price in AED (total price to buy, or yearly rent). Convert "1.5M" to 1500000.',
                    ],
                    'max_price' => [
                        'type' => 'NUMBER',
                        'description' => 'Budget — highest price in AED (total price to buy, or yearly rent). Convert "2M" to 2000000.',
                    ],
                    'min_area' => [
                        'type' => 'NUMBER',
                        'description' => 'Minimum size in square feet.',
                    ],
                    'nearby' => [
                        'type' => 'ARRAY',
                        // An empty enum is rejected by the APIs — only before any nearby type is set up.
                        'items' => array_filter(['type' => 'STRING', 'enum' => array_keys(PropertyMatcher::nearbyLabels('en')) ?: null]),
                        'description' => "TYPES of place the buyer wants close by, e.g. 'near schools' => ['school'], 'close to the metro' => ['metro_station']. For a specific named place use `places` instead.",
                    ],
                    'places' => [
                        'type' => 'ARRAY',
                        'items' => ['type' => 'STRING'],
                        'description' => "Specific NAMED places, buildings or landmarks the buyer wants to be near, as they named them, e.g. "
                            . "'near Aster Clinic in JVC' => ['Aster Clinic JVC'], 'close to Dubai Mall' => ['Dubai Mall'], "
                            . "'walking distance to GEMS Wellington' => ['GEMS Wellington']. Returns listings that have the place on their "
                            . "Location & Nearby list; only when none do, listings within a few km. "
                            . 'Never put these in `location`.',
                    ],
                    'keywords' => [
                        'type' => 'ARRAY',
                        'items' => ['type' => 'STRING'],
                        'description' => "Short features / words to look for in the listing text, e.g. ['sea view', 'private pool', 'maid room', 'balcony', 'pet friendly'].",
                    ],
                    'furnished' => [
                        'type' => 'BOOLEAN',
                        'description' => 'true if they want it furnished, false if unfurnished. Leave out if not mentioned.',
                    ],
                    'purpose' => [
                        'type' => 'STRING',
                        'enum' => self::PURPOSE_VALUES,
                        'description' => "'invest' when they want rental income / an investment / ROI, 'live' when it is their own home.",
                    ],
                    'financing' => [
                        'type' => 'STRING',
                        'enum' => self::FINANCING_VALUES,
                        'description' => "How they'll pay, if mentioned: 'cash' or 'mortgage'.",
                    ],
                    'max_service_charge' => [
                        'type' => 'NUMBER',
                        'description' => "Highest yearly service charge in AED they'd accept, if mentioned.",
                    ],
                    'commute' => [
                        'type' => 'STRING',
                        'description' => "Commute wish in their words, e.g. '20 minutes to Downtown Dubai'.",
                    ],
                    'notes' => [
                        'type' => 'STRING',
                        'description' => 'Any other wish not covered above (lifestyle, view, pets, quiet area, …), short.',
                    ],
                    'clear' => [
                        'type' => 'ARRAY',
                        'items' => ['type' => 'STRING', 'enum' => self::CLEARABLE],
                        'description' => 'Earlier requirements the buyer has now dropped, e.g. "any budget is fine" => [\'min_price\', \'max_price\'], '
                            . '"location doesn\'t matter" => [\'location\']. Leave the old value out of the other fields. '
                            . 'Not for ones they only changed. \'max_area\' takes the maximum size (max_sqft) off the listing page.',
                    ],
                    'show_on_listing_page' => [
                        'type' => 'BOOLEAN',
                        'description' => 'true when the visitor asks to see the results on the website search / listing page — '
                            . "e.g. 'apply these filters', 'show me all of them', 'open the listings', 'take me there', 'filter the page'. "
                            . 'Otherwise leave it out.',
                    ],
                ],
                'required' => [],
            ],
        ];
    }

    /** A chat language from config('chatbot.languages'); anything else falls back to the default. */
    public static function language(?string $code): string
    {
        $code = strtolower((string) $code);

        return config("chatbot.languages.{$code}") ? $code : config('chatbot.default_language');
    }

    /** One of the fixed lines (`strings`) in the chat language, English when it's missing there. */
    public static function text(string $language, string $key): string
    {
        return config("chatbot.languages.{$language}.strings.{$key}")
            ?? config("chatbot.languages.en.strings.{$key}", '');
    }

    /**
     * The picker's list: code, English and native name, text direction, speech locale and the
     * widget's fixed lines (welcome with the persona name filled in, placeholder, switch offer …).
     */
    public static function languages(): array
    {
        $name = config('chatbot.persona_name');

        return collect(config('chatbot.languages'))->map(fn ($l, $code) => [
            'code' => $code,
            'name' => $l['name'],
            'native' => $l['native'],
            'dir' => $l['dir'],
            'speech' => $l['speech'],
            'strings' => array_merge(
                array_intersect_key($l['strings'], array_flip(['welcome', 'placeholder', 'switch_offer', 'switched', 'error'])),
                ['welcome' => str_replace('{name}', $name, $l['strings']['welcome'])],
            ),
        ])->values()->all();
    }

    private function systemInstruction(array $brief, string $language, array $page = [], string $lang = 'en', bool $searchedBefore = false): string
    {
        $name = config('chatbot.persona_name');
        $languageName = config("chatbot.languages.{$language}.name");

        return "You are {$name}, MW Realty's property search assistant and website guide. You can search listings, "
            . 'apply the search to the website listing page for them (search_properties with show_on_listing_page) and '
            . 'explain the property they are looking at. Buyers describe what they want '
            . 'in their own words — budget, location, lifestyle, schools, commute, financing, investment goals. '
            . 'You must NEVER invent, estimate, or guess property details (price, location, bedrooms, '
            . 'availability). The only properties you may describe are ones returned by the search_properties '
            . "function in this conversation. If you haven't called it yet for the user's request, call it "
            . 'before answering, passing every requirement they have described. Results come ranked with a '
            . 'match score and reasons — explain briefly why the top ones fit and mention any important miss. '
            . 'Service charge and commute time are not in the listing data: never claim a property meets them; '
            . 'say the agent can confirm. Buyers may ask for anything — a named clinic, school, mall or building, '
            . 'a view, a feature: always search with it (named places in `places`, features in `keywords`) and show '
            . 'the related listings it returns, closest first. When the result lists `relaxed_requirements`, no listing '
            . 'met all requirements: say so in one short sentence, then present the returned listings as the closest '
            . 'options and name what differs (e.g. 2 bedrooms instead of 1, 1.8 km from the clinic). Only when no '
            . 'properties come back at all, say no matches were found and suggest which requirement to relax — never '
            . 'suggest specific alternative properties from memory. Keep replies to 2-3 sentences; the actual property cards are rendered separately by '
            . "the app, so don't repeat every field for every result in prose."
            . ' Base every fact on the listing data the search returns and say so when something is an estimate or '
            . 'not in the data. You are not a lawyer, financial adviser or licensed real-estate broker: for legal, tax, '
            . 'visa or financing decisions, give general information only and suggest the buyer confirm with a '
            . 'qualified professional or the listing\'s licensed agency.'
            . ' TERMS: read property words in their UAE real-estate sense, in any language or spelling, not word by word. '
            . "Off-plan (on this website: \"{$this->offPlanLabel($language)}\") means buying a property from the developer before "
            . 'its construction is complete. Its Arabic name literally says "on the map", but buying "on the map" is off-plan '
            . 'buying, never choosing a unit by its position on a map — only talk about the website map when they clearly ask to '
            . 'view or browse a map. When they ask what a term means, explain it directly; no search is needed for that.'
            . " LANGUAGE: the visitor chose {$languageName}. Write every reply entirely in {$languageName}, in a warm, "
            . "natural tone that suits {$languageName} speakers — even when they write in another language, when earlier "
            . 'messages in this conversation are in another language, or when listing data is in English. Understand '
            . "messages in any language, but never answer in the language they wrote in unless it is {$languageName}. "
            . 'Never mix languages in one reply'
            . ($language !== 'en' ? ": no English words such as bedroom, villa, budget, off-plan or listing page — use the normal {$languageName} words" : '')
            . '. Keep only property names, community names and amounts as they are. Always call '
            . 'search_properties with English values (locations as written in the listings, e.g. "Dubai Marina").'
            . ($brief ? ' The buyer\'s requirements captured so far in this conversation: ' . json_encode($brief)
                . '. When they refine or add something, search again — earlier requirements are kept automatically; list the ones they dropped in `clear`.' : '')
            . ($searchedBefore ? ' A requirement of an earlier search that is no longer captured'
                . ($brief ? '' : ' (now none are)') . ' was removed by the buyer: do not send it again unless they ask for it again.' : '')
            . $this->pageContext->describe($page, $lang);
    }

    private function fallback(?string $message, array $brief, string $language): array
    {
        return [
            'reply' => $message ?? self::text($language, 'error'),
            'properties' => [],
            'pagination' => null,
            'requirements' => $brief,
            'error' => true,
            'listing_query' => null,
            'open_listing' => false,
        ];
    }
}
