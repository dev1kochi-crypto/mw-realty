<?php

namespace App\Services\Ads;

use App\Models\AdConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;

use function Illuminate\Support\defer;

/**
 * The account dashboard's reads, cached per account (AdConnection::remember) with derived ratios added. The dashboard and the hourly
 * SyncAdAccount job both go through here, so the job's pre-warmed data is exactly what the page asks for.
 */
final class AccountData
{
    /** When the oldest figure shown in this request was fetched from the platform (timestamp): "Updated 12 minutes ago". */
    public static ?int $fetchedAt = null;

    /** Seconds a figure counts as current. */
    public const FRESH = 900;

    /** Seconds an older figure is still shown at once while a current one loads in the background (after the response is sent). */
    public const KEEP = 86400;

    /** Seconds a platform's refusal is remembered, so a broken account does not call its platform again on every page view. */
    public const ERROR_TTL = 300;

    /** Read from the platform even when the cache has a current figure: the hourly SyncAdAccount job, to keep the cache warm. */
    public static bool $force = false;

    /**
     * Stale-while-revalidate: a cached figure is returned straight away; once older than FRESH it is fetched again after the response
     * (one refresh at a time per figure). Only a figure never read, or older than KEEP, makes the page wait for the platform.
     */
    private static function read(AdConnection $c, string $key, \Closure $fn): mixed
    {
        $slot = $c->cacheSlot($key);
        if (! self::$force && is_string($err = Cache::get("$slot:error"))) {
            throw new AdsException($err);
        }
        $hit = self::$force ? null : Cache::get($slot);
        if (! is_array($hit) || ! array_key_exists('__fetched_at', $hit)) {
            $hit = self::fetch($slot, $fn, true);
        } elseif (now()->timestamp - (int) $hit['__fetched_at'] > self::FRESH && Cache::add("$slot:refreshing", 1, 120)) {
            defer(function () use ($slot, $fn) {
                try {
                    self::fetch($slot, $fn, false);
                } catch (\Throwable $e) {   // the older figure stays; the hourly job records lasting failures on the account
                } finally {
                    Cache::forget("$slot:refreshing");
                }
            });
        }
        $at = (int) $hit['__fetched_at'];
        self::$fetchedAt = min(self::$fetchedAt ?? $at, $at);
        $c->touchSynced();

        return $hit['v'];
    }

    /** Reads one figure from the platform and caches it; a refusal is remembered for ERROR_TTL when $keepError. */
    private static function fetch(string $slot, \Closure $fn, bool $keepError): array
    {
        try {
            $hit = ['__fetched_at' => now()->timestamp, 'v' => $fn()];
        } catch (AdsException|RequestException|ConnectionException $e) {
            $keepError && Cache::put("$slot:error", $e instanceof ConnectionException ? 'the platform could not be reached. Try again in a minute.' : AdsException::reason($e), self::ERROR_TTL);
            throw $e;
        }
        Cache::put($slot, $hit, self::KEEP);
        Cache::forget("$slot:error");

        return $hit;
    }

    /** @return array{series: array<string, array>, totals: array} */
    public static function overview(AdConnection $c, Period $p, ?string $campaign = null): array
    {
        return self::read($c, "overview:{$p->cacheKey()}:$campaign", function () use ($c, $p, $campaign) {
            $o = $c->svc()::overview($c, $p, $campaign);
            $o['totals'] = Metrics::derive($o['totals']);

            return $o;
        });
    }

    public static function campaigns(AdConnection $c, Period $p): array
    {
        return self::read($c, "campaigns:{$p->cacheKey()}", fn () => array_map([Metrics::class, 'derive'], $c->svc()::campaigns($c, $p)));
    }

    /** A section's rows: campaigns, ad groups / ad sets, ads, keywords or audiences, optionally of one campaign. */
    public static function rows(AdConnection $c, string $section, Period $p, ?string $campaign = null): array
    {
        if ($section === 'campaigns') {
            return self::campaigns($c, $p);
        }
        if ($section === 'audiences') {
            return self::read($c, 'audiences', fn () => $c->svc()::audiences($c));
        }

        return self::read($c, "rows:$section:{$p->cacheKey()}:$campaign", fn () => array_map([Metrics::class, 'derive'], $c->svc()::rows($c, $section, $p, $campaign)));
    }

    public static function breakdown(AdConnection $c, string $dim, Period $p): array
    {
        return self::read($c, "breakdown:$dim:{$p->cacheKey()}", fn () => array_map([Metrics::class, 'derive'], $c->svc()::breakdown($c, $dim, $p)));
    }

    /** Campaigns > Settings rows (the budget as text in budget_text). */
    public static function campaignSettings(AdConnection $c): array
    {
        return self::read($c, 'campaign-settings', fn () => array_map(fn ($r) => ['budget_text' => $r['budget'] ?? '—'] + $r, $c->svc()::campaignSettings($c)));
    }

    /** Drafts made in the platform itself (Google campaign drafts); [] elsewhere. */
    public static function platformDrafts(AdConnection $c): array
    {
        return method_exists($c->svc(), 'platformDrafts') ? self::read($c, 'platform-drafts', fn () => $c->svc()::platformDrafts($c)) : [];
    }

    /**
     * Top insights, worked out from the account's own numbers: how clicks and conversions (Meta: leads) changed against the period before
     * across the enabled campaigns, and which campaigns drove the change.
     *
     * @return array<int, array{headline:string, detail:?string, up:bool}>
     */
    public static function insights(array $now, array $before, string $provider): array
    {
        $prev = collect($before)->keyBy('id');
        $live = collect($now)->filter(fn ($x) => ! empty($x['active']));
        $out = [];
        foreach ([['clicks', 'clicks'], [$provider === 'meta' ? 'leads' : 'conversions', $provider === 'meta' ? 'leads' : 'conversions']] as [$k, $word]) {
            $rows = $live->map(fn ($x) => ['name' => $x['name'], 'delta' => (float) ($x[$k] ?? 0) - (float) ($prev[$x['id']][$k] ?? 0)]);
            $delta = $rows->sum('delta');
            if ($live->isEmpty() || abs($delta) < 0.5) {
                continue;
            }
            $up = $delta > 0;
            $movers = $rows->filter(fn ($x) => $up ? $x['delta'] > 0 : $x['delta'] < 0)->sortBy('delta', SORT_REGULAR, $up)->take(2);
            $n = $live->count();
            $out[] = [
                'headline' => sprintf('The total number of %s across %d enabled %s %s by %s', $word, $n, $n === 1 ? 'campaign' : 'campaigns', $up ? 'increased' : 'decreased', Metrics::format(abs($delta), 'num')),
                'detail' => $movers->isEmpty() ? null : 'Most of the change came from '.$movers->map(fn ($x) => $x['name'].' ('.($x['delta'] > 0 ? '+' : '−').Metrics::format(abs($x['delta']), 'num').')')->implode(' and ').'.',
                'up' => $up,
            ];
        }

        return $out;
    }

    /** Meta's table Breakdown: id => sub-rows of each campaign, ad set or ad. */
    public static function rowBreakdown(AdConnection $c, string $level, string $dim, Period $p): array
    {
        return self::read($c, "row-breakdown:$level:$dim:{$p->cacheKey()}", fn () => Meta::rowBreakdown($c, $level, $dim, $p));
    }

    /** Meta's Ads Manager home blocks: 'trends' and 'creative' over $p, 'recommendations' and 'events' (pixels) without one. */
    public static function metaHome(AdConnection $c, string $part, ?Period $p = null): array
    {
        return match ($part) {
            'trends' => self::read($c, "home-trends:{$p->cacheKey()}", fn () => Meta::campaignTrends($c, $p)),
            'creative' => self::read($c, "home-creative:{$p->cacheKey()}", fn () => Meta::creativeInsights($c, $p)),
            'recommendations' => self::read($c, 'home-recommendations', fn () => Meta::recommendations($c)),
            'events' => $c->remember('events', fn () => Meta::events($c)),   // the same entry the campaign builder reads
            'account' => $c->remember('billing', fn () => Meta::accountInfo($c)),
        };
    }

    public static function adGroupChoices(AdConnection $c, ?string $campaign = null): array
    {
        return method_exists($c->svc(), 'adGroupChoices') ? self::read($c, "ad-group-choices:$campaign", fn () => $c->svc()::adGroupChoices($c, $campaign)) : [];
    }
}
