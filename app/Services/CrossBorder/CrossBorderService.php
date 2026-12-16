<?php

namespace App\Services\CrossBorder;

use App\Models\CrossBorderCountry;
use App\Models\Currency;
use App\Models\Property;
use App\Services\PropertyCompareService;
use App\Support\MapsPropertyCards;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cross-border comparison: searches and loads listings from any configured country, in one shape.
 *  - local countries: this database (properties.country_code; empty = the home country);
 *  - remote countries: another country website running this same code, through its feed
 *    (GET {base_url}/api/cross-border/feed/properties|items, header X-Cross-Border-Key), cached.
 *
 * One listing ("item"): country, slug, name, image, location, type, purpose, listing_type, beds,
 * baths, size_sqft, price, currency (the price's own currency), price_per_sqft, completion, url
 * (absolute link to the listing on its own website).
 */
class CrossBorderService
{
    use MapsPropertyCards;

    public const FEED_HEADER = 'X-Cross-Border-Key';

    /** Countries for the page (no keys or URLs). */
    public function countries(): array
    {
        return CrossBorderCountry::active()->get()->map(fn (CrossBorderCountry $c) => [
            'code' => strtoupper($c->code),
            'name' => $c->name,
            'flag' => $c->flag,
            'currency' => strtoupper($c->currency),
            'home' => $c->isHome(),
        ])->values()->all();
    }

    public function country(string $code): ?CrossBorderCountry
    {
        return CrossBorderCountry::where('status', true)->where('code', strtoupper($code))->first();
    }

    /**
     * One page of a country's listings: ['items' => [...], 'has_more' => bool].
     * $filters: q (keyword), listing_type (sale|rent), beds (minimum), page.
     */
    public function search(CrossBorderCountry $country, array $filters, string $lang): array
    {
        $filters = self::cleanFilters($filters);

        if (!$country->isRemote()) {
            return $this->localSearch($country->code, $country->currency, $filters, $lang);
        }

        $key = 'cross-border:search:' . $country->id . ':' . md5(json_encode($filters) . $lang . $country->updated_at);

        return Cache::remember($key, (int) config('cross_border.cache_ttl', 600), function () use ($country, $filters, $lang) {
            $data = $this->remote($country, 'properties', $filters + ['country' => $country->code, 'lang' => $lang]);

            return [
                'items' => collect($data['items'] ?? [])->map(fn ($i) => self::cleanItem($i, $country))->filter()->values()->all(),
                'has_more' => (bool) ($data['has_more'] ?? false),
            ];
        });
    }

    /**
     * The listings to compare, in the order asked: $wanted = [['country' => 'AE', 'slug' => '…'], …].
     * Unknown / unavailable listings are left out.
     */
    public function items(array $wanted, string $lang): array
    {
        $found = [];
        foreach (collect($wanted)->groupBy('country') as $code => $rows) {
            $country = $this->country((string) $code);
            if (!$country) {
                continue;
            }
            $slugs = $rows->pluck('slug')->all();
            $list = $country->isRemote()
                ? collect($this->remote($country, 'items', ['country' => $country->code, 'slugs' => implode(',', $slugs), 'lang' => $lang])['items'] ?? [])
                    ->map(fn ($i) => self::cleanItem($i, $country, true))->filter()->all()
                : $this->localItems($country->code, $country->currency, $slugs, $lang, true);
            foreach ($list as $item) {
                $found[strtoupper($code) . ':' . $item['slug']] = $item;
            }
        }

        return collect($wanted)->map(fn ($w) => $found[strtoupper($w['country']) . ':' . $w['slug']] ?? null)->filter()->values()->all();
    }

    // ---- This database ----------------------------------------------------------------------

    /** Listings on the market in a country of this database. */
    private function localQuery(string $code)
    {
        $code = strtoupper($code);
        $home = strtoupper((string) config('cross_border.home_country'));

        return Property::with(['agent', 'owner', 'details'])
            ->where('status', true)
            ->available()
            ->where(fn ($q) => $code === $home
                ? $q->whereNull('country_code')->orWhere('country_code', '')->orWhere('country_code', $code)
                : $q->where('country_code', $code));
    }

    public function localSearch(string $code, string $currency, array $filters, string $lang): array
    {
        $perPage = (int) config('cross_border.per_page', 20);
        $query = $this->localQuery($code);
        if ($filters['q'] !== '') {
            $query->portalSearch($filters['q']);
        }
        if ($filters['listing_type']) {
            $query->where('listing_type', $filters['listing_type']);
        }
        if ($filters['beds']) {
            $query->where('bedrooms', '>=', $filters['beds']);
        }
        $rows = $query->latest('id')->skip(($filters['page'] - 1) * $perPage)->take($perPage + 1)->get();

        return [
            'items' => $rows->take($perPage)->map(fn (Property $p) => $this->item($p, $code, $currency, $lang))->values()->all(),
            'has_more' => $rows->count() > $perPage,
        ];
    }

    /**
     * The listings by slug. With $details, each also carries `details`: the full /compare page data
     * (costs, market estimates, specs, nearest places, amenities, ownership — PropertyCompareService),
     * amounts in `details_currency` (this website's base currency).
     */
    public function localItems(string $code, string $currency, array $slugs, string $lang, bool $details = false): array
    {
        $items = $this->localQuery($code)->whereIn('slug', array_slice($slugs, 0, (int) config('cross_border.max_items', 4)))->get()
            ->map(fn (Property $p) => $this->item($p, $code, $currency, $lang))->values()->all();
        if (!$details || !$items) {
            return $items;
        }
        $full = collect(app(PropertyCompareService::class)->build(array_column($items, 'slug'), $lang)['properties'])->keyBy('slug');

        return array_map(function ($item) use ($full) {
            $d = $full->get($item['slug']);
            if ($d) {
                unset($d['id'], $d['slug'], $d['name'], $d['image'], $d['url']);
            }

            return $item + ['details' => $d, 'details_currency' => Currency::BASE];
        }, $items);
    }

    /** The comparison without its money & investment figures (until the visitor leaves their details). */
    public static function locked(array $items): array
    {
        return array_map(function ($item) {
            if (is_array($item['details'] ?? null)) {
                $item['details'] = array_merge($item['details'], ['costs' => null, 'total_outlay' => null, 'market' => null]);
            }

            return $item;
        }, $items);
    }

    private function item(Property $property, string $code, string $currency, string $lang): array
    {
        $card = $this->mapProperty($property, $lang);
        $sqft = $property->sqft ? (float) $property->sqft : null;
        $price = $property->price ? (float) $property->price : null;

        return [
            'country' => strtoupper($code),
            'slug' => $property->slug,
            'name' => $card['name'],
            'image' => $card['image'],
            'location' => $card['location'],
            'type' => $card['type'] !== '—' ? $card['type'] : null,
            'purpose' => $card['purpose_badge'],
            'listing_type' => $property->listing_type,
            'beds' => $property->bedrooms !== null ? (int) $property->bedrooms : null,
            'baths' => $property->bathrooms !== null ? (int) $property->bathrooms : null,
            'size_sqft' => $sqft,
            'price' => $price,
            'currency' => strtoupper($property->currency ?: $currency),
            'price_per_sqft' => $price && $sqft ? round($price / $sqft, 2) : null,
            'completion' => $property->completion_status ? $property->filterLabel('completion_status', $lang) : null,
            'url' => url('/property-details/' . $property->slug),
        ];
    }

    // ---- Another country website ------------------------------------------------------------

    /** GET {base_url}/api/cross-border/feed/{endpoint}; [] when the site doesn't answer. */
    private function remote(CrossBorderCountry $country, string $endpoint, array $query): array
    {
        if (!$country->base_url || !$country->api_key) {
            return [];
        }
        try {
            $response = Http::timeout((int) config('cross_border.timeout', 8))
                ->acceptJson()
                ->withHeaders([self::FEED_HEADER => $country->api_key])
                ->get(rtrim($country->base_url, '/') . '/api/cross-border/feed/' . $endpoint, $query);
            if (!$response->ok()) {
                Log::warning('Cross-border feed failed', ['country' => $country->code, 'status' => $response->status()]);

                return [];
            }
            $json = $response->json() ?: [];

            // This app wraps API replies as {success, message, data}.
            return is_array($json['data'] ?? null) ? $json['data'] : $json;
        } catch (\Throwable $e) {
            Log::warning('Cross-border feed error', ['country' => $country->code, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /** Tests a remote country: ['ok' => bool, 'message' => …]. */
    public function test(CrossBorderCountry $country): array
    {
        if (!$country->isRemote()) {
            $count = $this->localQuery($country->code)->count();

            return ['ok' => true, 'message' => "This database has {$count} listing(s) on the market for {$country->name}."];
        }
        $data = $this->remote($country, 'properties', ['country' => $country->code, 'page' => 1]);
        if (!array_key_exists('items', $data)) {
            return ['ok' => false, 'message' => "Couldn't read {$country->base_url} — check the address, the feed key, and that the feed is switched on there (CROSS_BORDER_FEED_KEY)."];
        }

        return ['ok' => true, 'message' => 'Connected — the first page has ' . count($data['items']) . ' listing(s).'];
    }

    // ---- Input / output hygiene -------------------------------------------------------------

    public static function cleanFilters(array $f): array
    {
        $type = in_array($f['listing_type'] ?? null, ['sale', 'rent'], true) ? $f['listing_type'] : null;

        return [
            'q' => mb_substr(trim((string) ($f['q'] ?? '')), 0, 100),
            'listing_type' => $type,
            'beds' => max(0, min(20, (int) ($f['beds'] ?? 0))),
            'page' => max(1, min(200, (int) ($f['page'] ?? 1))),
        ];
    }

    /** A remote listing, kept to the known fields with safe values (it is shown on our page). */
    private static function cleanItem($i, CrossBorderCountry $country, bool $details = false): ?array
    {
        if (!is_array($i) || empty($i['slug']) || !is_string($i['slug'])) {
            return null;
        }
        $str = fn ($v, $max = 200) => is_scalar($v) && $v !== '' ? mb_substr(strip_tags((string) $v), 0, $max) : null;
        $num = fn ($v) => is_numeric($v) ? (float) $v : null;
        $link = fn ($v) => is_string($v) && preg_match('#^https?://#i', $v) ? $v : null;

        return [
            'country' => strtoupper($country->code),
            'slug' => mb_substr($i['slug'], 0, 200),
            'name' => $str($i['name'] ?? null) ?? $i['slug'],
            'image' => $link($i['image'] ?? null),
            'location' => $str($i['location'] ?? null),
            'type' => $str($i['type'] ?? null, 60),
            'purpose' => $str($i['purpose'] ?? null, 60),
            'listing_type' => in_array($i['listing_type'] ?? null, ['sale', 'rent'], true) ? $i['listing_type'] : null,
            'beds' => is_numeric($i['beds'] ?? null) ? (int) $i['beds'] : null,
            'baths' => is_numeric($i['baths'] ?? null) ? (int) $i['baths'] : null,
            'size_sqft' => $num($i['size_sqft'] ?? null),
            'price' => $num($i['price'] ?? null),
            'currency' => preg_match('/^[A-Z]{3}$/', strtoupper((string) ($i['currency'] ?? ''))) ? strtoupper($i['currency']) : strtoupper($country->currency),
            'price_per_sqft' => $num($i['price_per_sqft'] ?? null),
            'completion' => $str($i['completion'] ?? null, 60),
            'url' => $link($i['url'] ?? null),
        ] + ($details ? [
            'details' => self::cleanDetails($i['details'] ?? null),
            'details_currency' => preg_match('/^[A-Z]{3}$/', strtoupper((string) ($i['details_currency'] ?? ''))) ? strtoupper($i['details_currency']) : strtoupper($country->currency),
        ] : []);
    }

    /** A remote listing's comparison details, kept to the known fields with safe values. */
    private static function cleanDetails($d): ?array
    {
        if (!is_array($d)) {
            return null;
        }
        $str = fn ($v, $max = 200) => is_scalar($v) && $v !== '' ? mb_substr(strip_tags((string) $v), 0, $max) : null;
        $num = fn ($v) => is_numeric($v) ? (float) $v : null;
        $fees = fn ($c) => is_array($c) ? [
            'total' => $num($c['total'] ?? null),
            'items' => collect(is_array($c['items'] ?? null) ? $c['items'] : [])->take(12)->filter(fn ($f) => is_array($f))
                ->map(fn ($f) => ['key' => $str($f['key'] ?? null, 40), 'label' => $str($f['label'] ?? null, 120), 'amount' => $num($f['amount'] ?? null)])->values()->all(),
        ] : null;
        $market = is_array($d['market'] ?? null) ? collect(['estimated_value', 'estimated_annual_rent', 'gross_yield_pct', 'net_yield_pct', 'vs_market_pct', 'growth_pct', 'service_charge_annual'])
            ->mapWithKeys(fn ($k) => [$k => $num($d['market'][$k] ?? null)])->all() + ['headline' => $str($d['market']['headline'] ?? null, 300)] : null;

        $out = ['costs' => $fees($d['costs'] ?? null), 'market' => $market, 'golden_visa' => (bool) ($d['golden_visa'] ?? false)];
        foreach (['listing_type_label', 'type', 'completion_status', 'location', 'emirate', 'emirate_label', 'rental_period', 'furnishing', 'floor', 'developer', 'view', 'ownership'] as $k) {
            $out[$k] = $str($d[$k] ?? null, $k === 'ownership' ? 600 : 200);
        }
        foreach (['price', 'annual_rent', 'sqft', 'price_psf', 'total_outlay', 'parking', 'year_built'] as $k) {
            $out[$k] = $num($d[$k] ?? null);
        }
        $out['listing_type'] = in_array($d['listing_type'] ?? null, ['sale', 'rent'], true) ? $d['listing_type'] : null;
        $out['beds'] = $str($d['beds'] ?? null, 20);
        $out['baths'] = $str($d['baths'] ?? null, 20);
        $out['amenities'] = collect(is_array($d['amenities'] ?? null) ? $d['amenities'] : [])->take(60)->map(fn ($a) => $str($a, 80))->filter()->values()->all();
        $out['nearby'] = collect(is_array($d['nearby'] ?? null) ? $d['nearby'] : [])->take(15)->filter(fn ($n, $k) => is_array($n) && preg_match('/^[a-z0-9_]{1,40}$/', (string) $k))
            ->map(fn ($n) => ['label' => $str($n['label'] ?? null, 60), 'name' => $str($n['name'] ?? null, 120), 'distance_km' => $num($n['distance_km'] ?? null)])->all();

        return $out;
    }
}
