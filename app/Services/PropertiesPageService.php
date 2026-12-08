<?php

namespace App\Services;

use App\Models\Property;
use App\Support\LocationFilter;
use App\Support\MapsPropertyCards;
use App\Support\SeoMeta;
use Illuminate\Support\Facades\Cache;

/** Builds the payload for the /properties listing page (all active properties, not restricted to any type). */
class PropertiesPageService
{
    use MapsPropertyCards;

    private const CACHE_TTL = 180; // seconds

    public function getListingData(
        string $lang,
        ?string $location = null,
        ?string $propertyType = null,
        ?string $category = null,
        ?string $bedrooms = null,
        ?string $bathrooms = null,
        int $page = 1,
        int $perPage = 12,
        array $refine = [],
    ): array {
        // Location/type/category/bedrooms/bathrooms filtering and pagination all run in the same
        // database query — not as a client-side filter of one already-fetched page — same
        // reasoning as CommercialPageService::getListingData().
        // $refine carries the listing page's extra filters: completion (ready|off_plan), sort,
        // min_price/max_price, min_area/max_area, amenities[] and floor_plans.
        $refine = $this->normaliseRefine($refine);
        $cacheKey = "properties-listing:{$lang}:{$page}:{$perPage}:"
            . ($location ?: 'all') . ':' . ($propertyType ?: 'all') . ':' . ($category ?: 'all')
            . ':' . ($bedrooms ?: 'any') . ':' . ($bathrooms ?: 'any') . ':' . md5(json_encode($refine))
            // Marketing list edits (add / remove / reorder) show straight away, not after the TTL.
            . ($refine['marketing'] ? ':' . \App\Models\MarketingProperty::max('updated_at') . ':' . \App\Models\MarketingProperty::count()
                . ':' . \App\Models\CmsKit\SectionLabel::where('section_key', 'home-realty-property')->value('updated_at') : '');

        $data = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($lang, $location, $propertyType, $category, $bedrooms, $bathrooms, $page, $perPage, $refine) {
            // /premium-properties: every featured ("premium") listing, residential and commercial.
            // Otherwise /properties: commercial-menu listings live on /commercial only.
            // /marketing-properties: Super Admin's hand-picked list (residential + commercial).
            $query = match (true) {
                $refine['marketing'] => Property::where('status', true)->marketing(),
                $refine['premium'] => Property::where('status', true)->where('featured', true),
                // View all from an agent / agency profile: all their listings, as on that profile.
                $refine['agent'] || $refine['agency'] => Property::where('status', true),
                default => Property::where('status', true)->residential(),
            };
            $this->applyFilters($query, $location, $propertyType, $category, $bedrooms, $bathrooms, $refine);
            $paginator = $query->withWalkthroughFlag()->paginate($perPage, ['*'], 'page', $page);

            return [
                'properties' => collect($paginator->items())->map(fn ($p) => $this->mapProperty($p, $lang))->values(),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'total' => $paginator->total(),
                ],
                'seo' => SeoMeta::forStaticPage($refine['marketing'] ? 'marketing-properties' : ($refine['premium'] ? 'premium-properties' : 'properties'), $lang),
                // The view-all page's heading / intro come from the same CMS section as the home
                // "Realty Property" block (Common Titles › Realty Property).
                'section' => $refine['marketing'] ? $this->marketingSection($lang) : null,
                // Heading / chip for ?agent= / ?agency= ("Properties by …").
                'owner' => $this->ownerFilterLabel($refine),
            ];
        });

        // Recommended order is shuffled for variety — except the Marketing list, which keeps the
        // order Super Admin arranged.
        if ($refine['sort'] === 'default' && !$refine['marketing']) {
            $data['properties'] = collect($data['properties'])->shuffle()->values()->all();
        }

        return $data;
    }

    /** Common Titles › Realty Property, as shown above the home section it heads. */
    private function marketingSection(string $lang): ?array
    {
        $section = \App\Models\CmsKit\SectionLabel::where('section_key', 'home-realty-property')->where('status', true)->first();

        return $section ? [
            'eyebrow' => $section->getTranslation('title_1', $lang),
            'title' => $section->getTranslation('title_2', $lang),
            'description' => $section->getTranslation('description', $lang),
        ] : null;
    }

    /**
     * Applies every listing filter plus the sort to a base query. Shared with /commercial
     * (CommercialPageService), so both pages filter the same way. $refine must already be normalised.
     */
    public function applyFilters($query, ?string $location, ?string $propertyType, ?string $category, ?string $bedrooms, ?string $bathrooms, array $refine): void
    {
        // city/community come from a picked autocomplete suggestion; $location is free text.
        LocationFilter::apply($query, $refine['city'], $refine['community'], $location);
        $query
            // Checkbox filters send several values comma-separated ("villa,townhouse"): any of them.
            ->when($propertyType, fn ($q) => $q->whereIn('property_type', $this->list($propertyType)))
            ->when($category === 'off_plan', fn ($q) => $q->where('completion_status', 'off_plan'))
            ->when(in_array($category, ['sale', 'rent'], true), fn ($q) => $q->where('listing_type', $category))
            ->when($bedrooms, fn ($q) => $this->rooms($q, 'bedrooms', $bedrooms))
            ->when($bathrooms, fn ($q) => $this->rooms($q, 'bathrooms', $bathrooms))
            ->when($refine['completion'] === 'off_plan', fn ($q) => $q->where('completion_status', 'off_plan'))
            ->when($refine['completion'] === 'ready', fn ($q) => $q->where(fn ($q) => $q->where('completion_status', '!=', 'off_plan')->orWhereNull('completion_status')))
            ->when($refine['min_price'] !== null, fn ($q) => $q->where('price', '>=', $refine['min_price']))
            ->when($refine['max_price'] !== null, fn ($q) => $q->where('price', '<=', $refine['max_price']))
            ->when($refine['min_area'] !== null, fn ($q) => $q->where('sqft', '>=', $refine['min_area']))
            ->when($refine['max_area'] !== null, fn ($q) => $q->where('sqft', '<=', $refine['max_area']))
            ->when($refine['floor_plans'], fn ($q) => $q->has('floorPlans'))
            // Open house: the listing's last open house / viewing day is today or later.
            ->when($refine['open_house'], fn ($q) => $q->whereDate('last_open_house_date', '>=', today()));

        // ?agent= → the listings shown under that agent (Property::scopeShownUnderAgent); ?agency= → the
        // agency's (same sets as their profile pages).
        if ($refine['agent']) {
            $agentId = $this->profileId('agent', $refine['agent']);
            $agent = $agentId ? \App\Models\PortalUser::find($agentId) : null;
            $agent ? $query->shownUnderAgent($agent) : $query->whereRaw('1 = 0');
        }
        if ($refine['agency']) {
            $query->where('portal_user_id', $this->profileId('company', $refine['agency']) ?? 0);
        }

        // Other admin select filters (Filter::SELECT_KEYS are property columns), e.g. category=commercial.
        foreach ($refine['attributes'] as $column => $value) {
            $query->whereIn($column, $this->list($value));
        }

        // Every other website search filter (Admin › Filters › Search Filters): furnishing, amenities,
        // view, developer, parking, ranges on bedrooms, keyword, …
        \App\Support\SearchFilterQuery::apply($query, $refine['dynamic']);

        foreach ($refine['amenities'] as $amenity) {
            $this->applyAmenity($query, $amenity);
        }

        match ($refine['sort']) {
            'price_asc' => $query->orderBy('price'),
            'price_desc' => $query->orderByDesc('price'),
            'popular' => $query->withCount('leads')->orderByDesc('leads_count'),
            'recent' => $query->orderByDesc('published_at'),
            // Keep database sorting cheap. Default results are shuffled after the cached page is loaded.
            default => $refine['marketing'] ?? false ? $query->marketingOrder() : $query->displayOrder()->orderByDesc('id'),
        };
    }

    /**
     * Amenity keys the listing filter panels offer → [property_details column, option codes from
     * Master › Property Options] — a listing matches when it has any of those options. The last
     * group is for commercial listings (/commercial's panel).
     */
    public const AMENITY_OPTIONS = [
        'community-pool' => ['amenities', ['shared_pool', 'childrens_pool']],
        'gym' => ['amenities', ['shared_gym', 'private_gym']],
        'security' => ['amenities', ['security']],
        'balcony' => ['amenities', ['balcony']],
        'concierge' => ['amenities', ['concierge']],
        'private-pool' => ['amenities', ['private_pool']],
        'pantry' => ['amenities', ['pantry']],
        'meeting-rooms' => ['amenities', ['meeting_rooms']],
        'metro' => ['easy_access', ['metro_station']],
        'loading-bay' => ['amenities', ['loading_bay']],
        'central-ac' => ['amenities', ['central_ac']],
    ];

    /** Whitelists and casts the optional refine filters so they're safe to query and to cache on. */
    /** An approved, active agent's / agency's id by profile slug (type: agent | company). */
    private function profileId(string $type, string $slug): ?int
    {
        return \App\Models\PortalUser::where('type', $type)->where('slug', $slug)->approved()->where('is_active', true)->value('id');
    }

    private function ownerFilterLabel(array $refine): ?array
    {
        foreach (['agent' => 'agent', 'agency' => 'company'] as $key => $type) {
            if ($refine[$key] && ($owner = \App\Models\PortalUser::where('type', $type)->where('slug', $refine[$key])->first())) {
                return ['type' => $key, 'slug' => $owner->slug, 'name' => $owner->displayName()];
            }
        }

        return null;
    }

    public function normaliseRefine(array $refine): array
    {
        $number = fn ($v) => is_numeric($v) && $v >= 0 ? (float) $v : null;
        $amenities = array_values(array_intersect(
            (array) ($refine['amenities'] ?? []),
            array_merge(array_keys(self::AMENITY_OPTIONS), ['furnished', 'parking'])
        ));
        sort($amenities);

        return [
            'completion' => in_array($refine['completion'] ?? null, ['ready', 'off_plan'], true) ? $refine['completion'] : null,
            // 'default' = Recommended (featured, then the CRM display order); 'recent' = newest first.
            'sort' => in_array($refine['sort'] ?? null, ['default', 'recent', 'price_asc', 'price_desc', 'popular'], true) ? $refine['sort'] : 'default',
            'min_price' => $number($refine['min_price'] ?? null),
            'max_price' => $number($refine['max_price'] ?? null),
            'min_area' => $number($refine['min_area'] ?? null),
            'max_area' => $number($refine['max_area'] ?? null),
            'amenities' => $amenities,
            'floor_plans' => filter_var($refine['floor_plans'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'open_house' => filter_var($refine['open_house'] ?? false, FILTER_VALIDATE_BOOLEAN),
            // Premium page: featured listings from Properties and Commercial (see getListingData).
            'premium' => filter_var($refine['premium'] ?? false, FILTER_VALIDATE_BOOLEAN),
            // /marketing-properties: Super Admin's Marketing Properties list, in its order.
            'marketing' => filter_var($refine['marketing'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'city' => is_string($refine['city'] ?? null) && $refine['city'] !== '' ? $refine['city'] : null,
            'community' => is_string($refine['community'] ?? null) && $refine['community'] !== '' ? $refine['community'] : null,
            // Profile slugs (View all on /agent-details, /agency-details).
            'agent' => is_string($refine['agent'] ?? null) && $refine['agent'] !== '' ? mb_substr($refine['agent'], 0, 255) : null,
            'agency' => is_string($refine['agency'] ?? null) && $refine['agency'] !== '' ? mb_substr($refine['agency'], 0, 255) : null,
            // Only whitelisted column names ever reach where(); values are bound parameters.
            'dynamic' => \App\Support\SearchFilterQuery::normalise((array) ($refine['dynamic'] ?? [])),
            'attributes' => collect((array) ($refine['attributes'] ?? []))
                ->only(\App\Models\Filter::SELECT_KEYS)
                ->filter(fn ($v) => is_scalar($v) && $v !== '')
                ->map(fn ($v) => (string) $v)
                ->sortKeys()
                ->all(),
        ];
    }

    /**
     * Furnished/parking are real columns on property_details; the rest match the option codes the
     * listing's amenity / easy access rows carry (AMENITY_OPTIONS), whatever the option is named now.
     */
    private function applyAmenity($query, string $amenity): void
    {
        match ($amenity) {
            // Any furnishing option except "unfurnished" (furnished, semi-furnished, …) counts as furnished.
            'furnished' => $query->whereHas('details', fn ($q) => $q->whereNotNull('furnished')->where('furnished', '!=', \App\Models\PropertyDetail::UNFURNISHED)),
            'parking' => $query->whereHas('details', fn ($q) => $q->where('parking', '>', 0)),
            default => $query->whereHas('details', function ($q) use ($amenity) {
                [$column, $keys] = self::AMENITY_OPTIONS[$amenity];
                $q->where(fn ($q) => collect($keys)->each(fn ($key) => $q->orWhereJsonContains($column, ['key' => $key])));
            }),
        };
    }

    /** "a, b" -> ['a', 'b'] */
    private function list(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== ''));
    }

    /** One or several (comma-separated) room values — any of them. */
    private function rooms($query, string $column, string $value): void
    {
        $query->where(function ($q) use ($column, $value) {
            foreach ($this->list($value) as $room) $q->orWhere(...$this->roomFilter($column, $room));
        });
    }

    /** 'studio' -> bedrooms=0, '5+' -> >=5, otherwise an exact match. Returns a [column, operator, value] where-tuple. */
    private function roomFilter(string $column, string $value): array
    {
        if ($value === 'studio') {
            return [$column, '=', 0];
        }
        // "5+", "6+", … — that many or more (any bucket the admin adds to the Bedrooms / Bathrooms list).
        if (preg_match('/^(\d+)\+$/', $value, $m)) {
            return [$column, '>=', (int) $m[1]];
        }

        return [$column, '=', (int) $value];
    }
}
