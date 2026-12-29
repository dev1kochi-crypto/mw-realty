<?php

namespace App\Services\Ads;

use App\Models\AdConnection;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Google Ads API over its REST interface (no google-ads-php: it needs the gRPC/protobuf extensions).
 * No developer token: since Sept 2026 the access level (Test/Explorer/Basic/Standard) belongs to the Cloud project of the OAuth client.
 * Every read is a GAQL query on the connection's customer; ids that reach a query are cast to integers first.
 */
class GoogleAds
{
    private const METRICS = 'metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions';

    public static function configured(): bool
    {
        $c = config('services.google_ads');

        return (bool) ($c['client_id'] && $c['client_secret']);
    }

    public static function api(string $path): string
    {
        return 'https://googleads.googleapis.com/'.config('services.google_ads.version').$path;
    }

    public static function authUrl(string $redirect, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.google_ads.client_id'), 'redirect_uri' => $redirect, 'response_type' => 'code', 'state' => $state,
            'scope' => 'https://www.googleapis.com/auth/adwords', 'access_type' => 'offline', 'prompt' => 'consent',   // consent every time so Google always returns a refresh token
        ]);
    }

    public static function connect(string $code, string $redirect): array
    {
        $c = config('services.google_ads');
        $t = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'code' => $code, 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'], 'redirect_uri' => $redirect, 'grant_type' => 'authorization_code',
        ])->throw()->json();

        $http = AdConnection::http($t['access_token']);
        $ids = array_map(fn ($n) => substr($n, strlen('customers/')), $http->get(self::api('/customers:listAccessibleCustomers'))->throw()->json('resourceNames', []));

        $accounts = $viaManager = [];
        foreach (array_slice($ids, 0, 50) as $id) {   // shortcut: first 50 directly accessible accounts
            $row = $http->post(self::api("/customers/$id/googleAds:search"), ['query' => 'SELECT customer.descriptive_name, customer.currency_code, customer.manager FROM customer'])->json('results.0.customer');
            if ($row['manager'] ?? false) {   // a manager (MCC) account has no campaigns or metrics of its own: offer its client accounts instead
                array_push($viaManager, ...rescue(fn () => self::clients($t['access_token'], $id), [], report: false));
            } else {
                $accounts[] = ['id' => $id, 'name' => ($row['descriptiveName'] ?? '') ?: $id, 'currency' => $row['currencyCode'] ?? null];
            }
        }
        $accounts = self::merge($accounts, $viaManager);

        return [
            'access_token' => $t['access_token'], 'refresh_token' => $t['refresh_token'] ?? null,
            'expires_at' => now()->addSeconds((int) ($t['expires_in'] ?? 3600)), 'meta' => ['accounts' => $accounts],
        ];
    }

    public static function refresh(string $refreshToken): array
    {
        $c = config('services.google_ads');

        return Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'refresh_token' => $refreshToken, 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'], 'grant_type' => 'refresh_token',
        ])->throw()->json();
    }

    /**
     * The active, non-manager client accounts anywhere under a manager account (customer_client covers the whole hierarchy).
     * Each keeps the manager as 'login': requests for it must send login-customer-id.
     *
     * @return array<int, array{id:string, name:string, currency:?string, login:string}>
     */
    public static function clients(string $token, string $managerId): array
    {
        $rows = AdConnection::http($token)->withHeaders(['login-customer-id' => $managerId])->post(self::api("/customers/$managerId/googleAds:search"), ['query' =>
            "SELECT customer_client.id, customer_client.descriptive_name, customer_client.currency_code FROM customer_client WHERE customer_client.manager = false AND customer_client.status = 'ENABLED'",
        ])->throw()->json('results', []);

        return array_values(array_filter(array_map(fn ($r) => isset($r['customerClient']['id']) ? [
            'id' => (string) $r['customerClient']['id'], 'name' => ($r['customerClient']['descriptiveName'] ?? '') ?: (string) $r['customerClient']['id'],
            'currency' => $r['customerClient']['currencyCode'] ?? null, 'login' => $managerId,
        ] : null, $rows)));
    }

    /** Direct accounts first; a client account reachable both directly and through a manager is kept once, as direct. */
    private static function merge(array $direct, array $viaManager): array
    {
        $out = collect($direct)->keyBy('id');
        foreach ($viaManager as $a) {
            $out->has($a['id']) || $out->put($a['id'], $a);
        }

        return $out->values()->all();
    }

    /**
     * A manager account was connected (older connections, or one whose type could not be read). Google keeps metrics on client accounts,
     * so the connection becomes its only client when there is exactly one that is not connected yet; otherwise the user is told to add the
     * client accounts. @return bool true when the connection was switched
     */
    private static function expandManager(AdConnection $c): bool
    {
        $manager = $c->external_account_id;
        $clients = self::clients($c->token(), $manager);
        $clients || throw new AdsException("Google Ads account $manager is a manager account with no active client accounts. Google keeps campaigns and metrics on client accounts: reconnect with a login that has one.");
        $meta = $c->meta;
        $meta['accounts'] = self::merge(array_values(array_filter($c->accounts(), fn ($a) => $a['id'] !== $manager)), $clients);
        $c->meta = $meta;
        $taken = AdConnection::where('provider', 'google')->where('portal_user_id', $c->portal_user_id)->pluck('external_account_id')->all();
        if (count($clients) === 1 && ! in_array($clients[0]['id'], $taken, true)) {
            $c->fill(['external_account_id' => $clients[0]['id'], 'name' => $clients[0]['name'], 'currency' => $clients[0]['currency']])->save();

            return true;
        }
        $c->save();
        throw new AdsException("Google Ads account $manager is a manager account, and Google keeps campaigns and metrics on its client accounts. On Ad accounts > Google Ads, click Add accounts from this sign-in and choose its client accounts.");
    }

    public static function post(AdConnection $c, string $path, array $body): array   // public for GoogleAdsTargeting
    {
        $login = collect($c->accounts())->firstWhere('id', $c->external_account_id)['login'] ?? null;   // a client reached through a manager account

        return AdConnection::http($c->token())->withHeaders($login ? ['login-customer-id' => $login] : [])
            ->post(self::api("/customers/{$c->external_account_id}/$path"), $body)->throw()->json() ?? [];
    }

    /** A GAQL query with all its pages. A manager account (no metrics of its own) is swapped for its client once, then the query runs again. */
    /**
     * GAQL rule for several resources (campaign_asset, ad_group_ad_asset_view, ...): a field filtered in WHERE must also be in SELECT. Adds any
     * missing attribute field from WHERE to SELECT (never segments or metrics, which would change the rows). Text in quotes is ignored.
     */
    public static function selectFiltered(string $query): string
    {
        if (! preg_match('/^\s*SELECT\s+(.*?)\s+FROM\s+(\w+)(.*)$/is', $query, $m) || ! preg_match('/\bWHERE\b(.*?)(\bORDER BY\b|\bLIMIT\b|$)/is', $m[3], $w)) {
            return $query;
        }
        $selected = array_map('trim', explode(',', $m[1]));
        preg_match_all('/\b([a-z_]+(?:\.[a-z_]+)+)\b/', preg_replace("/'[^']*'/", "''", $w[1]), $fields);
        $missing = array_values(array_diff(array_unique(array_filter($fields[1], fn ($f) => ! str_starts_with($f, 'segments.') && ! str_starts_with($f, 'metrics.'))), $selected));

        return $missing ? 'SELECT '.implode(', ', [...$selected, ...$missing])." FROM {$m[2]}{$m[3]}" : $query;
    }

    public static function search(AdConnection $c, string $query, bool $retried = false): array
    {
        $query = self::selectFiltered($query);
        $rows = [];
        $page = null;
        try {
            do {
                $j = self::post($c, 'googleAds:search', array_filter(['query' => $query, 'pageToken' => $page]));
                array_push($rows, ...($j['results'] ?? []));
                $page = $j['nextPageToken'] ?? null;
            } while ($page);
        } catch (RequestException $e) {
            ! $retried && str_contains($e->response->body(), 'METRICS_FOR_MANAGER') || throw $e;   // QueryError REQUESTED_METRICS_FOR_MANAGER
            self::expandManager($c);

            return self::search($c, $query, true);
        }

        return $rows;
    }

    public static function micros(float $amount): string
    {
        return (string) ((int) round($amount * 100) * 10000);   // whole cents: Google wants a multiple of the currency's smallest unit
    }

    public static function during(Period $p): string
    {
        return "segments.date BETWEEN '{$p->from->toDateString()}' AND '{$p->to->toDateString()}'";
    }

    /** The raw metric counts of a result row. */
    public static function m(array $r): array
    {
        return [
            'impressions' => (int) data_get($r, 'metrics.impressions', 0), 'clicks' => (int) data_get($r, 'metrics.clicks', 0),
            'cost' => data_get($r, 'metrics.costMicros', 0) / 1e6, 'conversions' => (float) data_get($r, 'metrics.conversions', 0),
        ];
    }

    public static function zero(): array
    {
        return ['impressions' => 0, 'clicks' => 0, 'cost' => 0.0, 'conversions' => 0.0];
    }

    /** Adds rows' metrics together by key (a metrics query returns one row per day or segment). */
    public static function sumBy(array $rows, callable $key): array
    {
        $out = [];
        foreach ($rows as $r) {
            $k = (string) $key($r);
            $m = self::m($r);
            foreach ($m as $f => $v) {
                $out[$k][$f] = ($out[$k][$f] ?? 0) + $v;
            }
        }

        return $out;
    }

    public static function words(?string $enum): string
    {
        return ucwords(strtolower(str_replace('_', ' ', (string) $enum)));
    }

    public static function status(?string $s): array
    {
        return ['active' => $s === 'ENABLED', 'status' => $s === 'ENABLED' ? 'Active' : self::words($s)];
    }

    private static function campaignWhere(?string $campaign): string
    {
        return $campaign ? ' AND campaign.id = '.(int) $campaign : '';
    }

    /** Account name and currency as Google has them now (the hourly sync keeps the card up to date). */
    public static function details(AdConnection $c): array
    {
        $r = self::search($c, 'SELECT customer.descriptive_name, customer.currency_code FROM customer')[0]['customer'] ?? [];

        return array_filter(['name' => $r['descriptiveName'] ?? null, 'currency' => $r['currencyCode'] ?? null]);
    }

    /**
     * Daily totals of the account (or one campaign) and their sum.
     *
     * @return array{series: array<string, array>, totals: array}
     */
    public static function overview(AdConnection $c, Period $p, ?string $campaign = null): array
    {
        $rows = self::search($c, 'SELECT segments.date, '.self::METRICS.' FROM '.($campaign ? 'campaign' : 'customer').' WHERE '.self::during($p).self::campaignWhere($campaign));
        $byDay = self::sumBy($rows, fn ($r) => data_get($r, 'segments.date'));
        $series = [];
        foreach ($p->dates() as $d) {
            $series[$d] = $byDay[$d] ?? self::zero();
        }

        return ['series' => $series, 'totals' => Metrics::total($series)];
    }

    /** Campaigns with their budget and the period's metrics. Two queries, because a metrics query leaves out campaigns that had no traffic. */
    public static function campaigns(AdConnection $c, Period $p): array
    {
        $m = self::sumBy(self::search($c, 'SELECT campaign.id, '.self::METRICS." FROM campaign WHERE campaign.status != 'REMOVED' AND ".self::during($p)), fn ($r) => $r['campaign']['id']);
        $rows = self::search($c, 'SELECT campaign.id, campaign.name, campaign.status, campaign.advertising_channel_type, campaign.bidding_strategy_type, campaign_budget.amount_micros, campaign_budget.explicitly_shared '
            ."FROM campaign WHERE campaign.status != 'REMOVED' ORDER BY campaign.name LIMIT 1000");

        return array_map(fn ($r) => [
            'id' => (string) $r['campaign']['id'], 'name' => $r['campaign']['name'] ?? '', 'type' => self::words($r['campaign']['advertisingChannelType'] ?? ''),
            ...self::status($r['campaign']['status'] ?? null),
            'budget' => isset($r['campaignBudget']['amountMicros']) ? $r['campaignBudget']['amountMicros'] / 1e6 : null,
            'budget_note' => data_get($r, 'campaignBudget.explicitlyShared') ? 'Shared budget: change it in Google Ads' : null,
            'bid' => self::words($r['campaign']['biddingStrategyType'] ?? ''),
            ...($m[(string) $r['campaign']['id']] ?? self::zero()),
        ], $rows);
    }

    /** One campaign's settings for its detail page. */
    public static function campaign(AdConnection $c, string $id, Period $p): ?array
    {
        return collect(self::campaigns($c, $p))->firstWhere('id', (string) (int) $id);
    }

    /** Ad groups, ads or keywords (optionally of one campaign) with the period's metrics. */
    public static function rows(AdConnection $c, string $level, Period $p, ?string $campaign = null): array
    {
        $cw = self::campaignWhere($campaign)." AND campaign.status != 'REMOVED'";
        $during = self::during($p);

        return match ($level) {
            'ad_groups' => (function () use ($c, $cw, $during) {
                $m = self::sumBy(self::search($c, 'SELECT ad_group.id, '.self::METRICS." FROM ad_group WHERE $during$cw"), fn ($r) => $r['adGroup']['id']);

                return array_map(fn ($r) => [
                    'id' => (string) $r['adGroup']['id'], 'name' => $r['adGroup']['name'] ?? '', 'type' => self::words($r['adGroup']['type'] ?? ''),
                    'campaign' => $r['campaign']['name'] ?? '', 'campaign_id' => (string) ($r['campaign']['id'] ?? ''), ...self::status($r['adGroup']['status'] ?? null),
                    'bid' => self::words($r['campaign']['biddingStrategyType'] ?? '').(isset($r['adGroup']['cpcBidMicros']) && ($r['campaign']['biddingStrategyType'] ?? '') === 'MANUAL_CPC' ? ' · '.number_format($r['adGroup']['cpcBidMicros'] / 1e6, 2) : ''),
                    ...($m[(string) $r['adGroup']['id']] ?? self::zero()),
                ], self::search($c, 'SELECT ad_group.id, ad_group.name, ad_group.status, ad_group.type, ad_group.cpc_bid_micros, campaign.id, campaign.name, campaign.bidding_strategy_type '
                    ."FROM ad_group WHERE ad_group.status != 'REMOVED'$cw ORDER BY ad_group.name LIMIT 2000"));
            })(),
            'ads' => (function () use ($c, $cw, $during) {
                $key = fn ($r) => $r['adGroup']['id'].'~'.$r['adGroupAd']['ad']['id'];
                $m = self::sumBy(self::search($c, 'SELECT ad_group.id, ad_group_ad.ad.id, '.self::METRICS." FROM ad_group_ad WHERE $during$cw"), $key);

                return array_map(function ($r) use ($m, $key) {
                    $ad = $r['adGroupAd']['ad'] ?? [];
                    $headlines = array_column($ad['responsiveSearchAd']['headlines'] ?? [], 'text');

                    return [
                        'id' => $key($r), 'name' => ($ad['name'] ?? '') ?: ($headlines ? implode(' | ', array_slice($headlines, 0, 3)) : self::words($ad['type'] ?? '').' '.$ad['id']),
                        'type' => self::words($ad['type'] ?? ''), 'campaign' => $r['campaign']['name'] ?? '', 'campaign_id' => (string) ($r['campaign']['id'] ?? ''),
                        'ad_group' => $r['adGroup']['name'] ?? '', ...self::status($r['adGroupAd']['status'] ?? null),
                        'detail' => array_filter(['Headlines' => implode(' · ', $headlines), 'Descriptions' => implode(' · ', array_column($ad['responsiveSearchAd']['descriptions'] ?? [], 'text')),
                            'Final URL' => $ad['finalUrls'][0] ?? null, 'Review' => self::words(data_get($r, 'adGroupAd.policySummary.approvalStatus'))]),
                        ...($m[$key($r)] ?? self::zero()),
                    ];
                }, self::search($c, 'SELECT ad_group_ad.ad.id, ad_group_ad.ad.name, ad_group_ad.ad.type, ad_group_ad.ad.final_urls, ad_group_ad.ad.responsive_search_ad.headlines, '
                    .'ad_group_ad.ad.responsive_search_ad.descriptions, ad_group_ad.status, ad_group_ad.policy_summary.approval_status, ad_group.id, ad_group.name, campaign.id, campaign.name '
                    ."FROM ad_group_ad WHERE ad_group_ad.status != 'REMOVED'$cw LIMIT 2000"));
            })(),
            'keywords' => (function () use ($c, $cw, $during) {
                $key = fn ($r) => $r['adGroup']['id'].'~'.$r['adGroupCriterion']['criterionId'];
                $m = self::sumBy(self::search($c, 'SELECT ad_group.id, ad_group_criterion.criterion_id, '.self::METRICS." FROM keyword_view WHERE $during$cw"), $key);

                return array_map(fn ($r) => [
                    'id' => $key($r), 'keyword' => data_get($r, 'adGroupCriterion.keyword.text', ''), 'name' => data_get($r, 'adGroupCriterion.keyword.text', ''),
                    'match_type' => self::words(data_get($r, 'adGroupCriterion.keyword.matchType')), 'campaign' => $r['campaign']['name'] ?? '', 'campaign_id' => (string) ($r['campaign']['id'] ?? ''),
                    'ad_group' => $r['adGroup']['name'] ?? '', 'ad_group_id' => (string) $r['adGroup']['id'], ...self::status($r['adGroupCriterion']['status'] ?? null),
                    'quality_score' => data_get($r, 'adGroupCriterion.qualityInfo.qualityScore'),
                    ...($m[$key($r)] ?? self::zero()),
                ], self::search($c, 'SELECT ad_group_criterion.criterion_id, ad_group_criterion.keyword.text, ad_group_criterion.keyword.match_type, ad_group_criterion.status, '
                    .'ad_group_criterion.quality_info.quality_score, ad_group.id, ad_group.name, campaign.id, campaign.name FROM ad_group_criterion '
                    ."WHERE ad_group_criterion.type = 'KEYWORD' AND ad_group_criterion.negative = FALSE AND ad_group_criterion.status != 'REMOVED'$cw LIMIT 5000"));
            })(),
            'audiences' => self::audiences($c),
            default => GoogleAdsTargeting::rows($c, $level, $p, $campaign),   // negative keywords, locations, schedule, segments, assets...
        };
    }

    /** Audience lists (remarketing, customer match) of the account. Sizes are Google's estimates and hidden below its privacy minimum. */
    public static function audiences(AdConnection $c): array
    {
        return array_map(fn ($r) => [
            'id' => (string) $r['userList']['id'], 'name' => $r['userList']['name'] ?? '', 'type' => self::words($r['userList']['type'] ?? ''),
            'active' => ($r['userList']['membershipStatus'] ?? '') === 'OPEN', 'status' => self::words($r['userList']['membershipStatus'] ?? ''),
            'size' => collect(['Search' => $r['userList']['sizeForSearch'] ?? null, 'Display' => $r['userList']['sizeForDisplay'] ?? null])->filter(fn ($v) => $v !== null)->map(fn ($v, $k) => "$k ".number_format((int) $v))->implode(' · ') ?: '—',
            'description' => $r['userList']['description'] ?? '',
        ], self::search($c, 'SELECT user_list.id, user_list.name, user_list.type, user_list.membership_status, user_list.size_for_search, user_list.size_for_display, user_list.description FROM user_list ORDER BY user_list.name LIMIT 1000'));
    }

    /** Insights: the account's metrics split by one dimension. @return array<int, array> rows with 'label' and metrics */
    public static function breakdown(AdConnection $c, string $dim, Period $p): array
    {
        $during = self::during($p);
        $by = function (string $segment, string $from = 'customer', ?callable $label = null) use ($c, $during) {
            $path = 'segments.'.lcfirst(str_replace('_', '', ucwords(substr($segment, 9), '_')));
            $rows = self::sumBy(self::search($c, "SELECT $segment, ".self::METRICS." FROM $from WHERE $during"), fn ($r) => data_get($r, $path));

            return collect($rows)->map(fn ($m, $k) => ['label' => $label ? $label($k) : self::words($k)] + $m)->sortByDesc('impressions')->values()->all();
        };

        return match ($dim) {
            'device' => $by('segments.device', 'customer', fn ($k) => ['MOBILE' => 'Mobile phones', 'DESKTOP' => 'Computers', 'TABLET' => 'Tablets', 'CONNECTED_TV' => 'TV screens'][$k] ?? self::words($k)),
            'network' => $by('segments.ad_network_type', 'customer', fn ($k) => ['SEARCH' => 'Google Search', 'SEARCH_PARTNERS' => 'Search partners', 'CONTENT' => 'Display Network', 'YOUTUBE' => 'YouTube', 'MIXED' => 'Cross-network'][$k] ?? self::words($k)),
            'day_of_week' => collect($by('segments.day_of_week'))->sortBy(fn ($r) => array_search(strtoupper($r['label']), ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'], true))->values()->all(),
            'geo' => (function () use ($c, $during) {
                $rows = self::sumBy(self::search($c, 'SELECT geographic_view.country_criterion_id, '.self::METRICS." FROM geographic_view WHERE $during"), fn ($r) => data_get($r, 'geographicView.countryCriterionId'));
                $ids = array_filter(array_map('intval', array_keys($rows)));
                $names = $ids ? collect(self::search($c, 'SELECT geo_target_constant.id, geo_target_constant.name FROM geo_target_constant WHERE geo_target_constant.id IN ('.implode(',', $ids).')'))
                    ->mapWithKeys(fn ($r) => [(string) data_get($r, 'geoTargetConstant.id') => data_get($r, 'geoTargetConstant.name')]) : collect();

                return collect($rows)->map(fn ($m, $k) => ['label' => $names[$k] ?? "Location $k"] + $m)->sortByDesc('impressions')->values()->all();
            })(),
            'landing_pages' => collect(self::sumBy(self::search($c, 'SELECT landing_page_view.unexpanded_final_url, '.self::METRICS." FROM landing_page_view WHERE $during"),
                fn ($r) => data_get($r, 'landingPageView.unexpandedFinalUrl', '')))->map(fn ($m, $url) => ['label' => $url ? preg_replace('/[?#].*$/', '', $url) : '(not set)',
                    'detail' => str_contains($url, '?') ? ['Full URL' => $url] : []] + $m)->sortByDesc('clicks')->values()->all(),
            'search_terms' => array_map(fn ($r) => [
                'label' => data_get($r, 'searchTermView.searchTerm', ''), 'campaign' => $r['campaign']['name'] ?? '', 'ad_group' => $r['adGroup']['name'] ?? '',
                'status' => self::words(data_get($r, 'searchTermView.status')), ...self::m($r),
            ], self::search($c, 'SELECT search_term_view.search_term, search_term_view.status, campaign.name, ad_group.name, '.self::METRICS." FROM search_term_view WHERE $during ORDER BY metrics.impressions DESC LIMIT 500")),
            'conversions' => collect(self::search($c, "SELECT segments.conversion_action_name, metrics.conversions, metrics.conversions_value FROM customer WHERE $during"))
                ->groupBy(fn ($r) => data_get($r, 'segments.conversionActionName', ''))
                ->map(fn ($g, $k) => ['label' => $k ?: 'Unnamed', 'conversions' => $g->sum(fn ($r) => (float) data_get($r, 'metrics.conversions', 0)), 'value' => $g->sum(fn ($r) => (float) data_get($r, 'metrics.conversionsValue', 0))])
                ->sortByDesc('conversions')->values()->all(),
            default => throw new AdsException('Unknown report.'),
        };
    }

    /** Pause or enable a campaign, ad group, ad or keyword. Ad and keyword ids are "adGroupId~id". */
    public static function setStatus(AdConnection $c, string $id, bool $active, string $level = 'campaigns'): void
    {
        [$service, $collection] = match ($level) {
            'campaigns' => ['campaigns', 'campaigns'], 'ad_groups' => ['adGroups', 'adGroups'], 'ads' => ['adGroupAds', 'adGroupAds'], 'keywords' => ['adGroupCriteria', 'adGroupCriteria'],
            default => throw new AdsException('Google Ads cannot pause this from the CRM.'),
        };
        self::post($c, "$service:mutate", ['operations' => [[
            'update' => ['resourceName' => "customers/{$c->external_account_id}/$collection/$id", 'status' => $active ? 'ENABLED' : 'PAUSED'], 'updateMask' => 'status',
        ]]]);
    }

    public static function setBudget(AdConnection $c, string $id, float $amount, string $level = 'campaigns'): void
    {
        $level === 'campaigns' || throw new AdsException('Google Ads budgets belong to campaigns.');
        $b = self::search($c, 'SELECT campaign_budget.resource_name, campaign_budget.explicitly_shared FROM campaign WHERE campaign.id = '.(int) $id)[0]['campaignBudget'] ?? null;
        $b || throw new AdsException('Campaign not found in this Google Ads account.');
        ($b['explicitlyShared'] ?? false) && throw new AdsException('This campaign uses a shared budget. Change it in Google Ads, because it affects other campaigns too.');
        self::post($c, 'campaignBudgets:mutate', ['operations' => [['update' => ['resourceName' => $b['resourceName'], 'amountMicros' => self::micros($amount)], 'updateMask' => 'amount_micros']]]);
    }

    public static function rename(AdConnection $c, string $id, string $name): void
    {
        self::post($c, 'campaigns:mutate', ['operations' => [['update' => ['resourceName' => "customers/{$c->external_account_id}/campaigns/".(int) $id, 'name' => $name], 'updateMask' => 'name']]]);
    }

    /**
     * An ad's editable text ("adGroupId~adId"). Responsive search ads only: other types (images, video, Performance Max) are edited in
     * Google Ads. 'pins' keeps which headline / description is pinned to a position, by its text.
     *
     * @return array{kind:string, headlines:string[], descriptions:string[], final_url:string, path1:string, path2:string, pins:array<string,string>}
     */
    public static function adText(AdConnection $c, string $id): array
    {
        [$group, $ad] = array_map('intval', explode('~', $id) + [1 => 0]);
        $r = self::search($c, 'SELECT ad_group_ad.ad.id, ad_group_ad.ad.type, ad_group_ad.ad.final_urls, ad_group_ad.ad.responsive_search_ad.headlines, '
            .'ad_group_ad.ad.responsive_search_ad.descriptions, ad_group_ad.ad.responsive_search_ad.path1, ad_group_ad.ad.responsive_search_ad.path2 '
            ."FROM ad_group_ad WHERE ad_group.id = $group AND ad_group_ad.ad.id = $ad")[0]['adGroupAd']['ad'] ?? null;
        $r || throw new AdsException('This ad was not found in the Google Ads account.');
        ($r['type'] ?? '') === 'RESPONSIVE_SEARCH_AD' || throw new AdsException('Only responsive search ads can be edited in the CRM. Edit this '.strtolower(self::words($r['type'] ?? 'ad')).' in Google Ads.');
        $rsa = $r['responsiveSearchAd'] ?? [];
        $pins = collect([...$rsa['headlines'] ?? [], ...$rsa['descriptions'] ?? []])->filter(fn ($a) => ! empty($a['pinnedField']))->mapWithKeys(fn ($a) => [$a['text'] => $a['pinnedField']])->all();

        return ['kind' => 'search', 'headlines' => array_column($rsa['headlines'] ?? [], 'text'), 'descriptions' => array_column($rsa['descriptions'] ?? [], 'text'),
            'final_url' => $r['finalUrls'][0] ?? '', 'path1' => $rsa['path1'] ?? '', 'path2' => $rsa['path2'] ?? '', 'pins' => $pins];
    }

    /** Saves new text for a responsive search ad. Google reviews the ad again; a headline or description that keeps its text keeps its pin. */
    public static function updateAd(AdConnection $c, string $id, array $d): void
    {
        $old = self::adText($c, $id);
        $ad = (int) (explode('~', $id)[1] ?? 0);
        $asset = fn (string $t) => array_filter(['text' => $t, 'pinnedField' => $old['pins'][$t] ?? null]);
        self::post($c, 'ads:mutate', ['operations' => [[
            'update' => ['resourceName' => "customers/{$c->external_account_id}/ads/$ad", 'finalUrls' => [$d['final_url']], 'responsiveSearchAd' => [
                'headlines' => array_map($asset, $d['headlines']), 'descriptions' => array_map($asset, $d['descriptions']), 'path1' => $d['path1'] ?? '', 'path2' => $d['path2'] ?? '',
            ]],
            'updateMask' => 'final_urls,responsive_search_ad.headlines,responsive_search_ad.descriptions,responsive_search_ad.path1,responsive_search_ad.path2',
        ]]]);
    }

    /** Removes a campaign, ad group, ad ("adGroupId~adId") or keyword ("adGroupId~criterionId"). Google keeps removed items in reports. */
    public static function remove(AdConnection $c, string $level, string $id): void
    {
        [$service, $collection] = match ($level) {
            'campaigns' => ['campaigns', 'campaigns'], 'ad_groups' => ['adGroups', 'adGroups'], 'ads' => ['adGroupAds', 'adGroupAds'], 'keywords' => ['adGroupCriteria', 'adGroupCriteria'],
            default => [null, null],
        };
        if (! $service) {
            GoogleAdsTargeting::remove($c, $level, $id);

            return;
        }
        self::post($c, "$service:mutate", ['operations' => [['remove' => "customers/{$c->external_account_id}/$collection/".implode('~', array_map('intval', explode('~', $id)))]]]);
    }

    /** Replaces a campaign's targeted (not excluded) criteria of one type with new ones, in one request. */
    private static function replaceCriteria(AdConnection $c, string $campaignId, string $type, array $creates): void
    {
        $cid = (int) $campaignId;
        $old = self::search($c, "SELECT campaign_criterion.criterion_id FROM campaign_criterion WHERE campaign.id = $cid AND campaign_criterion.type = '$type' AND campaign_criterion.negative = FALSE");
        $ops = array_map(fn ($r) => ['remove' => "customers/{$c->external_account_id}/campaignCriteria/$cid~".data_get($r, 'campaignCriterion.criterionId')], $old);
        foreach ($creates as $cr) {
            $ops[] = ['create' => ['campaign' => "customers/{$c->external_account_id}/campaigns/$cid"] + $cr];
        }
        $ops && self::post($c, 'campaignCriteria:mutate', ['operations' => $ops]);
    }

    /** Targets these countries (ISO codes) instead of the campaign's current locations; none = all countries. Exclusions stay. */
    public static function setLocations(AdConnection $c, string $campaignId, array $countries): void
    {
        self::replaceCriteria($c, $campaignId, 'LOCATION', array_values(array_filter(array_map(fn ($iso) => ($geo = \App\Http\Controllers\Crm\Ads\AdCampaignController::COUNTRIES[$iso][1] ?? null)
            ? ['location' => ['geoTargetConstant' => "geoTargetConstants/$geo"]] : null, $countries))));
    }

    /** Targets these languages (language constant ids) instead of the current ones; none = all languages. */
    public static function setLanguages(AdConnection $c, string $campaignId, array $languages): void
    {
        self::replaceCriteria($c, $campaignId, 'LANGUAGE', array_map(fn ($id) => ['language' => ['languageConstant' => 'languageConstants/'.(int) $id]], $languages));
    }

    /** Switches the campaign to Maximise clicks, Maximise conversions or Manual CPC (see Catalog::BID_STRATEGIES). */
    public static function setBidStrategy(AdConnection $c, string $campaignId, string $strategy): void
    {
        $field = \App\Services\Ads\Catalog::BID_STRATEGIES[$strategy][1] ?? throw new AdsException('Unknown bid strategy.');
        $camel = lcfirst(str_replace('_', '', ucwords($field, '_')));
        self::post($c, 'campaigns:mutate', ['operations' => [['update' => ['resourceName' => "customers/{$c->external_account_id}/campaigns/".(int) $campaignId, $camel => (object) []], 'updateMask' => $field]]]);
    }

    /** Sets (or clears, with '') the campaign's tracking URL template. */
    public static function setTracking(AdConnection $c, string $campaignId, string $template): void
    {
        self::post($c, 'campaigns:mutate', ['operations' => [['update' => ['resourceName' => "customers/{$c->external_account_id}/campaigns/".(int) $campaignId, 'trackingUrlTemplate' => $template], 'updateMask' => 'tracking_url_template']]]);
    }

    /** Removes the campaign (Google keeps it as "Removed" with its history; it cannot be enabled again). */
    public static function deleteCampaign(AdConnection $c, string $id): void
    {
        self::post($c, 'campaigns:mutate', ['operations' => [['remove' => "customers/{$c->external_account_id}/campaigns/".(int) $id]]]);
    }

    /** A new standard Search ad group in a campaign, with an optional max CPC (used only by manual CPC bidding). */
    public static function createAdGroup(AdConnection $c, string $campaignId, array $d): string
    {
        $j = self::post($c, 'adGroups:mutate', ['operations' => [['create' => array_filter([
            'name' => $d['name'], 'campaign' => "customers/{$c->external_account_id}/campaigns/".(int) $campaignId, 'status' => $d['active'] ? 'ENABLED' : 'PAUSED',
            'type' => 'SEARCH_STANDARD', 'cpcBidMicros' => isset($d['bid']) ? self::micros((float) $d['bid']) : null,
        ])]]]);

        return basename((string) data_get($j, 'results.0.resourceName'));
    }

    /** Adds keywords to an ad group; one request, so either all are added or none. */
    public static function addKeywords(AdConnection $c, string $adGroupId, array $keywords, string $match): void
    {
        self::post($c, 'adGroupCriteria:mutate', ['operations' => array_map(fn ($k) => ['create' => [
            'adGroup' => "customers/{$c->external_account_id}/adGroups/".(int) $adGroupId, 'status' => 'ENABLED', 'keyword' => ['text' => $k, 'matchType' => strtoupper($match)],
        ]], $keywords)]);
    }

    /** Ad groups to offer when adding keywords. @return array<string, string> id => "Campaign › Ad group" */
    public static function adGroupChoices(AdConnection $c, ?string $campaign = null): array
    {
        return collect(self::search($c, "SELECT ad_group.id, ad_group.name, campaign.name FROM ad_group WHERE ad_group.status != 'REMOVED' AND campaign.status != 'REMOVED'"
            .self::campaignWhere($campaign)." AND ad_group.type = 'SEARCH_STANDARD' ORDER BY campaign.name, ad_group.name LIMIT 1000"))
            ->mapWithKeys(fn ($r) => [(string) $r['adGroup']['id'] => ($r['campaign']['name'] ?? '').' › '.($r['adGroup']['name'] ?? '')])->all();
    }

    /** The bidding strategy field of a new campaign from the builder's "what do you want to focus on" (or the simple form's goal). */
    private static function bidding(array $d): array
    {
        $cap = ! empty($d['max_cpc']) ? ['cpcBidCeilingMicros' => self::micros((float) $d['max_cpc'])] : [];

        return match ($d['bid_focus'] ?? ($d['goal'] === 'leads' ? 'conversions' : 'clicks')) {
            'conversions' => ['maximizeConversions' => ! empty($d['target_cpa']) ? ['targetCpaMicros' => self::micros((float) $d['target_cpa'])] : (object) []],
            'conversion_value' => ['maximizeConversionValue' => ! empty($d['target_roas']) ? ['targetRoas' => round((float) $d['target_roas'] / 100, 4)] : (object) []],
            'impression_share' => ['targetImpressionShare' => [
                'location' => ['anywhere' => 'ANYWHERE_ON_PAGE', 'top' => 'TOP_OF_PAGE', 'absolute_top' => 'ABSOLUTE_TOP_OF_PAGE'][$d['is_location'] ?? 'anywhere'],
                'locationFractionMicros' => (string) ((int) round((float) ($d['is_percent'] ?? 50) * 10000)),
            ] + $cap],
            default => ['targetSpend' => $cap ?: (object) []],   // Maximise clicks
        };
    }

    /**
     * A Search campaign with its own daily budget, bidding, networks, locations, languages, dates, one ad group with keywords and a responsive
     * search ad, all in one atomic request (temporary negative ids link the parts): either everything is created or nothing is. Paused unless
     * $d['start_now']. The Google builder fills every setting; the simple form leaves most out and gets Google's defaults.
     */
    public static function createCampaign(AdConnection $c, array $d): string
    {
        $cid = $c->external_account_id;
        [$budget, $campaign, $group] = ["customers/$cid/campaignBudgets/-1", "customers/$cid/campaigns/-2", "customers/$cid/adGroups/-3"];
        $ops = [
            ['campaignBudgetOperation' => ['create' => ['resourceName' => $budget, 'name' => $d['name'].' budget '.now()->format('YmdHis'), 'explicitlyShared' => false]
                + (($d['budget_type'] ?? 'daily') === 'total'   // campaign total budget: spent over the campaign's dates
                    ? ['totalAmountMicros' => self::micros($d['budget']), 'period' => 'CUSTOM_PERIOD']
                    : ['amountMicros' => self::micros($d['budget']), 'deliveryMethod' => 'STANDARD'])]],
            ['campaignOperation' => ['create' => array_filter([
                'resourceName' => $campaign, 'name' => $d['name'], 'status' => ! empty($d['start_now']) ? 'ENABLED' : 'PAUSED', 'advertisingChannelType' => 'SEARCH', 'campaignBudget' => $budget,
                ...self::bidding($d),
                'networkSettings' => ['targetGoogleSearch' => true, 'targetSearchNetwork' => (bool) ($d['search_partners'] ?? true),
                    'targetContentNetwork' => (bool) ($d['display_network'] ?? false), 'targetPartnerSearchNetwork' => false],
                'geoTargetTypeSetting' => ['positiveGeoTargetType' => ($d['location_option'] ?? '') === 'presence' ? 'PRESENCE' : 'PRESENCE_OR_INTEREST'],
                'startDateTime' => ! empty($d['start_date']) ? \Illuminate\Support\Carbon::parse($d['start_date'])->format('Y-m-d 00:00:00') : null,
                'endDateTime' => ! empty($d['end_date']) ? \Illuminate\Support\Carbon::parse($d['end_date'])->format('Y-m-d 23:59:59') : null,
                'containsEuPoliticalAdvertising' => 'DOES_NOT_CONTAIN_EU_POLITICAL_ADVERTISING',
                'adServingOptimizationStatus' => isset($d['ad_rotation']) ? ($d['ad_rotation'] === 'rotate' ? 'ROTATE_INDEFINITELY' : 'OPTIMIZE') : null,
                'trackingUrlTemplate' => ($d['tracking'] ?? '') ?: null, 'finalUrlSuffix' => ($d['url_suffix'] ?? '') ?: null,
                'urlCustomParameters' => ($d['url_params'] ?? []) ?: null,
                'aiMaxSetting' => isset($d['ai_max']) ? ['enableAiMax' => (bool) $d['ai_max']] : null,
                'assetAutomationSettings' => ! empty($d['ai_max']) ? [
                    ['assetAutomationType' => 'TEXT_ASSET_AUTOMATION', 'assetAutomationStatus' => ! empty($d['ai_text']) ? 'OPTED_IN' : 'OPTED_OUT'],
                    ['assetAutomationType' => 'FINAL_URL_EXPANSION_TEXT_ASSET_AUTOMATION', 'assetAutomationStatus' => ! empty($d['ai_url']) ? 'OPTED_IN' : 'OPTED_OUT'],
                ] : null,
            ], fn ($v) => $v !== null)]],
        ];
        $criterion = fn (array $what) => ['campaignCriterionOperation' => ['create' => ['campaign' => $campaign] + $what]];
        foreach ($d['countries'] ?? [] as $iso) {   // country criterion id = 2000 + ISO 3166 numeric code
            ($geo = \App\Http\Controllers\Crm\Ads\AdCampaignController::COUNTRIES[$iso][1] ?? null) && $ops[] = $criterion(['location' => ['geoTargetConstant' => "geoTargetConstants/$geo"]]);
        }
        foreach ($d['geo_ids'] ?? [] as $geo) {   // places found with the location search
            $ops[] = $criterion(['location' => ['geoTargetConstant' => 'geoTargetConstants/'.(int) $geo]]);
        }
        foreach ($d['languages'] ?? [] as $lang) {
            $ops[] = $criterion(['language' => ['languageConstant' => 'languageConstants/'.(int) $lang]]);
        }
        foreach ($d['audience_lists'] ?? [] as $list) {   // the account's data segments (observed: the campaign still reaches everyone)
            $ops[] = $criterion(['userList' => ['userList' => "customers/$cid/userLists/".(int) $list]]);
        }
        foreach ($d['schedule'] ?? [] as [$day, $from, $to]) {
            $ops[] = $criterion(['adSchedule' => ['dayOfWeek' => $day, 'startHour' => $from, 'startMinute' => 'ZERO', 'endHour' => $to, 'endMinute' => 'ZERO']]);
        }
        if (! empty($d['headlines'])) {
            $ops[] = ['adGroupOperation' => ['create' => ['resourceName' => $group, 'campaign' => $campaign, 'name' => ($d['ad_group_name'] ?? '') ?: $d['name'].' ad group', 'status' => 'ENABLED', 'type' => 'SEARCH_STANDARD']]];
            foreach ($d['keywords'] as $k) {
                $ops[] = ['adGroupCriterionOperation' => ['create' => ['adGroup' => $group, 'status' => 'ENABLED', 'keyword' => ['text' => $k, 'matchType' => strtoupper($d['match'] ?? 'phrase')]]]];
            }
            $ops[] = ['adGroupAdOperation' => ['create' => ['adGroup' => $group, 'status' => 'ENABLED', 'ad' => ['finalUrls' => [$d['website']], 'responsiveSearchAd' => array_filter([
                'headlines' => array_map(fn ($t) => ['text' => $t], $d['headlines']), 'descriptions' => array_map(fn ($t) => ['text' => $t], $d['descriptions']),
                'path1' => ($d['path1'] ?? '') ?: null, 'path2' => ($d['path1'] ?? '') && ($d['path2'] ?? '') ? $d['path2'] : null,
            ])]]]];
        }
        // "Ways to reach your goal": a call asset, and a lead form whose leads Google delivers to the CRM's webhook for this account
        $goals = $d['goals'] ?? [];
        if (in_array('calls', $goals, true)) {
            $ops[] = ['assetOperation' => ['create' => ['resourceName' => "customers/$cid/assets/-4", 'callAsset' => ['countryCode' => strtoupper($d['call_country']), 'phoneNumber' => $d['call_phone']]]]];
            $ops[] = ['campaignAssetOperation' => ['create' => ['campaign' => $campaign, 'asset' => "customers/$cid/assets/-4", 'fieldType' => 'CALL']]];
        }
        if (in_array('lead_form', $goals, true)) {
            $ops[] = ['assetOperation' => ['create' => ['resourceName' => "customers/$cid/assets/-5", 'name' => $d['name'].' lead form '.now()->format('YmdHis'), 'leadFormAsset' => array_filter([
                'businessName' => $d['lf_business'], 'headline' => $d['lf_headline'], 'description' => $d['lf_description'], 'privacyPolicyUrl' => $d['lf_privacy'],
                'callToActionType' => $d['lf_cta'], 'callToActionDescription' => ($d['lf_cta_text'] ?? '') ?: null,
                'fields' => array_map(fn ($q) => ['inputType' => $q], $d['lf_questions']),
                'deliveryMethods' => [['webhook' => ['advertiserWebhookUrl' => url('/api/webhooks/ad-manager/google/'.$c->webhook_token), 'googleSecret' => $c->webhook_token, 'payloadSchemaVersion' => 3]]],
            ])]]];
            $ops[] = ['campaignAssetOperation' => ['create' => ['campaign' => $campaign, 'asset' => "customers/$cid/assets/-5", 'fieldType' => 'LEAD_FORM']]];
        }
        // ad assets of the campaign: business name and logo, images, sitelinks, callouts (temporary ids from -6 down)
        $tmp = -6;
        $asset = function (array $body, string $field) use (&$ops, &$tmp, $cid, $campaign, $d) {
            $res = "customers/$cid/assets/".$tmp--;
            $ops[] = ['assetOperation' => ['create' => ['resourceName' => $res] + $body]];
            $ops[] = ['campaignAssetOperation' => ['create' => ['campaign' => $campaign, 'asset' => $res, 'fieldType' => $field]]];
        };
        ($d['business_name'] ?? '') && $asset(['textAsset' => ['text' => $d['business_name']]], 'BUSINESS_NAME');
        ! empty($d['logo_data']) && $asset(['name' => $d['name'].' logo '.now()->format('YmdHis'), 'imageAsset' => ['data' => $d['logo_data']]], 'BUSINESS_LOGO');
        foreach ($d['image_assets'] ?? [] as $i => $img) {
            $asset(['name' => $d['name'].' image '.($i + 1).' '.now()->format('YmdHis'), 'imageAsset' => ['data' => $img['data']]], $img['field']);
        }
        foreach ($d['sitelinks'] ?? [] as $sl) {
            $asset(['sitelinkAsset' => array_filter(['linkText' => $sl['text'], 'description1' => $sl['description1'], 'description2' => $sl['description2']]), 'finalUrls' => [$sl['url']]], 'SITELINK');
        }
        foreach ($d['callouts'] ?? [] as $text) {
            $asset(['calloutAsset' => ['calloutText' => $text]], 'CALLOUT');
        }
        $c->token();   // renewed first if needed, so only the create itself can leave it unclear whether a campaign exists
        $j = AdsException::creating(fn () => self::post($c, 'googleAds:mutate', ['mutateOperations' => $ops]),
            'Google did not answer, so the campaign may already have been created ('.(! empty($d['start_now']) ? 'and may be running' : 'paused').'). Check Google Ads before you publish it again.');
        $id = basename((string) data_get($j, 'mutateOperationResponses.1.campaignResult.resourceName'));

        self::$warnings = [];
        if (! empty($d['new_customers']) && $id) {   // customer acquisition is a lifecycle goal of the campaign, set once it exists
            try {
                self::post($c, 'campaignLifecycleGoal:configureCampaignLifecycleGoals', ['operation' => ['create' => [
                    'campaign' => "customers/$cid/campaigns/$id", 'customerAcquisitionGoalSettings' => ['optimizationMode' => 'BID_HIGHER_FOR_NEW_CUSTOMER'],
                ]]]);
            } catch (\Throwable $e) {
                self::$warnings[] = '"Optimise for new customers" could not be set ('.AdsException::reason($e).'). Turn it on in the campaign\'s settings in Google Ads.';
            }
        }

        return $id;
    }

    /**
     * Keyword ideas from Google's Keyword Planner for a web page and/or products and services, in the account's language and locations.
     * Needs Basic (or higher) API access; Google says so when the account lacks it.
     *
     * @return array<int, array{text:string, searches:?int, competition:string}>
     */
    public static function keywordIdeas(AdConnection $c, ?string $url, array $seeds, array $geoIds = [], int $language = 1000): array
    {
        $body = array_filter([
            'language' => 'languageConstants/'.$language, 'keywordPlanNetwork' => 'GOOGLE_SEARCH',
            'geoTargetConstants' => array_map(fn ($g) => 'geoTargetConstants/'.(int) $g, $geoIds) ?: null,
            ...match (true) {
                $url && $seeds => ['keywordAndUrlSeed' => ['url' => $url, 'keywords' => $seeds]],
                (bool) $url => ['urlSeed' => ['url' => $url]],
                default => ['keywordSeed' => ['keywords' => $seeds]],
            },
        ]);
        $rows = AdConnection::http($c->token())->post(self::api("/customers/{$c->external_account_id}:generateKeywordIdeas"), $body + ['pageSize' => 50])->throw()->json('results', []);

        return array_map(fn ($r) => ['text' => (string) ($r['text'] ?? ''), 'searches' => isset($r['keywordIdeaMetrics']['avgMonthlySearches']) ? (int) $r['keywordIdeaMetrics']['avgMonthlySearches'] : null,
            'competition' => self::words($r['keywordIdeaMetrics']['competition'] ?? '')], array_slice($rows, 0, 50));
    }

    /** Parts of the last createCampaign that Google did not take, for the success message. @var string[] */
    public static array $warnings = [];

    /** Campaign drafts made in Google Ads (changes tested on a copy before they are applied). */
    public static function platformDrafts(AdConnection $c): array
    {
        $names = collect(self::search($c, 'SELECT campaign.id, campaign.name FROM campaign'))->mapWithKeys(fn ($r) => [(string) $r['campaign']['id'] => $r['campaign']['name'] ?? '']);

        return array_map(fn ($r) => [
            'name' => data_get($r, 'campaignDraft.name', ''), 'status' => self::words(data_get($r, 'campaignDraft.status')),
            'campaign' => $names[basename((string) data_get($r, 'campaignDraft.baseCampaign'))] ?? '',
        ], self::search($c, 'SELECT campaign_draft.name, campaign_draft.status, campaign_draft.base_campaign FROM campaign_draft LIMIT 200'));
    }

    /** Each campaign's settings: type, bidding, budget, networks, locations and languages. */
    public static function campaignSettings(AdConnection $c): array
    {
        $crit = self::search($c, 'SELECT campaign.id, campaign_criterion.type, campaign_criterion.negative, campaign_criterion.location.geo_target_constant, '
            ."campaign_criterion.language.language_constant FROM campaign_criterion WHERE campaign_criterion.type IN ('LOCATION', 'LANGUAGE') AND campaign.status != 'REMOVED'");
        $id = fn ($r, $path) => ($v = data_get($r, $path)) ? (int) basename($v) : null;
        $geoIds = array_values(array_unique(array_filter(array_map(fn ($r) => $id($r, 'campaignCriterion.location.geoTargetConstant'), $crit))));
        $langIds = array_values(array_unique(array_filter(array_map(fn ($r) => $id($r, 'campaignCriterion.language.languageConstant'), $crit))));
        $geo = $geoIds ? collect(self::search($c, 'SELECT geo_target_constant.id, geo_target_constant.name FROM geo_target_constant WHERE geo_target_constant.id IN ('.implode(',', array_slice($geoIds, 0, 500)).')'))
            ->mapWithKeys(fn ($r) => [(int) data_get($r, 'geoTargetConstant.id') => data_get($r, 'geoTargetConstant.name')]) : collect();
        $lang = $langIds ? collect(self::search($c, 'SELECT language_constant.id, language_constant.name FROM language_constant WHERE language_constant.id IN ('.implode(',', $langIds).')'))
            ->mapWithKeys(fn ($r) => [(int) data_get($r, 'languageConstant.id') => data_get($r, 'languageConstant.name')]) : collect();
        $by = collect($crit)->groupBy(fn ($r) => (string) $r['campaign']['id']);
        $list = fn ($rows, $path, $names) => $rows->map(function ($r) use ($id, $path, $names) {
            $n = $names[$id($r, $path)] ?? null;

            return $n ? (data_get($r, 'campaignCriterion.negative') ? "not $n" : $n) : null;
        })->filter()->unique()->values();
        $short = fn ($v, $all) => $v->isEmpty() ? $all : $v->take(4)->implode(', ').($v->count() > 4 ? ' +'.($v->count() - 4) : '');

        return array_map(function ($r) use ($by, $list, $short, $geo, $lang) {
            $cid = (string) $r['campaign']['id'];
            $cr = $by->get($cid, collect());
            $ns = $r['campaign']['networkSettings'] ?? [];

            return [
                'id' => $cid, 'name' => $r['campaign']['name'] ?? '', ...self::status($r['campaign']['status'] ?? null),
                'type' => self::words($r['campaign']['advertisingChannelType'] ?? ''), 'bid' => self::words($r['campaign']['biddingStrategyType'] ?? ''),
                'budget' => isset($r['campaignBudget']['amountMicros']) ? number_format($r['campaignBudget']['amountMicros'] / 1e6, 2).' / day'.(data_get($r, 'campaignBudget.explicitlyShared') ? ' (shared)' : '') : '—',
                'delivery' => self::words(data_get($r, 'campaignBudget.deliveryMethod')),
                'networks' => implode(', ', array_keys(array_filter(['Google Search' => $ns['targetGoogleSearch'] ?? false, 'Search partners' => $ns['targetSearchNetwork'] ?? false,
                    'Display Network' => $ns['targetContentNetwork'] ?? false]))) ?: '—',
                'locations' => $short($list($cr->filter(fn ($x) => data_get($x, 'campaignCriterion.type') === 'LOCATION'), 'campaignCriterion.location.geoTargetConstant', $geo), 'All countries and territories'),
                'languages' => $short($list($cr->filter(fn ($x) => data_get($x, 'campaignCriterion.type') === 'LANGUAGE'), 'campaignCriterion.language.languageConstant', $lang), 'All languages'),
            ];
        }, self::search($c, 'SELECT campaign.id, campaign.name, campaign.status, campaign.advertising_channel_type, campaign.bidding_strategy_type, campaign.network_settings.target_google_search, '
            .'campaign.network_settings.target_search_network, campaign.network_settings.target_content_network, campaign_budget.amount_micros, campaign_budget.explicitly_shared, '
            ."campaign_budget.delivery_method FROM campaign WHERE campaign.status != 'REMOVED' ORDER BY campaign.name LIMIT 1000"));
    }

    /**
     * Lead form submissions since $since (Google keeps them for a limited time), newest first, in the shape AdLeads::receive takes.
     *
     * @return array<int, array{id:string, at:?string, answers:array, info:array}>
     */
    public static function leadSubmissions(AdConnection $c, \Carbon\CarbonInterface $since): array
    {
        $rows = self::search($c, 'SELECT lead_form_submission_data.id, lead_form_submission_data.asset, lead_form_submission_data.campaign, lead_form_submission_data.ad_group, '
            .'lead_form_submission_data.ad_group_ad, lead_form_submission_data.gclid, lead_form_submission_data.submission_date_time, '
            .'lead_form_submission_data.lead_form_submission_fields, lead_form_submission_data.custom_lead_form_submission_fields '
            ."FROM lead_form_submission_data WHERE lead_form_submission_data.submission_date_time >= '".$since->format('Y-m-d H:i:s')."'");
        if (! $rows) {
            return [];
        }
        $names = fn (string $q, string $id, string $name) => collect(rescue(fn () => self::search($c, $q), [], false))->mapWithKeys(fn ($r) => [(string) data_get($r, $id) => data_get($r, $name)]);
        $campaigns = $names('SELECT campaign.id, campaign.name FROM campaign', 'campaign.id', 'campaign.name');
        $groups = $names('SELECT ad_group.id, ad_group.name FROM ad_group', 'adGroup.id', 'adGroup.name');
        $forms = $names("SELECT asset.id, asset.name, asset.lead_form_asset.headline FROM asset WHERE asset.type = 'LEAD_FORM'", 'asset.id', 'asset.leadFormAsset.headline');
        $last = fn (?string $res) => $res ? (string) last(explode('/', $res)) : null;

        return collect($rows)->map(function ($r) use ($campaigns, $groups, $forms, $last) {
            $d = $r['leadFormSubmissionData'] ?? [];
            $answers = [];
            foreach ($d['leadFormSubmissionFields'] ?? [] as $f) {
                $key = strtolower((string) ($f['fieldType'] ?? ''));
                $answers[] = ['key' => $key, 'label' => ucfirst(str_replace('_', ' ', $key)), 'value' => mb_substr((string) ($f['fieldValue'] ?? ''), 0, 2000)];
            }
            foreach ($d['customLeadFormSubmissionFields'] ?? [] as $f) {
                $q = (string) ($f['questionText'] ?? 'Question');
                $answers[] = ['key' => \Illuminate\Support\Str::snake(\Illuminate\Support\Str::limit($q, 60, '')), 'label' => $q, 'value' => mb_substr((string) ($f['fieldValue'] ?? ''), 0, 2000)];
            }
            $campaign = $last($d['campaign'] ?? null);
            $group = $last($d['adGroup'] ?? null);
            $form = $last($d['asset'] ?? null);
            $ad = ($x = $last($d['adGroupAd'] ?? null)) && str_contains($x, '~') ? explode('~', $x)[1] : null;

            return [
                'id' => (string) ($d['id'] ?? ''), 'at' => $d['submissionDateTime'] ?? null, 'answers' => $answers,
                'info' => array_filter(['campaign_id' => $campaign, 'campaign' => $campaigns[$campaign] ?? null, 'ad_group_id' => $group, 'ad_group' => $groups[$group] ?? null,
                    'ad_id' => $ad, 'form_id' => $form, 'form' => $forms[$form] ?? null, 'gclid' => $d['gclid'] ?? null]),
            ];
        })->filter(fn ($l) => $l['id'] !== '')->sortByDesc('at')->values()->all();
    }

    /** The account's lead forms, and whether each already sends its leads to this account's CRM webhook. */
    public static function leadForms(AdConnection $c): array
    {
        $hook = url('/api/webhooks/ad-manager/google/'.$c->webhook_token);
        $rows = self::search($c, "SELECT asset.id, asset.name, asset.resource_name, asset.lead_form_asset.headline, asset.lead_form_asset.business_name, asset.lead_form_asset.delivery_methods FROM asset WHERE asset.type = 'LEAD_FORM'");

        return array_map(fn ($r) => [
            'id' => (string) data_get($r, 'asset.id'), 'resource' => data_get($r, 'asset.resourceName'),
            'name' => data_get($r, 'asset.leadFormAsset.headline') ?: data_get($r, 'asset.name') ?: 'Lead form '.data_get($r, 'asset.id'),
            'business' => data_get($r, 'asset.leadFormAsset.businessName'), 'methods' => data_get($r, 'asset.leadFormAsset.deliveryMethods', []),
            'connected' => collect(data_get($r, 'asset.leadFormAsset.deliveryMethods', []))->contains(fn ($m) => data_get($m, 'webhook.advertiserWebhookUrl') === $hook),
        ], $rows);
    }

    /**
     * Adds this account's CRM webhook to every lead form that lacks it (other delivery methods are kept), so new leads arrive by
     * themselves. @return array{done:int, failed:array<string,string>} form name => why Google refused
     */
    public static function connectLeadForms(AdConnection $c): array
    {
        $hook = ['webhook' => ['advertiserWebhookUrl' => url('/api/webhooks/ad-manager/google/'.$c->webhook_token), 'googleSecret' => $c->webhook_token, 'payloadSchemaVersion' => 3]];
        $done = 0;
        $failed = [];
        foreach (array_filter(self::leadForms($c), fn ($f) => ! $f['connected']) as $f) {
            try {
                self::post($c, 'assets:mutate', ['operations' => [['update' => ['resourceName' => $f['resource'], 'leadFormAsset' => ['deliveryMethods' => [...$f['methods'], $hook]]],
                    'updateMask' => 'lead_form_asset.delivery_methods']]]);
                $done++;
            } catch (\Throwable $e) {
                $failed[$f['name']] = AdsException::reason($e);
            }
        }

        return ['done' => $done, 'failed' => $failed];
    }

    public static function manageUrl(AdConnection $c): string
    {
        return 'https://ads.google.com/aw/campaigns';
    }
}
