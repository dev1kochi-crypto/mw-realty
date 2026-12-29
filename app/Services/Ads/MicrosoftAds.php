<?php

namespace App\Services\Ads;

use App\Models\AdConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Microsoft Advertising (Bing) API v13 over its JSON REST interface. Metrics come from the Reporting API (asynchronous CSV reports). */
class MicrosoftAds
{
    private const CUSTOMER = 'https://clientcenter.api.bingads.microsoft.com/CustomerManagement/v13';

    private const CAMPAIGN = 'https://campaign.api.bingads.microsoft.com/CampaignManagement/v13';

    private const REPORTING = 'https://reporting.api.bingads.microsoft.com/Reporting/v13';

    private const INSIGHT = 'https://adinsight.api.bingads.microsoft.com/AdInsight/v13';

    /** RetrieveRecommendations types => what Microsoft Advertising calls them. */
    private const RECOMMENDATIONS = [
        'CAMPAIGN_BUDGET' => 'Raise your budget', 'KEYWORD' => 'Add new keywords', 'ADD_BROAD_MATCH_KEYWORD' => 'Use broad match keywords',
        'RESPONSIVE_SEARCH_AD' => 'Add responsive search ads', 'RESPONSIVE_SEARCH_AD_ASSET' => 'Improve responsive search ads',
        'REMOVE_CONFLICTING_NEGATIVE_KEYWORD' => 'Remove conflicting negative keywords',
    ];

    private const TYPES = ['Search', 'Shopping', 'Audience', 'PerformanceMax'];

    public static function configured(): bool
    {
        return (bool) config('services.microsoft_ads.developer_token') && (self::microsoftSignIn() || self::googleSignIn());
    }

    /** Sign in with a Microsoft account (Microsoft identity platform: an Azure app registration). */
    public static function microsoftSignIn(): bool
    {
        return (bool) (config('services.microsoft_ads.client_id') && config('services.microsoft_ads.client_secret'));
    }

    /** Sign in with Google: Microsoft Advertising users whose login is a Google account (Google OAuth; the API gets "IdentityProvider: Google"). */
    public static function googleSignIn(): bool
    {
        return (bool) (config('services.microsoft_ads.google_client_id') && config('services.microsoft_ads.google_client_secret'));
    }

    /** How this sign-in is done: 'google' or 'microsoft', chosen on the Connect page (kept in the session until the callback). */
    private static function via(): string
    {
        return session('ads_ms_idp') === 'google' ? 'google' : 'microsoft';
    }

    /** Headers that say which identity provider issued the token: Google-issued tokens need "IdentityProvider: Google". */
    private static function idpHeaders(?string $idp): array
    {
        return $idp === 'google' ? ['IdentityProvider' => 'Google'] : [];
    }

    private static function login(string $path): string
    {
        return 'https://login.microsoftonline.com/'.config('services.microsoft_ads.tenant').'/oauth2/v2.0/'.$path;
    }

    public static function authUrl(string $redirect, string $state): string
    {
        if (self::via() === 'google') {
            return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
                'client_id' => config('services.microsoft_ads.google_client_id'), 'redirect_uri' => $redirect, 'response_type' => 'code', 'state' => $state,
                // openid email (not Microsoft's example "profile email"): Google echoes the granted scopes in the callback address, and
                // the live server's firewall refuses one containing "userinfo.profile" (403). The email identifies the Microsoft Advertising user.
                'scope' => 'openid email', 'access_type' => 'offline', 'prompt' => 'consent',   // offline + consent: a refresh token
            ]);
        }

        return self::login('authorize').'?'.http_build_query([
            'client_id' => config('services.microsoft_ads.client_id'), 'redirect_uri' => $redirect, 'response_type' => 'code', 'state' => $state,
            'scope' => 'https://ads.microsoft.com/msads.manage offline_access',
        ]);
    }

    public static function connect(string $code, string $redirect): array
    {
        $c = config('services.microsoft_ads');
        $idp = self::via();
        $t = $idp === 'google'
            ? Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'code' => $code, 'client_id' => $c['google_client_id'], 'client_secret' => $c['google_client_secret'], 'redirect_uri' => $redirect, 'grant_type' => 'authorization_code',
            ])->throw()->json()
            : Http::asForm()->post(self::login('token'), [
                'code' => $code, 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'], 'redirect_uri' => $redirect, 'grant_type' => 'authorization_code',
                'scope' => 'https://ads.microsoft.com/msads.manage offline_access',
            ])->throw()->json();

        // GetAccountsInfo: every account this login can use. The CustomerId each campaign call needs is looked up per account on first use (account()).
        $info = AdConnection::http($t['access_token'])->withHeaders(['DeveloperToken' => $c['developer_token']] + self::idpHeaders($idp))
            ->post(self::CUSTOMER.'/AccountsInfo/Query', ['CustomerId' => null, 'OnlyParentAccounts' => false])
            ->throw()->json('AccountsInfo', []);

        return [
            'access_token' => $t['access_token'], 'refresh_token' => $t['refresh_token'] ?? null,   // Microsoft rotates refresh tokens: always save the newest
            'expires_at' => now()->addSeconds((int) ($t['expires_in'] ?? 3600)),
            'meta' => ['accounts' => array_map(fn ($a) => ['id' => (string) $a['Id'], 'name' => ($a['Name'] ?? '') ?: (string) $a['Id'], 'currency' => null], $info), 'ms_idp' => $idp],
        ];
    }

    /** A new access token. $c says which provider issued the refresh token (a Google sign-in renews at Google). */
    public static function refresh(string $refreshToken, ?AdConnection $conn = null): array
    {
        $c = config('services.microsoft_ads');
        if (($conn?->meta['ms_idp'] ?? null) === 'google') {   // Google keeps the same refresh token (none in the answer)
            return Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'refresh_token' => $refreshToken, 'client_id' => $c['google_client_id'], 'client_secret' => $c['google_client_secret'], 'grant_type' => 'refresh_token',
            ])->throw()->json();
        }

        return Http::asForm()->post(self::login('token'), [
            'refresh_token' => $refreshToken, 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'], 'grant_type' => 'refresh_token',
            'scope' => 'https://ads.microsoft.com/msads.manage offline_access',
        ])->throw()->json();
    }

    /** One API call. Batch calls answer 200 with PartialErrors when an item failed, so those count as failures too. */
    private static function call(AdConnection $c, string $method, string $url, array|\stdClass $body, bool $withAccount = true): array   // stdClass: an empty JSON object ({})
    {
        $h = ['DeveloperToken' => config('services.microsoft_ads.developer_token')] + self::idpHeaders($c->meta['ms_idp'] ?? null);
        if ($withAccount) {
            $h += ['CustomerId' => self::account($c)['customer_id'], 'CustomerAccountId' => $c->external_account_id];
        }
        $res = AdConnection::http($c->token())->withHeaders($h)->send($method, $url, ['json' => $body]);
        $j = $res->json() ?? [];
        $res->failed() && throw new AdsException(data_get($j, 'OperationErrors.0.Message') ?? data_get($j, 'BatchErrors.0.Message') ?? $j['Message'] ?? 'Microsoft Advertising answered HTTP '.$res->status().'.', $res->status());
        if ($e = collect($j['PartialErrors'] ?? [])->filter()->first()) {
            throw new AdsException($e['Message'] ?? $e['ErrorCode'] ?? 'Microsoft Advertising refused the change.');
        }

        return $j;
    }

    /** The account's customer id, time zone and currency (GetAccount), kept in the connection after the first lookup. */
    private static function account(AdConnection $c): array
    {
        $id = $c->external_account_id;
        if (! isset($c->meta['ms'][$id])) {
            $a = self::call($c, 'POST', self::CUSTOMER.'/Account/Query', ['AccountId' => (int) $id], false)['Account'] ?? [];
            $meta = $c->meta;
            $meta['ms'][$id] = ['customer_id' => (string) ($a['ParentCustomerId'] ?? ''), 'time_zone' => $a['TimeZone'] ?? null];
            $c->meta = $meta;
            $c->currency = isset($a['CurrencyCode']) ? substr($a['CurrencyCode'], 0, 3) : $c->currency;
            $c->save();
        }

        return $c->meta['ms'][$id];
    }

    public static function details(AdConnection $c): array
    {
        $a = self::call($c, 'POST', self::CUSTOMER.'/Account/Query', ['AccountId' => (int) $c->external_account_id], false)['Account'] ?? [];

        return array_filter(['name' => $a['Name'] ?? null, 'currency' => isset($a['CurrencyCode']) ? substr($a['CurrencyCode'], 0, 3) : null]);
    }

    private static function words(?string $s): string
    {
        return trim(preg_replace('/(?<!^)[A-Z]/', ' $0', (string) $s));
    }

    private static function state(?string $s): array
    {
        return ['active' => in_array($s, ['Active', 'BudgetPaused'], true), 'status' => self::words($s ?: 'Unknown')];
    }

    private static function row(array $r): array
    {
        return [
            'id' => (string) $r['Id'], 'name' => $r['Name'] ?? '', 'type' => (string) ($r['CampaignType'] ?? 'Search'), ...self::state($r['Status'] ?? ''),
            'budget' => isset($r['DailyBudget']) ? (float) $r['DailyBudget'] : null,
            'budget_note' => ! empty($r['BudgetId']) ? 'Shared budget: change it in Microsoft Advertising' : null,
            'bid' => self::words($r['BiddingScheme']['Type'] ?? ''),
            'budget_type' => self::words($r['BudgetType'] ?? ''), 'time_zone' => self::words($r['TimeZone'] ?? ''),
            'languages' => implode(', ', (array) ($r['Languages'] ?? [])) ?: 'All',
            'clicks' => null, 'impressions' => null, 'cost' => null, 'conversions' => null,   // filled from the performance report
        ];
    }

    /** Campaigns of every type, each type asked for on its own (one type per request is the safe form of this flags field). */
    private static function campaignList(AdConnection $c): array
    {
        return $c->remember('ms-campaigns', function () use ($c) {
            $rows = [];
            foreach (self::TYPES as $type) {
                try {
                    $j = self::call($c, 'POST', self::CAMPAIGN.'/Campaigns/QueryByAccountId', ['AccountId' => (int) $c->external_account_id, 'CampaignType' => $type]);
                } catch (AdsException $e) {
                    if ($type === 'Search') {
                        throw $e;
                    }
                    continue;   // a type the account cannot use
                }
                foreach ($j['Campaigns'] ?? [] as $r) {
                    $rows[(string) $r['Id']] = self::row($r + ['CampaignType' => $type]);
                }
            }

            return $rows;
        }, 300);
    }

    /** Campaigns with the period's metrics. Metrics stay null (dashes) when the report was not ready in time. */
    public static function campaigns(AdConnection $c, Period $p): array
    {
        $rows = self::campaignList($c);
        try {
            $stats = self::stats($c, $p);
        } catch (AdsException $e) {
            report($e);
            $stats = null;   // the list still shows, with dashes for the numbers
        }
        foreach ($rows as $id => &$row) {
            $s = $stats[$id] ?? ($stats === null ? null : ['clicks' => 0, 'impressions' => 0, 'cost' => 0.0, 'conversions' => 0.0]);
            $s && $row = array_merge($row, $s);
        }
        unset($row);

        return array_values(collect($rows)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->all());
    }

    /** Each campaign's settings (from the campaign list: no report needed). */
    public static function campaignSettings(AdConnection $c): array
    {
        return array_values(collect(self::campaignList($c))->map(fn ($r) => array_merge($r, [
            'budget' => $r['budget'] !== null ? number_format($r['budget'], 2).' / day' : ($r['budget_note'] ?? '—'),
        ]))->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->all());
    }

    public static function campaign(AdConnection $c, string $id, Period $p): ?array
    {
        return collect(self::campaigns($c, $p))->firstWhere('id', (string) (int) $id);
    }

    /** @return array<string, array{clicks:int, impressions:int, cost:float, conversions:float}>|null metrics per campaign id */
    public static function stats(AdConnection $c, Period $p): ?array
    {
        $rows = self::report($c, 'CampaignPerformanceReportRequest', ['CampaignId', 'Impressions', 'Clicks', 'Spend', 'Conversions'], $p);

        return $rows === null ? null : collect($rows)->filter(fn ($r) => is_numeric($r['CampaignId'] ?? null))->mapWithKeys(fn ($r) => [(string) $r['CampaignId'] => self::m($r)])->all();
    }

    /** Report numbers are text, sometimes with thousands separators. */
    private static function n(array $r, string $k): float
    {
        return (float) str_replace([',', '%'], '', (string) ($r[$k] ?? 0));
    }

    private static function m(array $r): array
    {
        return ['impressions' => (int) self::n($r, 'Impressions'), 'clicks' => (int) self::n($r, 'Clicks'), 'cost' => self::n($r, 'Spend'), 'conversions' => self::n($r, 'Conversions')];
    }

    /**
     * A Reporting API report as rows (column => text): submit, poll until it is ready (a few seconds), download the zipped CSV. Cached for 15
     * minutes per account and request. null when the report is not ready in time or fails. Reports only hold rows that had impressions.
     */
    public static function report(AdConnection $c, string $type, array $columns, Period $p, ?string $aggregation = 'Summary', array $scope = []): ?array
    {
        $key = "msads-report:{$c->id}:".Cache::get("ads:{$c->id}:v", 0).':'.md5(json_encode([$c->external_account_id, $type, $columns, $p->cacheKey(), $aggregation, $scope]));   // versioned like AdConnection::remember()
        if (is_array($hit = Cache::get($key))) {
            return $hit;
        }
        $date = fn ($d) => ['Day' => $d->day, 'Month' => $d->month, 'Year' => $d->year];
        try {
            $id = self::call($c, 'POST', self::REPORTING.'/GenerateReport/Submit', ['ReportRequest' => array_filter([
                'Type' => $type, 'Format' => 'Csv', 'ReportName' => 'MW Realty CRM', 'Aggregation' => $aggregation,   // null: a report type without aggregation
                'ExcludeColumnHeaders' => false, 'ExcludeReportHeader' => true, 'ExcludeReportFooter' => true, 'ReturnOnlyCompleteData' => false,
                'Columns' => $columns, 'Scope' => ['AccountIds' => [(int) $c->external_account_id]] + $scope,
                'Time' => ['CustomDateRangeStart' => $date($p->from), 'CustomDateRangeEnd' => $date($p->to)],
            ], fn ($v) => $v !== null)])['ReportRequestId'] ?? null;
            $url = null;
            for ($i = 0; $id && $i < 10; $i++) {
                $s = self::call($c, 'POST', self::REPORTING.'/GenerateReport/Poll', ['ReportRequestId' => $id])['ReportRequestStatus'] ?? [];
                if (($s['Status'] ?? '') === 'Success') {
                    $url = $s['ReportDownloadUrl'] ?? '';
                    break;
                }
                if (($s['Status'] ?? '') === 'Error') {
                    return null;
                }
                usleep(1000000);
            }
            if ($url === null) {
                return null;
            }
            $out = $url === '' ? [] : self::parseCsv(Http::timeout(30)->get($url)->throw()->body());   // no download URL: no traffic in the range
        } catch (AdsException $e) {
            throw $e;   // the account cannot be read at all (reconnect, permissions): say so
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
        Cache::put($key, $out, now()->addMinutes(15));

        return $out;
    }

    /** The report zip (or plain CSV) → metrics keyed by campaign id. */
    public static function parseReport(string $body): array
    {
        return collect(self::parseCsv($body))->filter(fn ($r) => is_numeric($r['CampaignId'] ?? null))->mapWithKeys(fn ($r) => [(string) $r['CampaignId'] => self::m($r)])->all();
    }

    /** The report zip (or plain CSV) → rows of column => text. */
    public static function parseCsv(string $body): array
    {
        if (str_starts_with($body, 'PK')) {
            $tmp = tempnam(sys_get_temp_dir(), 'msr');
            file_put_contents($tmp, $body);
            $zip = new \ZipArchive;
            $body = $zip->open($tmp) === true ? (string) $zip->getFromIndex(0) : '';
            $zip->close();
            @unlink($tmp);
        }
        $lines = array_values(array_filter(preg_split('/\r\n|\n|\r/', preg_replace('/^\xEF\xBB\xBF/', '', $body)), fn ($l) => trim($l) !== ''));
        if (! $lines) {
            return [];
        }
        $head = str_getcsv(array_shift($lines), ',', '"', '');
        $out = [];
        foreach ($lines as $l) {
            $out[] = array_combine($head, array_slice(array_pad(str_getcsv($l, ',', '"', ''), count($head), ''), 0, count($head)));
        }

        return $out;
    }

    private static function missing(): AdsException
    {
        return new AdsException('Microsoft Advertising did not finish the report in time. Reload in a minute.');
    }

    /** Daily totals of the account or one campaign. Days missing from the report had no traffic. */
    public static function overview(AdConnection $c, Period $p, ?string $campaign = null): array
    {
        $rows = $campaign
            ? self::report($c, 'CampaignPerformanceReportRequest', ['TimePeriod', 'CampaignId', 'Impressions', 'Clicks', 'Spend', 'Conversions'], $p, 'Daily',
                ['Campaigns' => [['AccountId' => (int) $c->external_account_id, 'CampaignId' => (int) $campaign]]])
            : self::report($c, 'AccountPerformanceReportRequest', ['TimePeriod', 'AccountId', 'Impressions', 'Clicks', 'Spend', 'Conversions'], $p, 'Daily');
        $rows === null && throw self::missing();
        $series = array_fill_keys($p->dates(), ['impressions' => 0, 'clicks' => 0, 'cost' => 0.0, 'conversions' => 0.0]);
        foreach ($rows as $r) {
            $d = rescue(fn () => \Illuminate\Support\Carbon::parse($r['TimePeriod'] ?? '')->toDateString(), null, false);
            if (isset($series[$d])) {
                foreach (self::m($r) as $k => $v) {
                    $series[$d][$k] += $v;
                }
            }
        }

        return ['series' => $series, 'totals' => Metrics::total($series)];
    }

    /** Ad groups, ads or keywords from the period's performance reports (only rows that had impressions). */
    public static function rows(AdConnection $c, string $level, Period $p, ?string $campaign = null): array
    {
        $direct = match ($level) {
            'assets' => fn () => self::assets($c, $p, $campaign),
            'recommendations' => fn () => self::recommendations($c),
            'competition' => fn () => self::auctionInsights($c, $p),
            'change_history' => fn () => self::changeHistory($c, $p),
            'experiments' => fn () => self::experiments($c),
            'dynamic_ad_targets' => fn () => self::dynamicAdTargets($c, $p, $campaign),
            default => null,
        };
        if ($direct) {
            return $direct();
        }
        $scope = $campaign ? ['Campaigns' => [['AccountId' => (int) $c->external_account_id, 'CampaignId' => (int) $campaign]]] : [];
        $base = ['CampaignId', 'CampaignName', 'AdGroupId', 'AdGroupName', 'Impressions', 'Clicks', 'Spend', 'Conversions'];
        [$type, $cols] = match ($level) {
            'ad_groups' => ['AdGroupPerformanceReportRequest', [...$base, 'Status']],
            'ads' => ['AdPerformanceReportRequest', [...$base, 'AdId', 'AdTitle', 'AdType', 'AdStatus', 'FinalUrl']],
            'keywords' => ['KeywordPerformanceReportRequest', [...$base, 'KeywordId', 'Keyword', 'BidMatchType', 'KeywordStatus', 'QualityScore']],
            default => throw new AdsException('Unknown section.'),
        };
        $rows = self::report($c, $type, $cols, $p, 'Summary', $scope);
        $rows === null && throw self::missing();

        return collect($rows)->filter(fn ($r) => is_numeric($r['AdGroupId'] ?? null))->map(fn ($r) => match ($level) {
            'ad_groups' => ['id' => $r['CampaignId'].'~'.$r['AdGroupId'], 'name' => $r['AdGroupName'], 'campaign' => $r['CampaignName'], 'campaign_id' => $r['CampaignId'],
                ...self::state($r['Status'] ?? null), ...self::m($r)],
            'ads' => ['id' => $r['AdGroupId'].'~'.$r['AdId'].'~'.preg_replace('/[^A-Za-z]/', '', (string) ($r['AdType'] ?? '')), 'name' => ($r['AdTitle'] ?? '') ?: 'Ad '.$r['AdId'],
                'type' => $r['AdType'] ?? '', 'campaign' => $r['CampaignName'], 'campaign_id' => $r['CampaignId'], 'ad_group' => $r['AdGroupName'],
                ...self::state($r['AdStatus'] ?? null), 'detail' => array_filter(['Final URL' => $r['FinalUrl'] ?? null]), ...self::m($r)],
            'keywords' => ['id' => $r['AdGroupId'].'~'.$r['KeywordId'], 'keyword' => $r['Keyword'], 'name' => $r['Keyword'], 'match_type' => $r['BidMatchType'] ?? '',
                'campaign' => $r['CampaignName'], 'campaign_id' => $r['CampaignId'], 'ad_group' => $r['AdGroupName'], 'ad_group_id' => $r['AdGroupId'],
                ...self::state($r['KeywordStatus'] ?? null), 'quality_score' => is_numeric($r['QualityScore'] ?? null) ? (int) $r['QualityScore'] : null, ...self::m($r)],
        })->values()->all();
    }

    /**
     * Assets (Microsoft's Assets page): each headline, description or image with how many ads use it, its source and the period's metrics.
     * The asset report lists only assets that had impressions and is updated once a day. Without the per-ad and source columns (older
     * accounts may refuse them) "Used by" and "Source" show dashes.
     */
    private static function assets(AdConnection $c, Period $p, ?string $campaign): array
    {
        $scope = $campaign ? ['Campaigns' => [['AccountId' => (int) $c->external_account_id, 'CampaignId' => (int) $campaign]]] : [];
        $metrics = ['Impressions', 'Clicks', 'Spend', 'Conversions'];
        $rows = null;
        foreach ([['AssetId', 'AssetContent', 'AssetType', 'AssetSource', 'AdId', ...$metrics], ['AssetId', 'AssetContent', 'AssetType', ...$metrics]] as $cols) {
            try {
                $rows = self::report($c, 'AssetPerformanceReportRequest', $cols, $p, 'Summary', $scope);
                break;
            } catch (AdsException $e) {
                $last = $e;   // a column this account's report does not offer: try the shorter set
            }
        }
        $rows === null && isset($last) && throw $last;
        $rows === null && throw self::missing();

        return collect($rows)->filter(fn ($r) => ($r['AssetId'] ?? '') !== '')->groupBy('AssetId')->map(function ($g, $id) {
            $first = $g->first();
            $ads = $g->pluck('AdId')->filter()->unique()->count();
            $sum = ['impressions' => 0, 'clicks' => 0, 'cost' => 0.0, 'conversions' => 0.0];
            foreach ($g as $r) {
                foreach (self::m($r) as $k => $v) {
                    $sum[$k] += $v;
                }
            }

            return ['id' => (string) $id, 'name' => $first['AssetContent'] ?? '', 'asset' => ($first['AssetContent'] ?? '') ?: 'Asset '.$id, 'asset_type' => self::words($first['AssetType'] ?? ''),
                'used_by' => array_key_exists('AdId', $first) ? ($ads === 1 ? '1 ad' : "$ads ads") : '—', 'source' => self::words($first['AssetSource'] ?? '') ?: '—',
                'active' => true, ...$sum];
        })->sortByDesc('impressions')->values()->all();
    }

    /**
     * The account's metrics split by device, network, location, day of the week, hour, age and gender, audience or landing page, or the
     * search terms that showed the ads.
     */
    public static function breakdown(AdConnection $c, string $dim, Period $p): array
    {
        if ($dim === 'age_gender') {   // Demographics
            $rows = self::report($c, 'AgeGenderAudienceReportRequest', ['AccountId', 'AgeGroup', 'Gender', 'Impressions', 'Clicks', 'Spend', 'Conversions'], $p);
            $rows === null && throw self::missing();

            $age = fn (string $g) => match (true) {   // "Ages25To34" → "25–34", "Ages65AndAbove" → "65+"
                (bool) preg_match('/(\d+)To(\d+)/', $g, $m) => $m[1].'–'.$m[2], (bool) preg_match('/(\d+)AndAbove/', $g, $m) => $m[1].'+', default => self::words($g ?: 'Unknown'),
            };

            return self::grouped($rows, fn ($r) => $age((string) ($r['AgeGroup'] ?? '')).' · '.(($r['Gender'] ?? '') ?: 'Unknown'));
        }
        [$type, $col, $agg] = match ($dim) {
            'device' => ['AccountPerformanceReportRequest', 'DeviceType', 'Summary'],
            'network' => ['AccountPerformanceReportRequest', 'Network', 'Summary'],
            'day_of_week' => ['AccountPerformanceReportRequest', 'TimePeriod', 'DayOfWeek'],
            'hour_of_day' => ['AccountPerformanceReportRequest', 'TimePeriod', 'HourOfDay'],
            'geo' => ['GeographicPerformanceReportRequest', 'Country', 'Summary'],
            'region' => ['GeographicPerformanceReportRequest', 'State', 'Summary'],
            'city' => ['GeographicPerformanceReportRequest', 'City', 'Summary'],
            'audiences' => ['AudiencePerformanceReportRequest', 'AudienceName', 'Summary'],
            'landing_pages' => ['AdPerformanceReportRequest', 'FinalUrl', 'Summary'],
            'search_terms' => ['SearchQueryPerformanceReportRequest', 'SearchQuery', 'Summary'],
            default => throw new AdsException('Unknown report.'),
        };
        $extra = $dim === 'search_terms' ? ['CampaignName', 'AdGroupName', 'AdGroupId'] : ['AccountId'];
        $rows = self::report($c, $type, [$col, ...$extra, 'Impressions', 'Clicks', 'Spend', 'Conversions'], $p, $agg);
        if ($dim === 'hour_of_day') {   // 0–23, in the account's time zone, in order
            $rows === null && throw self::missing();

            return collect(self::grouped($rows, fn ($r) => is_numeric($r['TimePeriod'] ?? null) ? sprintf('%02d:00', (int) $r['TimePeriod']) : 'Unknown'))->sortBy('label')->values()->all();
        }
        $rows === null && throw self::missing();
        if ($dim === 'search_terms') {
            return collect($rows)->map(fn ($r) => ['label' => $r['SearchQuery'] ?? '', 'campaign' => $r['CampaignName'] ?? '', 'ad_group' => $r['AdGroupName'] ?? ''] + self::m($r))
                ->sortByDesc('impressions')->take(500)->values()->all();
        }
        $days = [1 => 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];   // the report numbers days from Sunday = 1
        $out = [];
        foreach ($rows as $r) {
            $v = $r[$col] ?? '';
            $label = $dim === 'day_of_week' && is_numeric($v) ? ($days[(int) $v] ?? $v) : ($v ?: 'Unknown');
            foreach (self::m($r) as $k => $x) {
                $out[$label][$k] = ($out[$label][$k] ?? 0) + $x;
            }
        }
        $rows = collect($out)->map(fn ($m, $l) => ['label' => (string) $l] + $m);

        return ($dim === 'day_of_week' ? $rows->sortBy(fn ($r) => array_search($r['label'], ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], true)) : $rows->sortByDesc('impressions'))->values()->all();
    }

    /**
     * Optimize > Recommendations (Ad Insight RetrieveRecommendations): budget, keyword, broad match, responsive search ad and conflicting
     * negative keyword suggestions, with Microsoft's estimated gains. The optimization score itself is not offered by the API.
     */
    public static function recommendations(AdConnection $c): array
    {
        $j = self::call($c, 'POST', self::INSIGHT.'/Recommendations/Retrieve', ['RecommendationTypes' => array_keys(self::RECOMMENDATIONS), 'MaxCount' => 0]);
        $money = fn ($v) => is_numeric($v) ? number_format((float) $v, 2) : null;

        return collect($j['Recommendations'] ?? [])->filter(fn ($r) => empty($r['Dismissed']))->map(function ($r) use ($money) {
            $type = (string) ($r['RecommendationType'] ?? '');
            $detail = match ($type) {
                'CAMPAIGN_BUDGET' => 'Daily budget '.($money($r['CurrentBudget'] ?? null) ?? '—').' → '.($money($r['RecommendedBudget'] ?? null) ?? '—'),
                'KEYWORD' => trim(($r['SuggestedKeyword'] ?? '').' · '.self::words($r['MatchType'] ?? '').(isset($r['MonthlySearches']) ? ' · '.number_format((float) $r['MonthlySearches']).' searches a month' : ''), ' ·'),
                'ADD_BROAD_MATCH_KEYWORD' => trim(($r['Keyword'] ?? '').': '.self::words($r['CurrentMatchType'] ?? '').' → '.self::words($r['SuggestedMatchType'] ?? 'Broad'), ': '),
                'REMOVE_CONFLICTING_NEGATIVE_KEYWORD' => 'Negative keyword "'.($r['NegativeKeyword'] ?? '').'"'.(! empty($r['NegativeKeywordListName']) ? ' in list '.$r['NegativeKeywordListName'] : '').' blocks your keywords',
                'RESPONSIVE_SEARCH_AD', 'RESPONSIVE_SEARCH_AD_ASSET' => implode(' | ', array_slice((array) data_get($r, 'SuggestedAd.Headlines', data_get($r, 'RecommendedResponsiveSearchAd.Headlines', [])), 0, 3)) ?: 'Suggested ad text',
                default => '',
            };

            return [
                'id' => (string) ($r['RecommendationId'] ?? $r['RecommendationHash'] ?? md5(json_encode($r))), 'rec_type' => self::RECOMMENDATIONS[$type] ?? self::words($type),
                'name' => self::RECOMMENDATIONS[$type] ?? self::words($type), 'campaign' => $r['CampaignName'] ?? '', 'campaign_id' => (string) ($r['CampaignId'] ?? ''),
                'ad_group' => $r['AdGroupName'] ?? '', 'detail_text' => $detail, 'active' => true,
                'est_clicks' => (float) ($r['EstimatedIncreaseInClicks'] ?? 0), 'est_conversions' => (float) ($r['EstimatedIncreaseInConversions'] ?? 0),
                'est_impressions' => (float) ($r['EstimatedIncreaseInImpressions'] ?? 0), 'est_cost' => (float) ($r['EstimatedIncreaseInCost'] ?? 0),
            ];
        })->sortByDesc(fn ($x) => [$x['est_conversions'], $x['est_clicks']])->values()->all();
    }

    /**
     * Optimize > Competition (auction insights, GetAuctionInsightData): the other advertisers in your auctions and how you compare. Rates are
     * shown as percentages; Microsoft keeps 180 days and new or quiet campaigns have none.
     */
    public static function auctionInsights(AdConnection $c, Period $p): array
    {
        $date = fn ($d) => ['Day' => $d->day, 'Month' => $d->month, 'Year' => $d->year];
        $j = self::call($c, 'POST', self::INSIGHT.'/AuctionInsightData/Query', [
            'EntityType' => 'Account', 'SearchParameters' => [['Type' => 'DateRangeSearchParameter', 'StartDate' => $date($p->from), 'EndDate' => $date($p->to)]],
            'ReturnAdditionalFields' => 'AbsoluteTopOfPageRate',
        ]);
        $entries = data_get($j, 'Result.Entries', []);
        $keys = ['ImpressionShare' => 'impression_share', 'OverlapRate' => 'overlap_rate', 'AboveRate' => 'above_rate', 'TopOfPageRate' => 'top_rate',
            'AbsoluteTopOfPageRate' => 'abs_top_rate', 'OutrankingShare' => 'outranking_share'];
        // the scale is not documented: all rates within 0–1 means fractions, shown ×100
        $fraction = collect($entries)->flatMap(fn ($e) => array_map(fn ($k) => (float) data_get($e, "AggregatedKpi.$k", 0), array_keys($keys)))->every(fn ($v) => $v <= 1);

        return collect($entries)->map(function ($e) use ($keys, $fraction) {
            $row = ['id' => (string) ($e['DisplayDomain'] ?? ''), 'name' => $e['DisplayDomain'] ?? '', 'domain' => $e['DisplayDomain'] ?? 'Unknown', 'active' => true];
            foreach ($keys as $k => $to) {
                $v = data_get($e, "AggregatedKpi.$k");
                $row[$to] = is_numeric($v) ? (float) $v * ($fraction ? 100 : 1) : null;
            }

            return $row;
        })->sortByDesc('impression_share')->values()->all();
    }

    /** Manage > Change history (SearchCampaignChangeHistoryReport): who changed what, newest first. Changes take about an hour to show. */
    public static function changeHistory(AdConnection $c, Period $p): array
    {
        $rows = self::report($c, 'SearchCampaignChangeHistoryReportRequest', ['DateTime', 'ChangedBy', 'CampaignName', 'CampaignId', 'AdGroupName', 'ItemChanged',
            'AttributeChanged', 'HowChanged', 'OldValue', 'NewValue', 'EntityName', 'Tool'], $p, null);
        $rows === null && throw self::missing();

        return collect($rows)->map(fn ($r, $i) => [
            'id' => (string) $i, 'name' => ($r['EntityName'] ?? '') ?: ($r['ItemChanged'] ?? ''), 'changed_at' => $r['DateTime'] ?? '', 'changed_by' => $r['ChangedBy'] ?? '',
            'campaign' => $r['CampaignName'] ?? '', 'campaign_id' => (string) ($r['CampaignId'] ?? ''), 'ad_group' => $r['AdGroupName'] ?? '',
            'item' => $r['ItemChanged'] ?? '', 'attribute' => $r['AttributeChanged'] ?? '', 'how' => $r['HowChanged'] ?? '',
            'old_value' => \Illuminate\Support\Str::limit((string) ($r['OldValue'] ?? ''), 120), 'new_value' => \Illuminate\Support\Str::limit((string) ($r['NewValue'] ?? ''), 120),
            'tool' => $r['Tool'] ?? '', 'active' => true,
            'sort' => rescue(fn () => \Illuminate\Support\Carbon::parse($r['DateTime'] ?? '')->timestamp, 0, false),
        ])->sortByDesc('sort')->values()->all();
    }

    /** Optimize > Experiments (GetExperimentsByIds without ids: the account's active experiments). */
    public static function experiments(AdConnection $c): array
    {
        $j = self::call($c, 'POST', self::CAMPAIGN.'/Experiments/QueryByIds', (object) []);
        $names = collect(self::campaignList($c))->pluck('name', 'id');
        $day = fn ($d) => is_array($d) && ! empty($d['Year']) ? sprintf('%d %s %d', $d['Day'], date('M', mktime(0, 0, 0, (int) $d['Month'], 1)), $d['Year']) : '—';

        return collect($j['Experiments'] ?? [])->filter()->map(fn ($x) => [
            'id' => (string) $x['Id'], 'name' => $x['Name'] ?? 'Experiment '.$x['Id'], 'active' => ($x['ExperimentStatus'] ?? '') === 'Active',
            'status' => self::words($x['ExperimentStatus'] ?? ''), 'base_campaign' => $names[(string) ($x['BaseCampaignId'] ?? '')] ?? (string) ($x['BaseCampaignId'] ?? '—'),
            'experiment_campaign' => $names[(string) ($x['ExperimentCampaignId'] ?? '')] ?? (string) ($x['ExperimentCampaignId'] ?? '—'),
            'split' => isset($x['TrafficSplitPercent']) ? $x['TrafficSplitPercent'].'% experiment / '.(100 - (int) $x['TrafficSplitPercent']).'% original' : '—',
            'exp_type' => self::words($x['ExperimentType'] ?? 'TrafficBased'), 'starts' => $day($x['StartDate'] ?? null), 'ends' => $day($x['EndDate'] ?? null),
        ])->values()->all();
    }

    /** Target > Dynamic ad targets (DSAAutoTargetPerformanceReport): the dynamic search ad targets with website coverage and metrics. */
    private static function dynamicAdTargets(AdConnection $c, Period $p, ?string $campaign): array
    {
        $scope = $campaign ? ['Campaigns' => [['AccountId' => (int) $c->external_account_id, 'CampaignId' => (int) $campaign]]] : [];
        $cols = ['CampaignName', 'CampaignId', 'AdGroupName', 'AdGroupId', 'DynamicAdTargetId', 'DynamicAdTarget', 'DynamicAdTargetStatus', 'WebsiteCoverage',
            'Impressions', 'Clicks', 'Spend', 'ConversionsQualified'];
        try {
            $rows = self::report($c, 'DSAAutoTargetPerformanceReportRequest', ['TimePeriod', ...$cols], $p, 'Summary', $scope);
        } catch (AdsException) {
            $rows = self::report($c, 'DSAAutoTargetPerformanceReportRequest', $cols, $p, 'Summary', $scope);   // the summary form without TimePeriod
        }
        $rows === null && throw self::missing();

        return collect($rows)->filter(fn ($r) => ($r['DynamicAdTargetId'] ?? '') !== '')->groupBy('DynamicAdTargetId')->map(function ($g, $id) {
            $r = $g->first();
            $sum = ['impressions' => 0, 'clicks' => 0, 'cost' => 0.0, 'conversions' => 0.0];
            foreach ($g as $x) {
                foreach (self::m(['Conversions' => $x['ConversionsQualified'] ?? 0] + $x) as $k => $v) {   // Conversions is retired here: the qualified count
                    $sum[$k] += $v;
                }
            }

            return ['id' => (string) $id, 'name' => ($r['DynamicAdTarget'] ?? '') ?: 'Target '.$id, 'campaign' => $r['CampaignName'] ?? '', 'campaign_id' => (string) ($r['CampaignId'] ?? ''),
                'ad_group' => $r['AdGroupName'] ?? '', ...self::state($r['DynamicAdTargetStatus'] ?? null),
                'coverage' => is_numeric($r['WebsiteCoverage'] ?? null) ? (float) $r['WebsiteCoverage'] * 100 : null, ...$sum];
        })->sortByDesc('impressions')->values()->all();
    }

    /** Report rows summed by a label. */
    private static function grouped(array $rows, callable $label): array
    {
        $out = [];
        foreach ($rows as $r) {
            $l = (string) $label($r);
            foreach (self::m($r) as $k => $x) {
                $out[$l][$k] = ($out[$l][$k] ?? 0) + $x;
            }
        }

        return collect($out)->map(fn ($m, $l) => ['label' => (string) $l] + $m)->sortByDesc('impressions')->values()->all();
    }

    private static function update(AdConnection $c, array $campaign): void
    {
        self::call($c, 'PUT', self::CAMPAIGN.'/Campaigns', ['AccountId' => (int) $c->external_account_id, 'Campaigns' => [$campaign]]);
    }

    /** Pause or enable. Ad group ids are "campaignId~adGroupId", keyword ids "adGroupId~keywordId", ad ids "adGroupId~adId~AdType". */
    public static function setStatus(AdConnection $c, string $id, bool $active, string $level = 'campaigns'): void
    {
        $status = $active ? 'Active' : 'Paused';
        $parts = explode('~', $id);
        $ids = array_map('intval', $parts);
        match ($level) {
            'campaigns' => self::update($c, ['Id' => $ids[0], 'Status' => $status]),
            'ad_groups' => self::call($c, 'PUT', self::CAMPAIGN.'/AdGroups', ['CampaignId' => $ids[0], 'AdGroups' => [['Id' => $ids[1] ?? 0, 'Status' => $status]]]),
            'keywords' => self::call($c, 'PUT', self::CAMPAIGN.'/Keywords', ['AdGroupId' => $ids[0], 'Keywords' => [['Id' => $ids[1] ?? 0, 'Status' => $status]]]),
            'ads' => self::call($c, 'PUT', self::CAMPAIGN.'/Ads', ['AdGroupId' => $ids[0], 'Ads' => [['Id' => $ids[1] ?? 0, 'Type' => self::adType($parts[2] ?? ''), 'Status' => $status]]]),
            default => throw new AdsException('Microsoft Advertising cannot pause this from the CRM.'),
        };
    }

    /**
     * An ad's editable text ("adGroupId~adId~Type"). Responsive search ads only, as in Google Ads; 'pins' maps a pinned text to its position.
     *
     * @return array{kind:string, headlines:string[], descriptions:string[], final_url:string, path1:string, path2:string, pins:array<string,string>}
     */
    public static function adText(AdConnection $c, string $id): array
    {
        $ids = array_map('intval', explode('~', $id));
        self::adType(explode('~', $id)[2] ?? '') === 'ResponsiveSearch'
            || throw new AdsException('Only responsive search ads can be edited in the CRM. Edit this ad in Microsoft Advertising.');
        $a = self::call($c, 'POST', self::CAMPAIGN.'/Ads/QueryByIds', ['AdGroupId' => $ids[0], 'AdIds' => [$ids[1] ?? 0], 'AdTypes' => ['ResponsiveSearch']])['Ads'][0] ?? null;
        $a || throw new AdsException('This ad was not found in the Microsoft Advertising account.');
        $text = fn (array $list) => array_values(array_filter(array_map(fn ($x) => (string) data_get($x, 'Asset.Text', ''), $list), 'strlen'));
        $pins = collect([...$a['Headlines'] ?? [], ...$a['Descriptions'] ?? []])->filter(fn ($x) => ! empty($x['PinnedField']))->mapWithKeys(fn ($x) => [(string) data_get($x, 'Asset.Text') => $x['PinnedField']])->all();
        $urls = $a['FinalUrls'] ?? [];

        return ['kind' => 'search', 'headlines' => $text($a['Headlines'] ?? []), 'descriptions' => $text($a['Descriptions'] ?? []),
            'final_url' => (string) (is_array($urls) ? ($urls[0] ?? $urls['string'][0] ?? '') : $urls), 'path1' => (string) ($a['Path1'] ?? ''), 'path2' => (string) ($a['Path2'] ?? ''), 'pins' => $pins];
    }

    /** Saves new text for a responsive search ad. Microsoft reviews the ad again; a text that stays keeps its pin. */
    public static function updateAd(AdConnection $c, string $id, array $d): void
    {
        $old = self::adText($c, $id);
        $ids = array_map('intval', explode('~', $id));
        $asset = fn (string $t) => array_filter(['Asset' => ['Type' => 'TextAsset', 'Text' => $t], 'PinnedField' => $old['pins'][$t] ?? null]);
        self::call($c, 'PUT', self::CAMPAIGN.'/Ads', ['AdGroupId' => $ids[0], 'Ads' => [[
            'Type' => 'ResponsiveSearch', 'Id' => $ids[1] ?? 0, 'FinalUrls' => [$d['final_url']], 'Path1' => $d['path1'] ?? '', 'Path2' => $d['path2'] ?? '',
            'Headlines' => array_map($asset, $d['headlines']), 'Descriptions' => array_map($asset, $d['descriptions']),
        ]]]);
    }

    /** The report's ad type with letters only ("Responsivesearchad") as the API's type name ("ResponsiveSearch"). */
    private static function adType(string $reportType): string
    {
        $known = ['responsivesearchad' => 'ResponsiveSearch', 'expandedtextad' => 'ExpandedText', 'responsivead' => 'ResponsiveAd', 'dynamicsearchad' => 'DynamicSearch',
            'appinstallad' => 'AppInstall', 'productad' => 'Product', 'textad' => 'Text', 'responsivesearch' => 'ResponsiveSearch'];

        return $known[strtolower($reportType)] ?? throw new AdsException('This kind of ad can be paused in Microsoft Advertising only.');
    }

    public static function setBudget(AdConnection $c, string $id, float $amount, string $level = 'campaigns'): void
    {
        $level === 'campaigns' || throw new AdsException('Microsoft Advertising budgets belong to campaigns.');
        $r = null;
        foreach (self::TYPES as $type) {   // QueryByIds needs the campaign's type
            try {
                $r = self::call($c, 'POST', self::CAMPAIGN.'/Campaigns/QueryByIds', ['AccountId' => (int) $c->external_account_id, 'CampaignIds' => [(int) $id], 'CampaignType' => $type])['Campaigns'][0] ?? null;
            } catch (AdsException) {
                $r = null;
            }
            if ($r) {
                break;
            }
        }
        $r || throw new AdsException('Campaign not found in this Microsoft Advertising account.');
        ! empty($r['BudgetId']) && throw new AdsException('This campaign uses a shared budget. Change it in Microsoft Advertising, because it affects other campaigns too.');
        self::update($c, ['Id' => (int) $id, 'DailyBudget' => round($amount, 2)]);
    }

    public static function rename(AdConnection $c, string $id, string $name): void
    {
        self::update($c, ['Id' => (int) $id, 'Name' => $name]);
    }

    /** Deletes a campaign, ad group ("campaignId~adGroupId"), ad ("adGroupId~adId~Type") or keyword ("adGroupId~keywordId"). */
    public static function remove(AdConnection $c, string $level, string $id): void
    {
        $ids = array_map('intval', explode('~', $id));
        match ($level) {
            'campaigns' => self::deleteCampaign($c, (string) $ids[0]),
            'ad_groups' => self::call($c, 'DELETE', self::CAMPAIGN.'/AdGroups', ['CampaignId' => $ids[0], 'AdGroupIds' => [$ids[1] ?? 0]]),
            'ads' => self::call($c, 'DELETE', self::CAMPAIGN.'/Ads', ['AdGroupId' => $ids[0], 'AdIds' => [$ids[1] ?? 0]]),
            'keywords' => self::call($c, 'DELETE', self::CAMPAIGN.'/Keywords', ['AdGroupId' => $ids[0], 'KeywordIds' => [$ids[1] ?? 0]]),
            default => throw new AdsException('Microsoft Advertising cannot remove this from the CRM.'),
        };
    }

    /** Sets (or clears, with '') the campaign's tracking template. */
    public static function setTracking(AdConnection $c, string $campaignId, string $template): void
    {
        self::update($c, ['Id' => (int) $campaignId, 'TrackingUrlTemplate' => $template]);
    }

    public static function deleteCampaign(AdConnection $c, string $id): void
    {
        self::call($c, 'DELETE', self::CAMPAIGN.'/Campaigns', ['AccountId' => (int) $c->external_account_id, 'CampaignIds' => [(int) $id]]);
    }

    public static function createAdGroup(AdConnection $c, string $campaignId, array $d): string
    {
        $j = self::call($c, 'POST', self::CAMPAIGN.'/AdGroups', ['CampaignId' => (int) $campaignId, 'AdGroups' => [array_filter([
            'Name' => $d['name'], 'Status' => $d['active'] ? 'Active' : 'Paused', 'CpcBid' => isset($d['bid']) ? ['Amount' => round((float) $d['bid'], 2)] : null,
        ])]]);

        return (string) ($j['AdGroupIds'][0] ?? '');
    }

    public static function addKeywords(AdConnection $c, string $adGroupId, array $keywords, string $match): void
    {
        self::call($c, 'POST', self::CAMPAIGN.'/Keywords', ['AdGroupId' => (int) $adGroupId, 'Keywords' => array_map(fn ($k) => [
            'Text' => $k, 'MatchType' => ucfirst(strtolower($match)), 'Bid' => ['Amount' => null], 'Status' => 'Active',
        ], $keywords)]);
    }

    /** Ad groups of the Search campaigns, for adding keywords (one request per campaign, so the first 50 campaigns). */
    public static function adGroupChoices(AdConnection $c, ?string $campaign = null): array
    {
        $out = [];
        foreach (collect(self::campaignList($c))->filter(fn ($r) => $r['type'] === 'Search' && (! $campaign || $r['id'] === (string) (int) $campaign))->take(50) as $cp) {
            foreach (self::call($c, 'POST', self::CAMPAIGN.'/AdGroups/QueryByCampaignId', ['CampaignId' => (int) $cp['id']])['AdGroups'] ?? [] as $g) {
                $out[(string) $g['Id']] = $cp['name'].' › '.($g['Name'] ?? $g['Id']);
            }
        }

        return $out;
    }

    /**
     * A paused Search campaign with a daily budget in the account's time zone, plus one ad group with phrase-match keywords and a responsive
     * search ad. Locations: all (Microsoft's default). If a later step fails the campaign stays, paused, and the message says what is missing.
     */
    public static function createCampaign(AdConnection $c, array $d): string
    {
        $acc = (int) $c->external_account_id;
        $zone = self::account($c)['time_zone'];   // looked up first (with a fresh token), so only the create itself can leave it unclear whether a campaign exists
        $c->token();
        $j = AdsException::creating(fn () => self::call($c, 'POST', self::CAMPAIGN.'/Campaigns', ['AccountId' => $acc, 'Campaigns' => [array_filter([
            'Name' => $d['name'], 'CampaignType' => 'Search', 'Status' => 'Paused', 'BudgetType' => 'DailyBudgetStandard', 'DailyBudget' => round($d['budget'], 2),
            'TimeZone' => $zone, 'Languages' => ['All'],
            'BiddingScheme' => ['Type' => $d['goal'] === 'leads' ? 'MaxConversions' : 'MaxClicks'],
        ])]]), 'Microsoft did not answer, so the campaign may already have been created (paused). Check Microsoft Advertising before you publish it again.');
        $id = (string) ($j['CampaignIds'][0] ?? '');
        if ($id === '' || empty($d['headlines'])) {
            return $id;
        }
        try {
            $group = self::call($c, 'POST', self::CAMPAIGN.'/AdGroups', ['CampaignId' => (int) $id, 'AdGroups' => [['Name' => $d['name'].' ad group', 'Status' => 'Active']]])['AdGroupIds'][0] ?? null;
            $group || throw new AdsException('no ad group id returned');
            if ($d['keywords']) {
                self::call($c, 'POST', self::CAMPAIGN.'/Keywords', ['AdGroupId' => (int) $group, 'Keywords' => array_map(fn ($k) => ['Text' => $k, 'MatchType' => 'Phrase', 'Bid' => ['Amount' => null], 'Status' => 'Active'], $d['keywords'])]);
            }
            $asset = fn ($t) => ['Asset' => ['Type' => 'TextAsset', 'Text' => $t]];
            self::call($c, 'POST', self::CAMPAIGN.'/Ads', ['AdGroupId' => (int) $group, 'Ads' => [[
                'Type' => 'ResponsiveSearch', 'FinalUrls' => [$d['website']], 'Headlines' => array_map($asset, $d['headlines']), 'Descriptions' => array_map($asset, $d['descriptions']), 'Status' => 'Active',
            ]]]);
        } catch (AdsException|\Illuminate\Http\Client\ConnectionException $e) {
            $why = AdsException::unanswered($e) ? 'Microsoft did not answer, so the last step may have gone through. Check it before you publish again.' : $e->getMessage();
            throw new AdsException('The campaign was created (paused), but its ad group, keywords or ad could not be added: '.$why.' Finish it in Microsoft Advertising.');
        }

        return $id;
    }

    public static function manageUrl(AdConnection $c): string
    {
        return 'https://ui.ads.microsoft.com/campaign/vnext/campaigns?aid='.$c->external_account_id.'&cid='.($c->meta['ms'][$c->external_account_id]['customer_id'] ?? '');
    }
}
