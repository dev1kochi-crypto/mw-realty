<?php

namespace App\Services\Ads;

use App\Models\AdConnection;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;

/** Meta (Facebook & Instagram) Marketing API over the Graph REST API. */
class Meta
{
    // Advanced Access for these needs Meta App Review + Business Verification; until then only app admins/testers can connect.
    // pages_manage_metadata: subscribing the pages to the app's leadgen webhook (POST /{page}/subscribed_apps), so leads arrive instantly.
    public const SCOPES = 'ads_management,ads_read,leads_retrieval,pages_manage_ads,pages_manage_metadata,pages_show_list,pages_read_engagement,business_management';

    /** Currencies Meta counts in whole units; budgets in every other currency are sent in cents. */
    private const WHOLE_UNITS = ['CLP', 'COP', 'CRC', 'HUF', 'ISK', 'IDR', 'JPY', 'KRW', 'PYG', 'TWD', 'VND'];

    private const INSIGHTS = 'impressions,reach,clicks,inline_link_clicks,spend,actions';

    /** Campaign objective => the action Meta counts as its "result". Awareness campaigns count reach. */
    private const RESULT_ACTION = [
        'OUTCOME_LEADS' => 'lead', 'LEAD_GENERATION' => 'lead', 'OUTCOME_TRAFFIC' => 'link_click', 'LINK_CLICKS' => 'link_click',
        'OUTCOME_ENGAGEMENT' => 'post_engagement', 'POST_ENGAGEMENT' => 'post_engagement', 'OUTCOME_SALES' => 'purchase', 'CONVERSIONS' => 'purchase',
        'OUTCOME_APP_PROMOTION' => 'app_install', 'APP_INSTALLS' => 'app_install', 'MESSAGES' => 'onsite_conversion.messaging_conversation_started_7d',
        'VIDEO_VIEWS' => 'video_view', 'OUTCOME_AWARENESS' => 'reach', 'REACH' => 'reach', 'BRAND_AWARENESS' => 'reach',
    ];

    public static function configured(): bool
    {
        return (bool) (config('services.meta.app_id') && config('services.meta.app_secret'));
    }

    private static function graph(string $path = ''): string
    {
        return 'https://graph.facebook.com/'.config('services.meta.version').$path;
    }

    public static function authUrl(string $redirect, string $state): string
    {
        return 'https://www.facebook.com/'.config('services.meta.version').'/dialog/oauth?'.http_build_query([
            'client_id' => config('services.meta.app_id'), 'redirect_uri' => $redirect, 'state' => $state, 'scope' => self::SCOPES, 'response_type' => 'code',
        ]);
    }

    /** Code → long-lived user token (~60 days, Meta has no refresh token), ad accounts and pages with their page tokens. */
    public static function connect(string $code, string $redirect): array
    {
        $app = ['client_id' => config('services.meta.app_id'), 'client_secret' => config('services.meta.app_secret')];
        $short = Http::get(self::graph('/oauth/access_token'), $app + ['redirect_uri' => $redirect, 'code' => $code])->throw()->json('access_token');
        $long = Http::get(self::graph('/oauth/access_token'), $app + ['grant_type' => 'fb_exchange_token', 'fb_exchange_token' => $short])->throw()->json();
        $token = $long['access_token'];

        $accounts = self::all($token, self::graph('/me/adaccounts'), ['fields' => 'account_id,name,currency', 'limit' => 200]);
        $pages = self::all($token, self::graph('/me/accounts'), ['fields' => 'id,name,access_token', 'limit' => 200]);

        return [
            'access_token' => $token, 'refresh_token' => null,
            'expires_at' => isset($long['expires_in']) ? now()->addSeconds((int) $long['expires_in']) : now()->addDays(60),
            'meta' => [
                'accounts' => array_map(fn ($a) => ['id' => 'act_'.$a['account_id'], 'name' => $a['name'] ?? $a['account_id'], 'currency' => $a['currency'] ?? null], $accounts),
                'pages' => array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name'] ?? $p['id'], 'token' => $p['access_token'] ?? null], $pages),
            ],
        ];
    }

    private static function unit(AdConnection $c): int
    {
        return in_array(strtoupper((string) $c->currency), self::WHOLE_UNITS, true) ? 1 : 100;
    }

    /** GET with paging: follows "next" links up to $pages pages. */
    private static function all(string $token, string $url, array $query, int $pages = 10): array
    {
        $out = [];
        $j = AdConnection::http($token)->get($url, $query)->throw()->json();
        while (true) {
            array_push($out, ...($j['data'] ?? []));
            if (! ($next = $j['paging']['next'] ?? null) || --$pages <= 0) {
                return $out;
            }
            $j = AdConnection::http($token)->get($next)->throw()->json();
        }
    }

    private static function range(Period $p): string
    {
        return json_encode(['since' => $p->from->toDateString(), 'until' => $p->to->toDateString()]);
    }

    private static function action(array $i, string $type): float
    {
        return (float) (collect($i['actions'] ?? [])->firstWhere('action_type', $type)['value'] ?? 0);
    }

    /** One insights row → raw counts. $objective picks what counts as a result (null: no result count). */
    private static function m(array $i, ?string $objective = null): array
    {
        $leads = self::action($i, 'lead');
        $out = [
            'impressions' => (int) ($i['impressions'] ?? 0), 'reach' => (int) ($i['reach'] ?? 0), 'clicks' => (int) ($i['clicks'] ?? 0),
            'link_clicks' => (int) ($i['inline_link_clicks'] ?? 0), 'cost' => (float) ($i['spend'] ?? 0), 'leads' => (int) $leads, 'conversions' => $leads,
        ];
        if ($objective !== null) {
            $act = self::RESULT_ACTION[$objective] ?? null;
            $out['results'] = match (true) { $act === null => 0.0, $act === 'reach' => (float) $out['reach'], $act === 'link_click' => (float) $out['link_clicks'],
                $act === 'purchase' => self::action($i, 'purchase') ?: self::action($i, 'offsite_conversion.fb_pixel_purchase'), default => self::action($i, $act) };
        }

        return $out;
    }

    /** Ads Manager's names for bid strategies. */
    private static function bidStrategy(?string $s): string
    {
        return ['LOWEST_COST_WITHOUT_CAP' => 'Highest volume', 'COST_CAP' => 'Cost per result goal', 'LOWEST_COST_WITH_BID_CAP' => 'Bid cap',
            'LOWEST_COST_WITH_MIN_ROAS' => 'ROAS goal', 'TARGET_COST' => 'Cost per result goal'][$s ?? ''] ?? ($s ? self::words($s) : 'Using ad set bid strategy');
    }

    /** The "Ends" column: the end date, or Ongoing. */
    private static function ends(?string $t): string
    {
        return $t ? \Illuminate\Support\Carbon::parse($t)->format('j M Y') : 'Ongoing';
    }

    private static function words(?string $enum): string
    {
        return ucwords(strtolower(str_replace(['OUTCOME_', '_'], ['', ' '], (string) $enum)));
    }

    private static function status(array $r): array
    {
        $eff = $r['effective_status'] ?? $r['status'] ?? '';

        return ['active' => ($r['status'] ?? '') === 'ACTIVE', 'status' => self::words($eff), 'state' => match (true) {   // the quick filters' groups
            $eff === 'ACTIVE' => 'active', in_array($eff, ['WITH_ISSUES', 'DISAPPROVED'], true) => 'issues',
            in_array($eff, ['PENDING_REVIEW', 'IN_PROCESS', 'PENDING_BILLING_INFO', 'PREAPPROVED'], true) => 'review', default => 'off',
        }];
    }

    /** Ads Manager's "Attribution setting" of one ad set: "7-day click or 1-day view". */
    private static function attribution(array $specs): string
    {
        $parts = [];
        foreach ($specs as $s) {
            $w = ['CLICK_THROUGH' => 'click', 'VIEW_THROUGH' => 'view', 'ENGAGED_VIDEO_VIEW' => 'engaged-view'][$s['event_type'] ?? ''] ?? null;
            $w && ($d = (int) ($s['window_days'] ?? 0)) && $parts[] = "$d-day $w";
        }
        $last = array_pop($parts);

        return $parts ? implode(', ', $parts).' or '.$last : (string) $last;
    }

    /** A campaign's attribution setting from its ad sets: one shared setting, or "Multiple attribution settings". */
    private static function campaignAttribution(array $adsets): string
    {
        $all = array_values(array_unique(array_filter(array_map(fn ($a) => self::attribution($a['attribution_spec'] ?? []), $adsets))));

        return count($all) > 1 ? 'Multiple attribution settings' : ($all[0] ?? '—');
    }

    private static function day(?string $t): ?string
    {
        return $t ? \Illuminate\Support\Carbon::parse($t)->format('j M Y') : null;
    }

    /** The row's edit page in Ads Manager. */
    private static function editUrl(AdConnection $c, string $level, string $id): string
    {
        [$path, $key] = ['campaigns' => ['campaigns', 'campaign'], 'ad_sets' => ['adsets', 'adset'], 'ads' => ['ads', 'ad']][$level];

        return "https://adsmanager.facebook.com/adsmanager/manage/$path/edit?act=".substr((string) $c->external_account_id, 4)."&selected_{$key}_ids=$id";
    }

    /** Daily, lifetime, or set elsewhere ($none). */
    private static function budgetType(array $r, string $none): string
    {
        return ! empty($r['daily_budget']) ? 'Daily' : (! empty($r['lifetime_budget']) ? 'Lifetime' : $none);
    }

    /** The node, refused unless it belongs to this ad account (the token can usually reach other accounts too). */
    private static function own(AdConnection $c, string $id, string $fields = 'account_id'): array
    {
        preg_match('/^\d+$/', $id) || throw new AdsException('Not found in this ad account.');
        $r = AdConnection::http($c->token())->get(self::graph('/'.$id), ['fields' => $fields])->throw()->json();
        'act_'.($r['account_id'] ?? '') === $c->external_account_id || throw new AdsException('Not found in this ad account.');

        return $r;
    }

    private static function postTo(AdConnection $c, string $id, array $body): void
    {
        AdConnection::http($c->token())->asForm()->post(self::graph("/$id"), $body)->throw();
    }

    /**
     * An ad's editable text: primary text, headline, description and website of a single image / video ad. Ads with several text options
     * (dynamic creative, Advantage+ creative) or built on an existing Page post are edited in Ads Manager.
     *
     * @return array{kind:string, message:string, headline:string, description:string, link:string, lead_form:bool, spec:array, url_tags:?string, name:string}
     */
    public static function adText(AdConnection $c, string $id): array
    {
        $ad = AdConnection::http($c->token())->get(self::graph('/'.(int) $id), ['fields' => 'name,creative{id,object_story_spec,object_story_id,asset_feed_spec,url_tags}'])->throw()->json();
        $cr = $ad['creative'] ?? [];
        ! empty($cr['asset_feed_spec']) && throw new AdsException('This ad has several text options (dynamic or Advantage+ creative). Edit it in Ads Manager.');
        $spec = $cr['object_story_spec'] ?? null;
        $spec || throw new AdsException('This ad uses an existing Page post. Edit the post on Facebook or Instagram, or the ad in Ads Manager.');
        $video = isset($spec['video_data']);
        $data = $spec[$video ? 'video_data' : 'link_data'] ?? null;
        $data === null && throw new AdsException('This ad type (carousel, collection or other) is edited in Ads Manager.');
        isset($data['child_attachments']) && throw new AdsException('Carousel ads are edited in Ads Manager.');

        return [
            'kind' => $video ? 'meta_video' : 'meta_link', 'name' => (string) ($ad['name'] ?? ''), 'spec' => $spec, 'url_tags' => $cr['url_tags'] ?? null,
            'message' => (string) ($data['message'] ?? ''), 'headline' => (string) ($data[$video ? 'title' : 'name'] ?? ''),
            'description' => (string) ($data[$video ? 'link_description' : 'description'] ?? ''),
            'link' => (string) ($video ? data_get($data, 'call_to_action.value.link', '') : ($data['link'] ?? '')),
            'lead_form' => (bool) data_get($data, 'call_to_action.value.lead_gen_form_id'),
        ];
    }

    /**
     * Saves new text for an ad. A Meta creative cannot change, so a copy with the new text is made and the ad switched to it, as Ads Manager
     * does. The image or video, Page, Instagram account, button and instant form stay. Meta reviews the ad again.
     */
    public static function updateAd(AdConnection $c, string $id, array $d): void
    {
        $old = self::adText($c, $id);
        $spec = $old['spec'];
        $video = $old['kind'] === 'meta_video';
        $k = $video ? 'video_data' : 'link_data';
        $spec[$k]['message'] = $d['message'];
        $spec[$k][$video ? 'title' : 'name'] = $d['headline'];
        $spec[$k][$video ? 'link_description' : 'description'] = $d['description'] ?? '';
        if (! $old['lead_form'] && ! empty($d['link'])) {   // a lead ad's form is its destination: its link is left as it is
            $video || $spec[$k]['link'] = $d['link'];
            isset($spec[$k]['call_to_action']['value']) && ! isset($spec[$k]['call_to_action']['value']['lead_gen_form_id']) && $spec[$k]['call_to_action']['value']['link'] = $d['link'];
        }
        if (! empty($spec[$k]['image_hash'])) {   // read back with both: sending both makes Meta refuse the creative
            unset($spec[$k]['picture'], $spec[$k]['image_url']);
        }
        $act = $c->external_account_id;
        $creative = AdConnection::http($c->token())->asForm()->post(self::graph("/$act/adcreatives"), array_filter([
            'name' => mb_substr(($old['name'] ?: 'Ad').' creative '.now()->format('Y-m-d H:i'), 0, 255), 'object_story_spec' => json_encode($spec), 'url_tags' => $old['url_tags'],
        ], fn ($v) => $v !== null && $v !== ''))->throw()->json('id');
        $creative || throw new AdsException('Meta did not create the new ad text.');
        self::postTo($c, (string) (int) $id, ['creative' => json_encode(['creative_id' => (string) $creative])]);
    }

    public static function details(AdConnection $c): array
    {
        $r = AdConnection::http($c->token())->get(self::graph('/'.$c->external_account_id), ['fields' => 'name,currency'])->throw()->json();

        return array_filter(['name' => $r['name'] ?? null, 'currency' => $r['currency'] ?? null]);
    }

    /**
     * Daily totals of the account (or one campaign). Days come per campaign, so each campaign's own objective decides its results; reach and
     * frequency for the whole period come from one more request, because people reached on several days are counted once.
     */
    public static function overview(AdConnection $c, Period $p, ?string $campaign = null): array
    {
        $campaign && self::own($c, $campaign);
        $node = $campaign ?: $c->external_account_id;
        $rows = self::all($c->token(), self::graph("/$node/insights"), [
            'level' => 'campaign', 'fields' => 'objective,'.self::INSIGHTS, 'time_range' => self::range($p), 'time_increment' => 1, 'limit' => 500,
        ], 20);
        $series = array_fill_keys($p->dates(), ['impressions' => 0, 'clicks' => 0, 'cost' => 0.0, 'conversions' => 0.0, 'link_clicks' => 0, 'leads' => 0, 'results' => 0.0]);
        foreach ($rows as $r) {
            $d = $r['date_start'] ?? null;
            if (! isset($series[$d])) {
                continue;
            }
            foreach (self::m($r, $r['objective'] ?? '') as $k => $v) {
                $k === 'reach' || $series[$d][$k] = ($series[$d][$k] ?? 0) + $v;
            }
        }
        $whole = AdConnection::http($c->token())->get(self::graph("/$node/insights"), ['fields' => 'reach,impressions', 'time_range' => self::range($p)])->throw()->json('data.0', []);
        $totals = Metrics::total($series);
        $totals['reach'] = (int) ($whole['reach'] ?? 0);
        $totals['frequency'] = $totals['reach'] ? $totals['impressions'] / $totals['reach'] : null;

        return ['series' => $series, 'totals' => $totals];
    }

    /** What Ads Manager calls each objective's result ("Leads", "Link clicks"...). */
    private const RESULT_LABEL = [
        'lead' => 'Leads', 'link_click' => 'Link clicks', 'post_engagement' => 'Post engagements', 'purchase' => 'Purchases', 'app_install' => 'App installs',
        'onsite_conversion.messaging_conversation_started_7d' => 'Conversations started', 'video_view' => 'Video views', 'reach' => 'Reach',
    ];

    private static function resultLabel(?string $objective): string
    {
        return self::RESULT_LABEL[self::RESULT_ACTION[$objective ?? ''] ?? ''] ?? 'Results';
    }

    /** The account's ads by campaign: how many each campaign has, and up to two creative thumbnails. */
    private static function adsByCampaign(AdConnection $c): array
    {
        $ads = self::all($c->token(), self::graph("/{$c->external_account_id}/ads"), [
            'fields' => 'campaign_id,creative{thumbnail_url,image_url}', 'limit' => 200,
            'effective_status' => json_encode(['ACTIVE', 'PAUSED', 'IN_PROCESS', 'WITH_ISSUES', 'CAMPAIGN_PAUSED', 'ADSET_PAUSED', 'PENDING_REVIEW']),
        ]);
        $out = [];
        foreach ($ads as $a) {
            $k = (string) ($a['campaign_id'] ?? '');
            $out[$k]['ads'] = ($out[$k]['ads'] ?? 0) + 1;
            $t = $a['creative']['thumbnail_url'] ?? $a['creative']['image_url'] ?? null;
            $t && count($out[$k]['thumbs'] ?? []) < 2 && $out[$k]['thumbs'][] = $t;
        }

        return $out;
    }

    /**
     * Ads Manager home, "Campaign trends": each active campaign's results day by day over $p, with the change against the period before.
     *
     * @return array<int, array{id:string, name:string, status:string, result_label:string, days:array<string,float>, results:float, before:float, change:?float, cost:float, thumbs:string[]}>
     */
    public static function campaignTrends(AdConnection $c, Period $p): array
    {
        $acct = $c->external_account_id;
        $campaigns = self::all($c->token(), self::graph("/$acct/campaigns"), ['fields' => 'id,name,objective,effective_status', 'effective_status' => json_encode(['ACTIVE']), 'limit' => 200]);
        if (! $campaigns) {
            return [];
        }
        $q = ['level' => 'campaign', 'fields' => 'campaign_id,objective,'.self::INSIGHTS, 'limit' => 500];
        $daily = self::all($c->token(), self::graph("/$acct/insights"), $q + ['time_range' => self::range($p), 'time_increment' => 1], 20);
        $before = collect(self::all($c->token(), self::graph("/$acct/insights"), $q + ['time_range' => self::range($p->previous())]))->keyBy('campaign_id');
        $ads = self::adsByCampaign($c);
        $dates = $p->dates();

        return collect($campaigns)->map(function ($r) use ($daily, $before, $ads, $dates) {
            $id = (string) $r['id'];
            $obj = $r['objective'] ?? '';
            $days = array_fill_keys($dates, 0.0);
            $cost = 0.0;
            foreach ($daily as $d) {
                if ((string) ($d['campaign_id'] ?? '') === $id && isset($days[$d['date_start'] ?? ''])) {
                    $m = self::m($d, $obj);
                    $days[$d['date_start']] += $m['results'];
                    $cost += $m['cost'];
                }
            }
            $now = array_sum($days);
            $was = isset($before[$id]) ? self::m($before[$id], $obj)['results'] : 0.0;

            return [
                'id' => $id, 'name' => $r['name'] ?? '', 'status' => self::words($r['effective_status'] ?? ''), 'result_label' => self::resultLabel($obj),
                'days' => $days, 'results' => $now, 'before' => $was, 'change' => Metrics::change($now, $was), 'cost' => $cost, 'thumbs' => $ads[$id]['thumbs'] ?? [],
            ];
        })->sortByDesc(fn ($x) => [$x['cost'], $x['results']])->values()->all();
    }

    /**
     * Ads Manager home, "Ad creative insights": the three campaigns with the highest spend over $p, with their frequency, number of ads,
     * and how their ads compare on cost per result. Meta's own wording is used where the comparison is the same.
     */
    public static function creativeInsights(AdConnection $c, Period $p): array
    {
        $acct = $c->external_account_id;
        $fields = 'campaign_id,campaign_name,objective,'.self::INSIGHTS;
        $camps = collect(self::all($c->token(), self::graph("/$acct/insights"), ['level' => 'campaign', 'fields' => $fields, 'time_range' => self::range($p), 'limit' => 500]))
            ->filter(fn ($r) => (float) ($r['spend'] ?? 0) > 0)->sortByDesc(fn ($r) => (float) $r['spend'])->take(3)->values();
        if ($camps->isEmpty()) {
            return [];
        }
        $ads = collect(self::all($c->token(), self::graph("/$acct/insights"), ['level' => 'ad', 'fields' => 'ad_id,ad_name,'.$fields, 'time_range' => self::range($p), 'limit' => 500]))
            ->groupBy('campaign_id');
        $counts = self::adsByCampaign($c);

        return $camps->map(function ($r) use ($ads, $counts) {
            $id = (string) $r['campaign_id'];
            $obj = $r['objective'] ?? '';
            $m = self::m($r, $obj);
            $rows = collect($ads[$id] ?? [])->map(fn ($a) => ['name' => $a['ad_name'] ?? '', ...self::m($a, $obj)])->filter(fn ($a) => $a['cost'] > 0);
            $scored = $rows->filter(fn ($a) => $a['results'] >= 3);   // a cost per result on one or two results says little
            if ($scored->count() < 2) {
                $insight = 'Not enough results to compare';
            } else {
                $avg = $scored->sum('cost') / max(1e-9, $scored->sum('results'));
                $best = $scored->sortBy(fn ($a) => $a['cost'] / $a['results'])->first();
                $gap = ($avg - $best['cost'] / $best['results']) / $avg * 100;
                $insight = $gap < 15 ? 'Similar metrics to the average' : sprintf('“%s” costs %d%% less per result than the average', $best['name'], round($gap));
            }

            return [
                'id' => $id, 'name' => $r['campaign_name'] ?? '', 'objective' => self::words($obj), 'result_label' => self::resultLabel($obj),
                'ads' => $counts[$id]['ads'] ?? $rows->count(), 'thumbs' => $counts[$id]['thumbs'] ?? [],
                'cost' => $m['cost'], 'results' => $m['results'], 'frequency' => $m['reach'] ? $m['impressions'] / $m['reach'] : null, 'insight' => $insight,
            ];
        })->all();
    }

    /**
     * Opportunity score (0–100) and Meta's performance recommendations for the account. The score is null when Meta has none for it.
     *
     * @return array{score:?int, items:array<int, array{title:string, body:?string, lift:?string, points:int, objects:int, url:?string}>}
     */
    public static function recommendations(AdConnection $c): array
    {
        $acct = $c->external_account_id;
        $score = rescue(fn () => AdConnection::http($c->token())->get(self::graph("/$acct"), ['fields' => 'opportunity_score'])->throw()->json('opportunity_score'), null, false);
        $rows = self::all($c->token(), self::graph("/$acct/recommendations"), [], 3);
        $items = collect($rows)->flatMap(fn ($x) => $x['recommendations'] ?? [])->map(fn ($r) => [
            'title' => self::words($r['type'] ?? $r['recommendation_name'] ?? 'Recommendation'),
            'body' => $r['recommendation_content']['body'] ?? null, 'lift' => $r['recommendation_content']['lift_estimate'] ?? null,
            'points' => (int) ($r['recommendation_content']['opportunity_score_lift'] ?? $r['opportunity_score_lift'] ?? 0),
            'objects' => count($r['object_ids'] ?? []), 'level' => isset($r['level']) ? self::words($r['level']) : null,
            'url' => str_starts_with((string) ($r['url'] ?? ''), 'https://') ? $r['url'] : null,
        ])->sortByDesc('points')->values()->all();

        return ['score' => is_numeric($score) ? (int) $score : null, 'items' => $items];
    }

    public static function campaigns(AdConnection $c, Period $p): array
    {
        $rows = self::all($c->token(), self::graph("/{$c->external_account_id}/campaigns"), [
            'fields' => 'id,name,status,effective_status,objective,buying_type,bid_strategy,daily_budget,lifetime_budget,start_time,stop_time,adsets.limit(50){attribution_spec},'
                .'insights.time_range('.self::range($p).'){'.self::INSIGHTS.'}',
            'effective_status' => json_encode(['ACTIVE', 'PAUSED', 'IN_PROCESS', 'WITH_ISSUES', 'CAMPAIGN_PAUSED']), 'limit' => 200,
        ]);

        return array_map(fn ($r) => [
            'id' => (string) $r['id'], 'name' => $r['name'] ?? '', 'objective' => self::words($r['objective'] ?? ''), 'type' => self::words($r['objective'] ?? ''), ...self::status($r),
            'bid' => self::bidStrategy($r['bid_strategy'] ?? null), 'ends' => self::ends($r['stop_time'] ?? null),
            'budget' => ! empty($r['daily_budget']) ? $r['daily_budget'] / self::unit($c) : (! empty($r['lifetime_budget']) ? $r['lifetime_budget'] / self::unit($c) : null),
            'budget_note' => empty($r['daily_budget']) ? (! empty($r['lifetime_budget']) ? 'Lifetime budget: change it in Ads Manager' : 'Using ad set budget') : null,
            'budget_type' => self::budgetType($r, 'Ad set budget'), 'buying_type' => self::words($r['buying_type'] ?? ''), 'starts' => self::day($r['start_time'] ?? null) ?? '—',
            'attribution' => self::campaignAttribution($r['adsets']['data'] ?? []), 'result_label' => self::resultLabel($r['objective'] ?? ''),
            'edit_url' => self::editUrl($c, 'campaigns', (string) $r['id']),
            ...self::m($r['insights']['data'][0] ?? [], $r['objective'] ?? ''),
        ], $rows);
    }

    /** Each campaign's settings: objective, buying type, bid strategy, budget, schedule and special ad categories. */
    public static function campaignSettings(AdConnection $c): array
    {
        $rows = self::all($c->token(), self::graph("/{$c->external_account_id}/campaigns"), [
            'fields' => 'id,name,status,effective_status,objective,buying_type,bid_strategy,daily_budget,lifetime_budget,start_time,stop_time,special_ad_categories',
            'effective_status' => json_encode(['ACTIVE', 'PAUSED', 'IN_PROCESS', 'WITH_ISSUES']), 'limit' => 200,
        ]);
        $day = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->format('j M Y') : null;

        return array_map(fn ($r) => [
            'id' => (string) $r['id'], 'name' => $r['name'] ?? '', ...self::status($r), 'objective' => self::words($r['objective'] ?? ''),
            'buying_type' => self::words($r['buying_type'] ?? ''), 'bid' => self::words($r['bid_strategy'] ?? '') ?: 'Set on ad sets',
            'budget' => ! empty($r['daily_budget']) ? number_format($r['daily_budget'] / self::unit($c), 2).' / day'
                : (! empty($r['lifetime_budget']) ? number_format($r['lifetime_budget'] / self::unit($c), 2).' lifetime' : 'Set on ad sets'),
            'schedule' => ($day($r['start_time'] ?? null) ?? '—').' – '.($day($r['stop_time'] ?? null) ?? 'ongoing'),
            'special_categories' => implode(', ', array_map(fn ($x) => self::words($x), $r['special_ad_categories'] ?? [])) ?: 'None',
        ], $rows);
    }

    public static function campaign(AdConnection $c, string $id, Period $p): ?array
    {
        return collect(self::campaigns($c, $p))->firstWhere('id', $id);
    }

    /** Who an ad set reaches, in a few words: countries, ages, genders, custom audiences, interests. */
    private static function audience(array $t): string
    {
        $parts = [];
        ($geo = $t['geo_locations']['countries'] ?? []) && $parts[] = implode(', ', array_slice($geo, 0, 4)).(count($geo) > 4 ? ' +'.(count($geo) - 4) : '');
        isset($t['age_min']) && $parts[] = ($t['age_min'] ?? 18).'–'.(($t['age_max'] ?? 65) >= 65 ? '65+' : $t['age_max']);
        ($g = $t['genders'] ?? []) && $parts[] = count($g) === 1 ? ($g[0] == 1 ? 'Men' : 'Women') : 'All genders';
        ($ca = $t['custom_audiences'] ?? []) && $parts[] = implode(', ', array_column($ca, 'name'));
        $interests = collect($t['flexible_spec'] ?? [])->flatMap(fn ($s) => $s['interests'] ?? [])->pluck('name');
        $interests->isNotEmpty() && $parts[] = $interests->take(3)->implode(', ').($interests->count() > 3 ? ' +'.($interests->count() - 3) : '');

        return implode(' · ', $parts) ?: 'Broad';
    }

    private static function placements(array $t): string
    {
        $p = $t['publisher_platforms'] ?? [];

        return $p ? implode(', ', array_map(fn ($x) => ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'audience_network' => 'Audience Network', 'messenger' => 'Messenger', 'threads' => 'Threads'][$x] ?? $x, $p)) : 'Advantage+ placements';
    }

    /** Ad sets or ads (optionally of one campaign) with the period's metrics. */
    public static function rows(AdConnection $c, string $level, Period $p, ?string $campaign = null): array
    {
        if ($level === 'audiences') {
            return self::audiences($c);
        }
        $campaign && self::own($c, $campaign);
        $node = $campaign ?: $c->external_account_id;
        $edge = ['ad_sets' => 'adsets', 'ads' => 'ads'][$level] ?? throw new AdsException('Unknown section.');
        $ins = 'insights.time_range('.self::range($p).'){'.self::INSIGHTS.'}';
        $fields = $level === 'ad_sets'
            ? "id,name,status,effective_status,campaign{id,name,objective},bid_strategy,daily_budget,lifetime_budget,start_time,end_time,targeting,optimization_goal,attribution_spec,$ins"
            : "id,name,status,effective_status,campaign{id,name,objective},adset{id,name,attribution_spec},creative{id,title,body,thumbnail_url,image_url},$ins";
        $rows = self::all($c->token(), self::graph("/$node/$edge"), ['fields' => $fields, 'limit' => 200,
            'effective_status' => json_encode(['ACTIVE', 'PAUSED', 'IN_PROCESS', 'WITH_ISSUES', 'CAMPAIGN_PAUSED', 'ADSET_PAUSED', 'PENDING_REVIEW', 'DISAPPROVED'])]);

        return array_map(function ($r) use ($c, $level) {
            $base = ['id' => (string) $r['id'], 'name' => $r['name'] ?? '', 'campaign' => $r['campaign']['name'] ?? '', 'campaign_id' => (string) ($r['campaign']['id'] ?? ''), ...self::status($r),
                ...self::m($r['insights']['data'][0] ?? [], $r['campaign']['objective'] ?? ''), 'result_label' => self::resultLabel($r['campaign']['objective'] ?? ''),
                'objective' => self::words($r['campaign']['objective'] ?? ''), 'edit_url' => self::editUrl($c, $level, (string) $r['id']),
                'attribution' => self::attribution($r['attribution_spec'] ?? $r['adset']['attribution_spec'] ?? []) ?: '—'];
            if ($level === 'ad_sets') {
                $tz = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->format('j M Y') : null;

                return $base + [
                    'audience' => self::audience($r['targeting'] ?? []), 'placements' => self::placements($r['targeting'] ?? []),
                    'bid' => self::bidStrategy($r['bid_strategy'] ?? null), 'ends' => self::ends($r['end_time'] ?? null),
                    'schedule' => ($tz($r['start_time'] ?? null) ?? '').' – '.($tz($r['end_time'] ?? null) ?? 'ongoing'),
                    'budget' => ! empty($r['daily_budget']) ? $r['daily_budget'] / self::unit($c) : (! empty($r['lifetime_budget']) ? $r['lifetime_budget'] / self::unit($c) : null),
                    'budget_note' => empty($r['daily_budget']) ? (! empty($r['lifetime_budget']) ? 'Lifetime budget: change it in Ads Manager' : 'Campaign budget') : null,
                    'budget_type' => self::budgetType($r, 'Campaign budget'), 'starts' => self::day($r['start_time'] ?? null) ?? '—',
                    'optimization' => self::words($r['optimization_goal'] ?? '') ?: '—',
                ];
            }

            return $base + [
                'ad_set' => $r['adset']['name'] ?? '', 'adset_id' => (string) ($r['adset']['id'] ?? ''), 'preview' => $r['creative']['thumbnail_url'] ?? $r['creative']['image_url'] ?? null,
                'detail' => array_filter(['Headline' => $r['creative']['title'] ?? null, 'Text' => $r['creative']['body'] ?? null]),
            ];
        }, $rows);
    }

    /** Custom and lookalike audiences of the ad account. */
    public static function audiences(AdConnection $c): array
    {
        $rows = self::all($c->token(), self::graph("/{$c->external_account_id}/customaudiences"), [
            'fields' => 'id,name,subtype,description,approximate_count_lower_bound,approximate_count_upper_bound,operation_status', 'limit' => 200,
        ]);

        return array_map(fn ($r) => [
            'id' => (string) $r['id'], 'name' => $r['name'] ?? '', 'type' => self::words($r['subtype'] ?? ''),
            'active' => ($r['operation_status']['code'] ?? 200) == 200, 'status' => $r['operation_status']['description'] ?? 'Ready',
            'size' => isset($r['approximate_count_lower_bound']) && $r['approximate_count_lower_bound'] >= 0
                ? number_format($r['approximate_count_lower_bound']).'–'.number_format($r['approximate_count_upper_bound'] ?? $r['approximate_count_lower_bound']) : 'Below 1,000',
            'description' => $r['description'] ?? '',
        ], $rows);
    }

    /** Insights split by audience, place or device. Reach is per row here (Meta counts each person once within a row). */
    public static function breakdown(AdConnection $c, string $dim, Period $p): array
    {
        if ($dim === 'leads') {   // lead generation: campaigns that collected leads, with their cost per lead
            return collect(self::campaigns($c, $p))->filter(fn ($r) => $r['leads'] > 0 || str_contains(strtolower($r['objective']), 'lead'))
                ->map(fn ($r) => ['label' => $r['name']] + $r)->sortByDesc('leads')->values()->all();
        }
        [$breakdowns, $label] = match ($dim) {
            'age' => ['age', fn ($r) => $r['age']],
            'gender' => ['gender', fn ($r) => ucfirst($r['gender'])],
            'age_gender' => ['age,gender', fn ($r) => $r['age'].' · '.ucfirst($r['gender'])],
            'geo' => ['country', fn ($r) => $r['country']],
            'region' => ['region', fn ($r) => $r['region']],
            'placement' => ['publisher_platform,platform_position', fn ($r) => ucwords(str_replace('_', ' ', $r['publisher_platform'].' · '.$r['platform_position']))],
            'device' => ['impression_device', fn ($r) => ucwords(str_replace('_', ' ', $r['impression_device']))],
            default => throw new AdsException('Unknown report.'),
        };
        $rows = self::all($c->token(), self::graph("/{$c->external_account_id}/insights"), [
            'fields' => self::INSIGHTS, 'breakdowns' => $breakdowns, 'time_range' => self::range($p), 'limit' => 500,
        ]);

        return collect($rows)->map(fn ($r) => ['label' => $label($r)] + self::m($r))->sortByDesc('impressions')->values()->all();
    }

    /**
     * The table's "Breakdown" menu: each campaign, ad set or ad split by time or by audience and delivery, keyed by the row's id.
     *
     * @return array<string, array<int, array>> id => sub-rows (label + metrics)
     */
    public static function rowBreakdown(AdConnection $c, string $level, string $dim, Period $p): array
    {
        $lvl = ['campaigns' => 'campaign', 'ad_sets' => 'adset', 'ads' => 'ad'][$level] ?? throw new AdsException('Unknown section.');
        $date = fn ($r, $k = 'date_start') => \Illuminate\Support\Carbon::parse($r[$k]);
        [$extra, $label] = match ($dim) {
            'day' => [['time_increment' => 1], fn ($r) => $date($r)->format('D j M Y')],
            'week' => [['time_increment' => 7], fn ($r) => $date($r)->format('j M').' – '.$date($r, 'date_stop')->format('j M Y')],
            'month' => [['time_increment' => 'monthly'], fn ($r) => $date($r)->format('F Y')],
            'age' => [['breakdowns' => 'age'], fn ($r) => $r['age']],
            'gender' => [['breakdowns' => 'gender'], fn ($r) => ucfirst($r['gender'])],
            'age_gender' => [['breakdowns' => 'age,gender'], fn ($r) => $r['age'].' · '.ucfirst($r['gender'])],
            'country' => [['breakdowns' => 'country'], fn ($r) => $r['country']],
            'region' => [['breakdowns' => 'region'], fn ($r) => $r['region']],
            'platform' => [['breakdowns' => 'publisher_platform'], fn ($r) => ucwords(str_replace('_', ' ', $r['publisher_platform']))],
            'placement' => [['breakdowns' => 'publisher_platform,platform_position'], fn ($r) => ucwords(str_replace('_', ' ', $r['publisher_platform'].' · '.$r['platform_position']))],
            'device' => [['breakdowns' => 'impression_device'], fn ($r) => ucwords(str_replace('_', ' ', $r['impression_device']))],
            default => throw new AdsException('Unknown breakdown.'),
        };
        $rows = self::all($c->token(), self::graph("/{$c->external_account_id}/insights"), $extra + [
            'level' => $lvl, 'fields' => "{$lvl}_id,objective,".self::INSIGHTS, 'time_range' => self::range($p), 'limit' => 500,
        ], 30);
        $timed = in_array($dim, ['day', 'week', 'month'], true);

        return collect($rows)->groupBy(fn ($r) => (string) ($r["{$lvl}_id"] ?? ''))->map(fn ($g) => $g
            ->map(fn ($r) => ['label' => $label($r), 'sort' => $timed ? $r['date_start'] : -(int) ($r['impressions'] ?? 0)] + Metrics::derive(self::m($r, $r['objective'] ?? '')))
            ->sortBy('sort')->values()->all())->all();
    }

    /** Pause or enable a campaign, ad set or ad. */
    public static function setStatus(AdConnection $c, string $id, bool $active, string $level = 'campaigns'): void
    {
        self::own($c, $id);
        self::postTo($c, $id, ['status' => $active ? 'ACTIVE' : 'PAUSED']);
    }

    /** Daily budget of a campaign (campaign budget) or of an ad set (when the campaign has none). */
    public static function setBudget(AdConnection $c, string $id, float $amount, string $level = 'campaigns'): void
    {
        empty(self::own($c, $id, 'account_id,daily_budget')['daily_budget']) && throw new AdsException($level === 'campaigns'
            ? 'This campaign has no campaign daily budget (it is set on its ad sets, or it is a lifetime budget). Change it on its ad sets or in Meta Ads Manager.'
            : 'This ad set has no daily budget of its own (its campaign has the budget, or it is a lifetime budget).');
        self::postTo($c, $id, ['daily_budget' => (int) round($amount * self::unit($c))]);
    }

    public static function rename(AdConnection $c, string $id, string $name): void
    {
        self::own($c, $id);
        self::postTo($c, $id, ['name' => $name]);
    }

    /** Deletes the campaign with its ad sets and ads (Meta keeps it as Deleted for reporting). */
    public static function deleteCampaign(AdConnection $c, string $id): void
    {
        self::own($c, $id);
        AdConnection::http($c->token())->delete(self::graph("/$id"))->throw();
    }

    /**
     * The ad account itself, for Advertising settings and Billing and payments. Money fields come from Meta in the currency's minor units
     * (cents), except for whole-unit currencies.
     */
    public static function accountInfo(AdConnection $c): array
    {
        $r = AdConnection::http($c->token())->get(self::graph('/'.$c->external_account_id), ['fields' => 'name,account_id,account_status,disable_reason,currency,timezone_name,'
            .'business{name},amount_spent,balance,spend_cap,min_daily_budget,funding_source_details,created_time'])->throw()->json();
        $money = fn ($v) => is_numeric($v) ? (float) $v / self::unit($c) : null;

        return [
            'name' => $r['name'] ?? '', 'id' => $r['account_id'] ?? '', 'currency' => $r['currency'] ?? '', 'time_zone' => $r['timezone_name'] ?? '',
            'business' => $r['business']['name'] ?? null, 'created' => isset($r['created_time']) ? \Illuminate\Support\Carbon::parse($r['created_time'])->format('j M Y') : null,
            'status' => [1 => 'Active', 2 => 'Disabled', 3 => 'Unsettled', 7 => 'Pending risk review', 8 => 'Pending settlement', 9 => 'In grace period', 100 => 'Pending closure', 101 => 'Closed'][$r['account_status'] ?? 0] ?? 'Unknown',
            'active' => ($r['account_status'] ?? 0) == 1, 'disable_reason' => ! empty($r['disable_reason']) ? self::words((string) $r['disable_reason']) : null,
            'amount_spent' => $money($r['amount_spent'] ?? null), 'balance' => $money($r['balance'] ?? null),
            'spend_cap' => ! empty($r['spend_cap']) && $r['spend_cap'] !== '0' ? $money($r['spend_cap']) : null, 'min_daily_budget' => $money($r['min_daily_budget'] ?? null),
            'payment_method' => $r['funding_source_details']['display_string'] ?? null,
        ];
    }

    /** Events Manager: the account's Meta pixels (datasets) and custom conversions. */
    public static function events(AdConnection $c): array
    {
        $when = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->diffForHumans() : 'Never';
        $pixels = self::all($c->token(), self::graph("/{$c->external_account_id}/adspixels"), ['fields' => 'id,name,last_fired_time,is_unavailable,creation_time', 'limit' => 100]);
        $conversions = rescue(fn () => self::all($c->token(), self::graph("/{$c->external_account_id}/customconversions"), ['fields' => 'id,name,custom_event_type,last_fired_time,is_archived', 'limit' => 100]), [], false);

        return [
            'pixels' => array_map(fn ($p) => ['id' => (string) $p['id'], 'name' => $p['name'] ?? $p['id'], 'last' => $when($p['last_fired_time'] ?? null),
                'active' => empty($p['is_unavailable']) && ! empty($p['last_fired_time']), 'status' => ! empty($p['is_unavailable']) ? 'Unavailable' : (! empty($p['last_fired_time']) ? 'Active' : 'No activity yet')], $pixels),
            'conversions' => array_values(array_map(fn ($x) => ['id' => (string) $x['id'], 'name' => $x['name'] ?? '', 'event' => self::words($x['custom_event_type'] ?? ''),
                'last' => $when($x['last_fired_time'] ?? null)], array_filter($conversions, fn ($x) => empty($x['is_archived'])))),
        ];
    }

    /** Duplicates a campaign, ad set or ad with everything under it; the copy starts paused (Meta's /copies). */
    public static function duplicate(AdConnection $c, string $level, string $id): void
    {
        self::own($c, $id);
        AdConnection::http($c->token())->asForm()->post(self::graph("/$id/copies"), array_filter([
            'deep_copy' => $level === 'ads' ? null : 'true', 'status_option' => 'PAUSED',
            'rename_options' => json_encode(['rename_strategy' => 'DEEP_RENAME', 'rename_suffix' => ' - Copy']),
        ]))->throw();
    }

    /**
     * Ads Manager's targeting search: places (countries, regions, cities) or interests (detailed targeting).
     *
     * @return array<int, array{key:string, name:string, type:string}>
     */
    public static function searchTargeting(AdConnection $c, string $type, string $q): array
    {
        $params = $type === 'interest' ? ['type' => 'adinterest', 'q' => $q, 'limit' => 15]
            : ['type' => 'adgeolocation', 'q' => $q, 'location_types' => json_encode(['country', 'region', 'city']), 'limit' => 15];
        $rows = AdConnection::http($c->token())->get(self::graph('/search'), $params)->throw()->json('data', []);

        return array_map(fn ($r) => [
            'key' => (string) ($r['key'] ?? $r['id'] ?? ''), 'name' => (string) ($r['name'] ?? ''),
            'type' => $type === 'interest' ? (isset($r['audience_size_upper_bound']) ? number_format((int) $r['audience_size_upper_bound']).' people' : 'Interest')
                : trim(ucfirst((string) ($r['type'] ?? '')).(isset($r['country_name']) && ($r['type'] ?? '') !== 'country' ? ', '.$r['country_name'] : '')),
            'kind' => $type === 'interest' ? 'interest' : (string) ($r['type'] ?? 'country'), 'country' => (string) ($r['country_code'] ?? ''),
        ], $rows);
    }

    /** A page's instant forms, active and archived (Meta's Active / Archived switch), newest first. */
    public static function pageForms(AdConnection $c, string $pageId): array
    {
        $page = collect($c->meta['pages'] ?? [])->firstWhere('id', $pageId) ?? throw new AdsException('Choose one of the pages of this sign-in.');

        return array_map(fn ($f) => ['id' => (string) $f['id'], 'name' => $f['name'] ?? $f['id'], 'archived' => ($f['status'] ?? 'ACTIVE') !== 'ACTIVE',
            'created' => isset($f['created_time']) ? \Illuminate\Support\Carbon::parse($f['created_time'])->format('Y-m-d') : null],
            self::all($page['token'], self::graph("/{$page['id']}/leadgen_forms"), ['fields' => 'id,name,status,created_time', 'limit' => 100]));
    }

    /** Instagram accounts this ad account can run ads as. */
    public static function instagramAccounts(AdConnection $c): array
    {
        return array_map(fn ($a) => ['id' => (string) $a['id'], 'name' => $a['username'] ?? $a['id']],
            rescue(fn () => self::all($c->token(), self::graph("/{$c->external_account_id}/instagram_accounts"), ['fields' => 'id,username', 'limit' => 50]), [], false));
    }

    /** Objective => [Meta objective, performance goals (value => label) per conversion location]. */
    public const OBJECTIVES = [
        'awareness' => ['OUTCOME_AWARENESS', ['none' => ['REACH' => 'Maximise reach of ads', 'IMPRESSIONS' => 'Maximise number of impressions']]],
        'traffic' => ['OUTCOME_TRAFFIC', ['website' => ['LINK_CLICKS' => 'Maximise number of link clicks', 'LANDING_PAGE_VIEWS' => 'Maximise number of landing page views']]],
        'engagement' => ['OUTCOME_ENGAGEMENT', ['none' => ['POST_ENGAGEMENT' => 'Maximise engagement with a post']]],
        'leads' => ['OUTCOME_LEADS', ['instant_forms' => ['LEAD_GENERATION' => 'Maximise number of leads'], 'website' => ['OFFSITE_CONVERSIONS' => 'Maximise number of conversions']]],
        'sales' => ['OUTCOME_SALES', ['website' => ['OFFSITE_CONVERSIONS' => 'Maximise number of conversions']]],
    ];

    /**
     * Ads Manager's create flow: a new campaign with its ad set and ad, or a new ad set (and ad) in an existing campaign, or a new ad in an
     * existing ad set. Everything is created paused; with $d['start_now'] it is switched on once the ad is in place. If a later step fails, what
     * was made stays (paused) and the message says what is missing. If only switching it on fails, the publish still counts as done and
     * $warnings says so. Returns the campaign id.
     */
    public static function build(AdConnection $c, array $d): string
    {
        self::$warnings = [];
        $act = $c->external_account_id;
        $unit = self::unit($c);
        $new = [];   // what this call made, switched on at the end
        $post = fn (string $path, array $body, ?string $token = null) => AdConnection::http($token ?? $c->token())->asForm()->post(self::graph($path),
            array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, array_filter($body, fn ($v) => $v !== null && $v !== '')))->throw()->json();
        $time = fn (?string $v) => $v ? \Illuminate\Support\Carbon::parse($v, $d['tz'] ?? null)->toIso8601String() : null;
        [$objective] = self::OBJECTIVES[$d['objective']];
        $cbo = ! empty($d['cbo']);
        $budgetOnCampaign = $cbo || ! empty($d['existing_cbo']);   // an Advantage+ campaign budget: ad sets get none of their own
        $budget = fn (string $type, $amount) => [$type === 'lifetime' ? 'lifetime_budget' : 'daily_budget' => (int) round((float) $amount * $unit)];
        $bid = fn () => in_array($d['bid_strategy'] ?? '', ['COST_CAP', 'LOWEST_COST_WITH_BID_CAP'], true) && ! empty($d['bid_amount']) ? ['bid_amount' => (int) round((float) $d['bid_amount'] * $unit)] : [];

        // 1. campaign
        if ($d['mode'] === 'new') {
            $campaignId = (string) self::firstStep(fn () => $post("/$act/campaigns", [
                'name' => $d['campaign_name'], 'objective' => $objective, 'status' => 'PAUSED', 'buying_type' => 'AUCTION',
                'special_ad_categories' => $d['special_categories'] ?: [], 'special_ad_category_country' => $d['special_categories'] ? ($d['countries'] ?: ['US']) : null,
                ...($cbo ? $budget($d['budget_type'], $d['budget']) + ['bid_strategy' => $d['bid_strategy']] : []),
            ]))['id'];
            $new[] = $campaignId;
        } else {
            $campaignId = (string) $d['target_campaign'];
            self::own($c, $campaignId);
        }
        $made = $d['mode'] === 'new' ? 'The campaign was created (paused)' : 'Nothing was created in the campaign';
        try {
            // 2. ad set
            if (($d['adset_mode'] ?? 'create') === 'existing') {
                $adsetId = (string) $d['target_adset'];
                self::own($c, $adsetId);
            } else {
                $location = $d['conversion_location'];
                $geo = array_filter([
                    'countries' => $d['countries'] ?: null,
                    'regions' => array_map(fn ($k) => ['key' => $k], $d['regions'] ?? []) ?: null,
                    'cities' => array_map(fn ($k) => ['key' => $k], $d['cities'] ?? []) ?: null,
                ]);
                $targeting = array_filter([
                    'geo_locations' => $geo ?: ['countries' => ['US']], 'age_min' => (int) $d['age_min'], 'age_max' => (int) $d['age_max'],
                    'genders' => ['men' => [1], 'women' => [2]][$d['gender']] ?? null,
                    'flexible_spec' => ($d['interests'] ?? []) ? [['interests' => array_map(fn ($i) => ['id' => $i], $d['interests'])]] : null,
                    'custom_audiences' => ($d['custom_audiences'] ?? []) ? array_map(fn ($i) => ['id' => $i], $d['custom_audiences']) : null,
                    'publisher_platforms' => ($d['placements'] ?? 'advantage') === 'manual' ? $d['platforms'] : null,
                    'targeting_automation' => ['advantage_audience' => ! empty($d['advantage_audience']) ? 1 : 0],
                ], fn ($v) => $v !== null);
                $promoted = match (true) {
                    $location === 'instant_forms' => ['page_id' => $d['page_id']],
                    $location === 'website' && in_array($d['objective'], ['leads', 'sales'], true) => ['pixel_id' => $d['pixel_id'], 'custom_event_type' => $d['objective'] === 'sales' ? 'PURCHASE' : 'LEAD'],
                    in_array($d['objective'], ['awareness', 'engagement'], true) => ['page_id' => $d['page_id']],
                    default => null,
                };
                $adsetId = (string) $post("/$act/adsets", [
                    'name' => $d['adset_name'], 'campaign_id' => $campaignId, 'status' => 'PAUSED', 'billing_event' => 'IMPRESSIONS',
                    'optimization_goal' => $d['performance_goal'], 'destination_type' => ['instant_forms' => 'ON_AD', 'website' => 'WEBSITE'][$location] ?? null,
                    'promoted_object' => $promoted, 'targeting' => $targeting, 'start_time' => $time($d['start_time'] ?? null), 'end_time' => $time($d['end_time'] ?? null),
                    ...($budgetOnCampaign ? [] : $budget($d['adset_budget_type'], $d['adset_budget']) + ['bid_strategy' => $d['bid_strategy']]), ...$bid(),
                ])['id'];
                $new[] = $adsetId;
                $made = $d['mode'] === 'new' ? 'The campaign and ad set were created (paused)' : 'The ad set was created (paused)';
            }

            // 3. ad: image, instant form (existing or new), creative, ad
            $page = collect($c->meta['pages'] ?? [])->firstWhere('id', $d['page_id']);
            $page || throw new AdsException('choose one of the pages of this sign-in');
            $site = (string) ($d['website'] ?? '');   // optional with an instant form (then only the thank-you screen links to it)
            $hash = collect($post("/$act/adimages", ['bytes' => base64_encode($d['image'])])['images'] ?? [])->first()['hash'] ?? throw new AdsException('the image was not accepted');
            $form = null;
            if (($d['destination'] ?? 'website') === 'instant_form') {
                $form = ($d['form_mode'] ?? 'new') === 'existing' ? (string) $d['form_id'] : (string) $post("/{$page['id']}/leadgen_forms", [
                    'name' => ($d['form_name'] ?? '') ?: mb_substr($d['ad_name'], 0, 90).' form '.now()->format('YmdHis'), 'locale' => 'en_US',
                    'questions' => array_map(fn ($q) => ['type' => $q], $d['questions']),
                    'privacy_policy' => ['url' => $d['privacy_url'], 'link_text' => 'Privacy policy'], 'follow_up_action_url' => $site ?: $d['privacy_url'],
                    'is_optimized_for_quality' => ! empty($d['higher_intent']) ? 'true' : null,   // Higher intent: a review screen before submitting
                    'context_card' => ($d['intro_headline'] ?? '') ? ['title' => $d['intro_headline'], 'style' => 'PARAGRAPH_STYLE', 'content' => array_values(array_filter([($d['intro_text'] ?? '') ?: null]))] : null,
                    'thank_you_page' => ($d['thanks_title'] ?? '') ? array_filter(['title' => $d['thanks_title'], 'body' => ($d['thanks_body'] ?? '') ?: null,
                        'button_type' => $site ? 'VIEW_WEBSITE' : 'NONE', 'button_text' => $site ? (($d['thanks_button'] ?? '') ?: 'View website') : null, 'website_url' => $site ?: null]) : null,
                ], $page['token'])['id'];
            }
            $creative = (string) $post("/$act/adcreatives", ['name' => $d['ad_name'].' creative', 'url_tags' => ($d['url_tags'] ?? '') ?: null,
                'contextual_multi_ads' => ['enroll_status' => ! empty($d['multi_advertiser']) ? 'OPT_IN' : 'OPT_OUT'], 'object_story_spec' => array_filter([
                'page_id' => $page['id'], 'instagram_user_id' => ($d['instagram_id'] ?? '') ?: null,
                'link_data' => array_filter([
                    'message' => $d['primary_text'], 'name' => $d['headline'], 'description' => ($d['description'] ?? '') ?: null, 'image_hash' => $hash,
                    'link' => $form ? ($site ?: 'https://fb.me/') : $site,
                    'call_to_action' => ['type' => $d['cta'], 'value' => $form ? ['lead_gen_form_id' => $form] : ['link' => $site]],
                ]),
            ])])['id'];
            $new[] = (string) $post("/$act/ads", ['name' => $d['ad_name'], 'adset_id' => $adsetId, 'creative' => ['creative_id' => $creative], 'status' => 'PAUSED',
                'tracking_specs' => ! empty($d['track_website']) && ! empty($d['track_pixel']) ? [['action.type' => ['offsite_conversion'], 'fb_pixel' => [$d['track_pixel']]]] : null])['id'];
        } catch (AdsException|\Illuminate\Http\Client\RequestException|\Illuminate\Http\Client\ConnectionException $e) {
            throw new AdsException("$made, but the rest could not be added: ".self::why($e).' Finish it in Ads Manager.');
        }
        if (! empty($d['start_now'])) {   // everything exists by now: a failure here is a warning, or publishing again would make a second campaign
            try {
                foreach (array_reverse($new) as $id) {   // the ad first and the campaign last, so nothing runs until all of it is on
                    $post("/$id", ['status' => 'ACTIVE']);
                }
            } catch (AdsException|\Illuminate\Http\Client\RequestException|\Illuminate\Http\Client\ConnectionException $e) {
                report($e);
                self::$warnings[] = AdsException::unanswered($e)
                    ? 'Meta did not confirm that it is switched on, so it may be paused or already running. Check it in Ads Manager before you publish it again.'
                    : 'It could not be switched on ('.rtrim(AdsException::reason($e), '. ').'). Switch it on in Ads Manager; publishing it again would make a second campaign.';
            }
        }

        return $campaignId;
    }

    /** What the last build() could not finish after everything was created, for the success message. @var string[] */
    public static array $warnings = [];

    /** Why a step of a new campaign failed, for the message. */
    private static function why(\Throwable $e): string
    {
        return AdsException::unanswered($e) ? 'Meta did not answer, so the last step may have gone through. Check it before you publish again.' : AdsException::reason($e);
    }

    /** Creates the campaign itself; without a clear answer the message says to look for it first. */
    private static function firstStep(\Closure $create): mixed
    {
        return AdsException::creating($create, 'Meta did not answer, so the campaign may already have been created (paused). Check Ads Manager before you publish it again.');
    }

    /** Deletes a campaign, ad set or ad of this account (with everything under it). */
    public static function remove(AdConnection $c, string $level, string $id): void
    {
        self::own($c, $id);
        AdConnection::http($c->token())->delete(self::graph("/$id"))->throw();
    }

    /** Which ad account a campaign belongs to ("act_…"), to file a page's lead under the right account. Cached: campaigns never move. */
    public static function campaignAccount(AdConnection $c, string $campaignId): ?string
    {
        if (! preg_match('/^\d+$/', $campaignId)) {
            return null;
        }

        return \Illuminate\Support\Facades\Cache::remember("meta-campaign-account:$campaignId", now()->addDays(30), fn () => ($a = AdConnection::http($c->token())
            ->get(self::graph("/$campaignId"), ['fields' => 'account_id'])->throw()->json('account_id')) ? 'act_'.$a : null);
    }

    /**
     * A paused campaign with a campaign daily budget and, when the ad is given, everything under it (all paused): for leads an instant form on the
     * page, the image, an ad set targeting the countries and ages, the creative and the ad. If a later step fails the campaign stays, paused,
     * and the message says what is missing.
     */
    public static function createCampaign(AdConnection $c, array $d): string
    {
        self::$warnings = [];
        $act = $c->external_account_id;
        $leads = $d['goal'] === 'leads';
        $post = fn (string $path, array $body, ?string $token = null) => AdConnection::http($token ?? $c->token())->asForm()->post(self::graph($path),
            array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $body))->throw()->json();

        $id = (string) self::firstStep(fn () => $post("/$act/campaigns", [
            'name' => $d['name'], 'objective' => $leads ? 'OUTCOME_LEADS' : 'OUTCOME_TRAFFIC', 'status' => 'PAUSED',
            'special_ad_categories' => [], 'daily_budget' => (int) round($d['budget'] * self::unit($c)), 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP',
        ]))['id'];
        if (empty($d['image'])) {
            return $id;
        }
        $page = collect($c->meta['pages'] ?? [])->firstWhere('id', $d['page_id']);
        try {
            $page || throw new AdsException('choose one of the pages of this login');
            $form = $leads ? (string) $post("/{$page['id']}/leadgen_forms", [
                'name' => mb_substr($d['name'], 0, 90).' form '.now()->format('YmdHis'), 'locale' => 'en_US',
                'questions' => array_map(fn ($q) => ['type' => $q], $d['questions']),
                'privacy_policy' => ['url' => $d['privacy_url'], 'link_text' => 'Privacy policy'], 'follow_up_action_url' => $d['website'],
            ], $page['token'])['id'] : null;
            $hash = collect($post("/$act/adimages", ['bytes' => base64_encode($d['image'])])['images'] ?? [])->first()['hash'] ?? throw new AdsException('the image was not accepted');
            $adset = (string) $post("/$act/adsets", array_filter([
                'name' => $d['name'].' ad set', 'campaign_id' => $id, 'status' => 'PAUSED', 'billing_event' => 'IMPRESSIONS',
                'optimization_goal' => $leads ? 'LEAD_GENERATION' : 'LINK_CLICKS', 'destination_type' => $leads ? 'ON_AD' : 'WEBSITE',
                'promoted_object' => $leads ? ['page_id' => $page['id']] : null,
                'targeting' => ['geo_locations' => ['countries' => $d['countries']], 'age_min' => (int) $d['age_min'], 'age_max' => (int) $d['age_max'],
                    'targeting_automation' => ['advantage_audience' => 0]],
            ]))['id'];
            $creative = (string) $post("/$act/adcreatives", ['name' => $d['name'].' creative', 'object_story_spec' => ['page_id' => $page['id'], 'link_data' => [
                'message' => $d['message'], 'name' => $d['headline'], 'link' => $d['website'], 'image_hash' => $hash,
                'call_to_action' => $leads ? ['type' => 'SIGN_UP', 'value' => ['lead_gen_form_id' => $form]] : ['type' => 'LEARN_MORE', 'value' => ['link' => $d['website']]],
            ]]])['id'];
            $post("/$act/ads", ['name' => $d['name'].' ad', 'adset_id' => $adset, 'creative' => ['creative_id' => $creative], 'status' => 'PAUSED']);
        } catch (AdsException|\Illuminate\Http\Client\RequestException|\Illuminate\Http\Client\ConnectionException $e) {
            throw new AdsException('The campaign was created (paused), but its '.($leads ? 'lead form, ' : '').'ad set or ad could not be added: '.self::why($e).' Finish it in Ads Manager.');
        }

        return $id;
    }

    /** Asks Meta to push new leads of each page to the app's webhook (Leads Retrieval), so they arrive within seconds. Failures are ignored: polling still runs. */
    public static function subscribePages(array $pages): void
    {
        foreach ($pages as $p) {
            if (! empty($p['token'])) {
                rescue(fn () => Http::withToken($p['token'])->asForm()->post(self::graph("/{$p['id']}/subscribed_apps"), ['subscribed_fields' => 'leadgen'])->throw(), report: false);
            }
        }
    }

    /**
     * Instant lead delivery per page: whether the page pushes its leads to this app's webhook (subscribed to "leadgen").
     *
     * @return array<int, array{id:string, name:string, subscribed:?bool, error:?string}>
     */
    public static function pageSubscriptions(AdConnection $c): array
    {
        $app = (string) config('services.meta.app_id');

        return array_map(function ($p) use ($app) {
            if (empty($p['token'])) {
                return ['id' => (string) $p['id'], 'name' => $p['name'] ?? $p['id'], 'subscribed' => null, 'error' => 'No page access: sign in again and allow this page.'];
            }
            try {
                $apps = Http::withToken($p['token'])->acceptJson()->get(self::graph("/{$p['id']}/subscribed_apps"))->throw()->json('data', []);
                $mine = collect($apps)->first(fn ($a) => (string) ($a['id'] ?? '') === $app);

                return ['id' => (string) $p['id'], 'name' => $p['name'] ?? $p['id'], 'subscribed' => $mine && in_array('leadgen', $mine['subscribed_fields'] ?? [], true), 'error' => null];
            } catch (\Throwable $e) {
                return ['id' => (string) $p['id'], 'name' => $p['name'] ?? $p['id'], 'subscribed' => null, 'error' => AdsException::reason($e)];
            }
        }, $c->meta['pages'] ?? []);
    }

    /** Subscribes every page of this sign-in to the leadgen webhook. @return array{done:int, failed:array<string,string>} page name => why Meta refused */
    public static function subscribeLeadPages(AdConnection $c): array
    {
        $done = 0;
        $failed = [];
        foreach ($c->meta['pages'] ?? [] as $p) {
            try {
                empty($p['token']) && throw new AdsException('No page access: sign in again and allow this page.');
                Http::withToken($p['token'])->asForm()->post(self::graph("/{$p['id']}/subscribed_apps"), ['subscribed_fields' => 'leadgen'])->throw();
                $done++;
            } catch (\Throwable $e) {
                $failed[$p['name'] ?? $p['id']] = AdsException::reason($e);
            }
        }

        return ['done' => $done, 'failed' => $failed];
    }

    /** One lead by id (from the webhook), read with the page's token. */
    public static function lead(array $page, string $leadId): array
    {
        $l = Http::withToken($page['token'])->acceptJson()->get(self::graph('/'.rawurlencode($leadId)), ['fields' => 'id,created_time,field_data,campaign_id,campaign_name,adset_id,adset_name,ad_id,ad_name,form_id'])->throw()->json();

        return self::shape($l, $page, null);
    }

    private static function shape(array $l, array $p, ?string $form): array
    {
        return [
            'id' => (string) $l['id'], 'at' => $l['created_time'] ?? null,
            'answers' => array_map(fn ($a) => ['key' => strtolower((string) ($a['name'] ?? '')), 'label' => ucfirst(str_replace('_', ' ', (string) ($a['name'] ?? ''))),
                'value' => implode(', ', (array) ($a['values'] ?? []))], $l['field_data'] ?? []),
            'info' => array_filter(['page' => $p['name'] ?? null, 'form' => $form, 'campaign' => $l['campaign_name'] ?? null,
                'campaign_id' => $l['campaign_id'] ?? null, 'adset' => $l['adset_name'] ?? null, 'adset_id' => $l['adset_id'] ?? null,
                'ad' => $l['ad_name'] ?? null, 'ad_id' => $l['ad_id'] ?? null, 'form_id' => $l['form_id'] ?? null]),
        ];
    }

    public static function manageUrl(AdConnection $c): string
    {
        return 'https://adsmanager.facebook.com/adsmanager/manage/campaigns?act='.substr((string) $c->external_account_id, 4);
    }

    /**
     * Lead-form leads submitted since $since, from every lead form of every page the login manages (each page's own token).
     *
     * @return array<int, array{id:string, at:?string, answers:array, info:array}>
     */
    public static function leads(AdConnection $c, CarbonInterface $since, array &$seenPages = []): array
    {
        $c->token();   // the page tokens die with the user token: stop early with a clear message
        $out = [];
        foreach ($c->meta['pages'] ?? [] as $p) {
            if (empty($p['token']) || in_array((string) $p['id'], $seenPages, true)) {
                continue;
            }
            $seenPages[] = (string) $p['id'];
            foreach (self::all($p['token'], self::graph("/{$p['id']}/leadgen_forms"), ['fields' => 'id,name', 'limit' => 100]) as $f) {
                $rows = self::all($p['token'], self::graph("/{$f['id']}/leads"), [
                    'fields' => 'id,created_time,field_data,campaign_id,campaign_name,adset_id,adset_name,ad_id,ad_name', 'limit' => 100,
                    'filtering' => json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $since->getTimestamp()]]),
                ]);
                foreach ($rows as $l) {
                    $out[] = self::shape($l, $p, $f['name'] ?? null);
                }
            }
        }

        return $out;
    }
}
