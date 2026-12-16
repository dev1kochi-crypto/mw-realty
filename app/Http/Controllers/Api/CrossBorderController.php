<?php

namespace App\Http\Controllers\Api;

use App\Services\CompareUnlock;
use App\Services\CrossBorder\CrossBorderService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Cross-border comparison (/cross-border-compare): pick a country, search its listings, compare
 * listings from different countries side by side. Countries come from Admin › Cross-border Countries;
 * a country's listings are in this database or on another country website (see CrossBorderService).
 *
 * The /feed endpoints are for the OTHER country websites: they read this site's listings with the
 * feed key (X-Cross-Border-Key = CROSS_BORDER_FEED_KEY). Without a key configured the feed is off.
 *
 * @group Cross-border
 */
class CrossBorderController extends Controller
{
    public function __construct(private readonly CrossBorderService $crossBorder)
    {
    }

    /**
     * Countries
     *
     * The countries a visitor can pick: code, name, flag, currency, home (this website's country).
     */
    public function countries()
    {
        return response()->json(['countries' => $this->crossBorder->countries(), 'max_items' => (int) config('cross_border.max_items')]);
    }

    /**
     * Search a country
     *
     * One page (20) of a country's listings on the market.
     *
     * @queryParam country string required Example: AE
     * @queryParam q string Area, project or keyword. Example: Marina
     * @queryParam listing_type string sale or rent. Example: sale
     * @queryParam beds integer Minimum bedrooms. Example: 2
     * @queryParam page integer Example: 1
     */
    public function properties(Request $request)
    {
        $country = $this->crossBorder->country((string) $request->input('country'));
        if (!$country) {
            return response()->json(['message' => 'Unknown country.'], 404);
        }

        return response()->json($this->crossBorder->search($country, $request->only(['q', 'listing_type', 'beds', 'page']), $this->lang($request)));
    }

    /**
     * Compare
     *
     * The chosen listings, in order. `items` = comma-separated COUNTRY:slug (up to 4).
     *
     * @queryParam items string required Example: AE:marina-gate-1,GB:canary-wharf-flat
     */
    public function compare(Request $request)
    {
        $wanted = collect(explode(',', (string) $request->input('items')))
            ->map(fn ($pair) => explode(':', trim($pair), 2))
            ->filter(fn ($p) => count($p) === 2 && preg_match('/^[A-Za-z]{2}$/', $p[0]) && $p[1] !== '')
            ->map(fn ($p) => ['country' => strtoupper($p[0]), 'slug' => mb_substr($p[1], 0, 200)])
            ->unique(fn ($w) => $w['country'] . ':' . $w['slug'])
            ->take((int) config('cross_border.max_items', 4))
            ->values()->all();

        // Same rule as /compare: costs, total cash and market figures stay out until the visitor
        // has left their contact details (the /compare unlock token, X-Compare-Unlock header).
        $items = $this->crossBorder->items($wanted, $this->lang($request));
        $unlocked = CompareUnlock::valid($request->header(CompareUnlock::HEADER));

        return response()->json([
            'items' => $unlocked ? $items : CrossBorderService::locked($items),
            'locked' => !$unlocked,
        ])->header('Vary', CompareUnlock::HEADER);
    }

    // ---- Feed for other country websites ----------------------------------------------------

    /** Feed: one page of this database's listings for a country (local countries only). */
    public function feedProperties(Request $request)
    {
        if ($denied = $this->feedDenied($request)) {
            return $denied;
        }
        $country = $this->crossBorder->country((string) $request->input('country', config('cross_border.home_country')));
        if (!$country || $country->isRemote()) {
            return response()->json(['items' => [], 'has_more' => false]);
        }

        return response()->json($this->crossBorder->localSearch(
            $country->code, $country->currency,
            CrossBorderService::cleanFilters($request->only(['q', 'listing_type', 'beds', 'page'])),
            $this->lang($request),
        ));
    }

    /** Feed: given listings of this database (slugs, comma-separated). */
    public function feedItems(Request $request)
    {
        if ($denied = $this->feedDenied($request)) {
            return $denied;
        }
        $country = $this->crossBorder->country((string) $request->input('country', config('cross_border.home_country')));
        if (!$country || $country->isRemote()) {
            return response()->json(['items' => []]);
        }
        $slugs = array_values(array_filter(array_map('trim', explode(',', (string) $request->input('slugs')))));

        return response()->json(['items' => $this->crossBorder->localItems($country->code, $country->currency, $slugs, $this->lang($request), true)]);
    }

    private function feedDenied(Request $request)
    {
        $key = (string) config('cross_border.feed_key');
        $given = (string) $request->header(CrossBorderService::FEED_HEADER);
        if ($key === '' || $given === '' || !hash_equals($key, $given)) {
            return response()->json(['message' => 'Not available.'], 404);
        }

        return null;
    }

    private function lang(Request $request): string
    {
        $lang = (string) $request->input('lang', app()->getLocale());

        return preg_match('/^[A-Za-z_-]{2,10}$/', $lang) ? $lang : 'en';
    }
}
