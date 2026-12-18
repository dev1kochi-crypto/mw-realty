<?php

namespace App\Services\Ads;

use App\Models\AdConnection;

/**
 * Google Ads: who and where campaigns reach, and the extras on their ads. Negative keywords, URL inclusions/exclusions, locations, ad
 * schedule, audience segments, demographics and assets. Uses GoogleAds' query helpers; every id that reaches a query is cast to an integer
 * and every resource name is built from those integers, so request input never reaches GAQL as text.
 *
 * Row ids: negative keywords "c~campaignId~criterionId" (campaign), "g~adGroupId~criterionId" (ad group), "l~campaignId~sharedSetId"
 * (a negative keyword list on a campaign); URL rules, locations and ad schedule "campaignId~criterionId"; audience segments like negative
 * keywords; assets "u~assetId~FIELD" (account), "c~campaignId~assetId~FIELD", "g~adGroupId~assetId~FIELD", "a~..." (inside an ad).
 */
class GoogleAdsTargeting
{
    /** Asset field types => chip key (Assets > type chips). */
    public const CHIPS = [
        'MARKETING_IMAGE' => 'image', 'SQUARE_MARKETING_IMAGE' => 'image', 'PORTRAIT_MARKETING_IMAGE' => 'image', 'AD_IMAGE' => 'image',
        'BUSINESS_NAME' => 'business_name', 'BUSINESS_LOGO' => 'business_logo', 'LOGO' => 'business_logo', 'LANDSCAPE_LOGO' => 'business_logo',
        'SITELINK' => 'sitelink', 'HEADLINE' => 'headline', 'LONG_HEADLINE' => 'headline', 'DESCRIPTION' => 'description', 'CALLOUT' => 'callout',
        'STRUCTURED_SNIPPET' => 'structured_snippet', 'CALL' => 'call', 'LEAD_FORM' => 'lead_form', 'PRICE' => 'price', 'PROMOTION' => 'promotion',
        'HOTEL_CALLOUT' => 'callout', 'LOCATION' => 'location', 'AFFILIATE_LOCATION' => 'location', 'MOBILE_APP' => 'app', 'BUSINESS_MESSAGE' => 'message',
    ];

    public const CHIP_LABELS = [
        // in Google Ads' order; 'other' (types not listed) shows only when there are some
        'image' => 'Image', 'business_name' => 'Business name', 'business_logo' => 'Business logo', 'sitelink' => 'Sitelink', 'headline' => 'Headline',
        'description' => 'Description', 'callout' => 'Callout', 'structured_snippet' => 'Structured snippet', 'call' => 'Call', 'lead_form' => 'Lead form',
        'message' => 'Message', 'location' => 'Location', 'price' => 'Price', 'app' => 'App', 'promotion' => 'Promotion', 'other' => 'Other',
    ];

    public const DAYS = ['MONDAY' => 'Monday', 'TUESDAY' => 'Tuesday', 'WEDNESDAY' => 'Wednesday', 'THURSDAY' => 'Thursday', 'FRIDAY' => 'Friday', 'SATURDAY' => 'Saturday', 'SUNDAY' => 'Sunday'];

    private const MINUTES = ['ZERO' => '00', 'FIFTEEN' => '15', 'THIRTY' => '30', 'FORTY_FIVE' => '45'];

    private static function q(AdConnection $c, string $query): array
    {
        return GoogleAds::search($c, $query);
    }

    private static function w(?string $enum): string
    {
        return GoogleAds::words($enum);
    }

    private static function res(AdConnection $c, string $collection, string $tail): string
    {
        return "customers/{$c->external_account_id}/$collection/$tail";
    }

    /** "Bid adj." column: Google's multiplier as a percentage ("+20%"), or a dash when there is none. */
    private static function bidAdj($modifier): string
    {
        return is_numeric($modifier) && (float) $modifier > 0 && abs((float) $modifier - 1) > 0.0001 ? sprintf('%+d%%', round(((float) $modifier - 1) * 100)) : '—';
    }

    /** Metrics keyed by the tail of a view's resource name ("123~456"), for criteria that had traffic. */
    private static function viewMetrics(AdConnection $c, string $view, Period $p, string $where = ''): array
    {
        return GoogleAds::sumBy(self::q($c, "SELECT $view.resource_name, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions FROM $view WHERE "
            .GoogleAds::during($p).$where), fn ($r) => basename((string) data_get($r, lcfirst(str_replace('_', '', ucwords($view, '_'))).'.resourceName')));
    }

    private static function campaignWhere(?string $campaign): string
    {
        return $campaign ? ' AND campaign.id = '.(int) $campaign : '';
    }

    /** One of this class's levels as table rows (metrics where Google has them for the period). */
    public static function rows(AdConnection $c, string $level, Period $p, ?string $campaign = null): array
    {
        $cw = self::campaignWhere($campaign)." AND campaign.status != 'REMOVED'";

        return match ($level) {
            'negative_keywords' => self::negativeKeywords($c, $cw),
            'url_inclusions', 'url_exclusions' => self::urlRules($c, $cw, $level === 'url_exclusions'),
            'locations', 'location_exclusions' => self::locations($c, $p, $cw, $level === 'location_exclusions'),
            'locations_of_interest' => self::interest($c, $p),
            'ad_schedule' => self::schedule($c, $p, $cw),
            'audience_segments', 'audience_exclusions' => self::audienceSegments($c, $p, $cw, $level === 'audience_exclusions'),
            'demographics' => self::demographics($c, $p),
            'assets' => self::assets($c, $p, $cw, $campaign === null),
            'asset_performance' => self::assetPerformance($c, $p, $cw),
            default => throw new AdsException('Unknown section.'),
        };
    }

    /** URL rules on campaigns and ad groups: webpage criteria, inclusions (negative = false) or exclusions. */
    private static function urlRules(AdConnection $c, string $cw, bool $excluded): array
    {
        $neg = $excluded ? 'TRUE' : 'FALSE';
        $rule = function ($r, $path) {
            $conds = collect(data_get($r, "$path.webpage.conditions", []))->map(fn ($x) => self::w($x['operand'] ?? 'URL').' '.strtolower(self::w($x['operator'] ?? 'CONTAINS')).' '.($x['argument'] ?? ''));

            return $conds->implode(' and ') ?: (string) data_get($r, "$path.webpage.criterionName", 'All pages');
        };
        $camp = array_map(fn ($r) => ['id' => 'c~'.$r['campaign']['id'].'~'.data_get($r, 'campaignCriterion.criterionId'), 'rule' => $rule($r, 'campaignCriterion'), 'name' => $rule($r, 'campaignCriterion'),
            'level' => 'Campaign', 'campaign' => $r['campaign']['name'] ?? '', 'campaign_id' => (string) $r['campaign']['id'], 'ad_group' => '—', 'active' => true],
            self::q($c, "SELECT campaign.id, campaign.name, campaign_criterion.criterion_id, campaign_criterion.webpage.criterion_name, campaign_criterion.webpage.conditions FROM campaign_criterion WHERE campaign_criterion.type = 'WEBPAGE' AND campaign_criterion.negative = $neg$cw"));
        $group = array_map(fn ($r) => ['id' => 'g~'.$r['adGroup']['id'].'~'.data_get($r, 'adGroupCriterion.criterionId'), 'rule' => $rule($r, 'adGroupCriterion'), 'name' => $rule($r, 'adGroupCriterion'),
            'level' => 'Ad group', 'campaign' => $r['campaign']['name'] ?? '', 'campaign_id' => (string) ($r['campaign']['id'] ?? ''), 'ad_group' => $r['adGroup']['name'] ?? '', 'active' => true],
            self::q($c, "SELECT campaign.id, campaign.name, ad_group.id, ad_group.name, ad_group_criterion.criterion_id, ad_group_criterion.webpage.criterion_name, ad_group_criterion.webpage.conditions FROM ad_group_criterion WHERE ad_group_criterion.type = 'WEBPAGE' AND ad_group_criterion.negative = $neg AND ad_group_criterion.status != 'REMOVED'$cw"));

        return [...$camp, ...$group];
    }

    /** The account's negative keyword lists, for adding keywords to one. @return array<string, string> id => name */
    public static function negativeLists(AdConnection $c): array
    {
        return collect(self::q($c, "SELECT shared_set.id, shared_set.name FROM shared_set WHERE shared_set.type = 'NEGATIVE_KEYWORDS' AND shared_set.status = 'ENABLED' ORDER BY shared_set.name"))
            ->mapWithKeys(fn ($r) => [(string) data_get($r, 'sharedSet.id') => (string) data_get($r, 'sharedSet.name')])->all();
    }

    private static function negativeKeywords(AdConnection $c, string $cw): array
    {
        $kw = fn ($r, $path) => ['keyword' => data_get($r, "$path.keyword.text", ''), 'name' => data_get($r, "$path.keyword.text", ''), 'match_type' => self::w(data_get($r, "$path.keyword.matchType")), 'active' => true];
        $camp = array_map(fn ($r) => ['id' => 'c~'.$r['campaign']['id'].'~'.data_get($r, 'campaignCriterion.criterionId'), 'level' => 'Campaign', 'campaign' => $r['campaign']['name'] ?? '',
            'campaign_id' => (string) $r['campaign']['id'], 'ad_group' => '—'] + $kw($r, 'campaignCriterion'),
            self::q($c, "SELECT campaign.id, campaign.name, campaign_criterion.criterion_id, campaign_criterion.keyword.text, campaign_criterion.keyword.match_type FROM campaign_criterion WHERE campaign_criterion.type = 'KEYWORD' AND campaign_criterion.negative = TRUE$cw"));
        $group = array_map(fn ($r) => ['id' => 'g~'.$r['adGroup']['id'].'~'.data_get($r, 'adGroupCriterion.criterionId'), 'level' => 'Ad group', 'campaign' => $r['campaign']['name'] ?? '',
            'campaign_id' => (string) ($r['campaign']['id'] ?? ''), 'ad_group' => $r['adGroup']['name'] ?? ''] + $kw($r, 'adGroupCriterion'),
            self::q($c, "SELECT campaign.id, campaign.name, ad_group.id, ad_group.name, ad_group_criterion.criterion_id, ad_group_criterion.keyword.text, ad_group_criterion.keyword.match_type FROM ad_group_criterion WHERE ad_group_criterion.type = 'KEYWORD' AND ad_group_criterion.negative = TRUE AND ad_group_criterion.status != 'REMOVED'$cw"));
        $lists = array_map(fn ($r) => ['id' => 'l~'.$r['campaign']['id'].'~'.data_get($r, 'sharedSet.id'), 'keyword' => 'List: '.data_get($r, 'sharedSet.name', ''), 'name' => data_get($r, 'sharedSet.name', ''),
            'match_type' => number_format((int) data_get($r, 'sharedSet.memberCount', 0)).' keywords', 'level' => 'Negative keyword list', 'campaign' => $r['campaign']['name'] ?? '', 'campaign_id' => (string) $r['campaign']['id'], 'ad_group' => '—', 'active' => true],
            self::q($c, "SELECT campaign.id, campaign.name, shared_set.id, shared_set.name, shared_set.member_count FROM campaign_shared_set WHERE shared_set.type = 'NEGATIVE_KEYWORDS' AND campaign_shared_set.status = 'ENABLED'$cw"));

        return [...$camp, ...$group, ...$lists];
    }

    /** Geo target names and types by id. */
    private static function geoNames(AdConnection $c, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $ids ? collect(self::q($c, 'SELECT geo_target_constant.id, geo_target_constant.name, geo_target_constant.canonical_name, geo_target_constant.target_type FROM geo_target_constant WHERE geo_target_constant.id IN ('.implode(',', array_slice($ids, 0, 1000)).')'))
            ->mapWithKeys(fn ($r) => [(int) data_get($r, 'geoTargetConstant.id') => ['name' => data_get($r, 'geoTargetConstant.canonicalName') ?: data_get($r, 'geoTargetConstant.name'), 'type' => data_get($r, 'geoTargetConstant.targetType')]])->all() : [];
    }

    private static function locations(AdConnection $c, Period $p, string $cw, bool $excluded): array
    {
        $rows = self::q($c, 'SELECT campaign.id, campaign.name, campaign_criterion.criterion_id, campaign_criterion.location.geo_target_constant, campaign_criterion.bid_modifier FROM campaign_criterion '
            ."WHERE campaign_criterion.type = 'LOCATION' AND campaign_criterion.negative = ".($excluded ? 'TRUE' : 'FALSE').$cw);
        $geo = self::geoNames($c, array_map(fn ($r) => basename((string) data_get($r, 'campaignCriterion.location.geoTargetConstant')), $rows));
        $m = $excluded ? [] : self::viewMetrics($c, 'location_view', $p);

        return array_map(function ($r) use ($geo, $m) {
            $key = $r['campaign']['id'].'~'.data_get($r, 'campaignCriterion.criterionId');
            $g = $geo[(int) basename((string) data_get($r, 'campaignCriterion.location.geoTargetConstant'))] ?? ['name' => 'Location '.basename((string) data_get($r, 'campaignCriterion.location.geoTargetConstant')), 'type' => null];

            return ['id' => $key, 'location' => $g['name'], 'name' => $g['name'], 'type' => $g['type'] ?: '—', 'campaign' => $r['campaign']['name'] ?? '', 'campaign_id' => (string) $r['campaign']['id'],
                'bid_adj' => self::bidAdj(data_get($r, 'campaignCriterion.bidModifier')), 'active' => true, ...($m[$key] ?? GoogleAds::zero())];
        }, $rows);
    }

    private static function interest(AdConnection $c, Period $p): array
    {
        $rows = GoogleAds::sumBy(self::q($c, 'SELECT geographic_view.country_criterion_id, geographic_view.location_type, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions '
            ."FROM geographic_view WHERE geographic_view.location_type = 'AREA_OF_INTEREST' AND ".GoogleAds::during($p)), fn ($r) => data_get($r, 'geographicView.countryCriterionId'));
        $geo = self::geoNames($c, array_keys($rows));

        return collect($rows)->map(fn ($m, $id) => ['label' => $geo[(int) $id]['name'] ?? "Location $id", 'name' => $geo[(int) $id]['name'] ?? "Location $id"] + $m)->sortByDesc('impressions')->values()->all();
    }

    private static function schedule(AdConnection $c, Period $p, string $cw): array
    {
        $m = self::viewMetrics($c, 'ad_schedule_view', $p);
        $order = array_flip(array_keys(self::DAYS));
        $rows = array_map(function ($r) use ($m) {
            $s = data_get($r, 'campaignCriterion.adSchedule', []);
            $key = $r['campaign']['id'].'~'.data_get($r, 'campaignCriterion.criterionId');
            $time = fn ($h, $min) => sprintf('%02d:%s', (int) $h, self::MINUTES[$min ?? 'ZERO'] ?? '00');
            $label = (self::DAYS[$s['dayOfWeek'] ?? ''] ?? self::w($s['dayOfWeek'] ?? '')).', '.$time($s['startHour'] ?? 0, $s['startMinute'] ?? null).' – '.$time($s['endHour'] ?? 24, $s['endMinute'] ?? null);

            return ['id' => $key, 'schedule_day' => $label, 'name' => $label, 'day' => $s['dayOfWeek'] ?? '', 'start' => (int) ($s['startHour'] ?? 0), 'campaign' => $r['campaign']['name'] ?? '',
                'campaign_id' => (string) $r['campaign']['id'], 'bid_adj' => self::bidAdj(data_get($r, 'campaignCriterion.bidModifier')), 'active' => true, ...($m[$key] ?? GoogleAds::zero())];
        }, self::q($c, 'SELECT campaign.id, campaign.name, campaign_criterion.criterion_id, campaign_criterion.ad_schedule.day_of_week, campaign_criterion.ad_schedule.start_hour, '
            .'campaign_criterion.ad_schedule.start_minute, campaign_criterion.ad_schedule.end_hour, campaign_criterion.ad_schedule.end_minute, campaign_criterion.bid_modifier '
            ."FROM campaign_criterion WHERE campaign_criterion.type = 'AD_SCHEDULE'$cw"));
        usort($rows, fn ($a, $b) => [$a['campaign'], $order[$a['day']] ?? 9, $a['start']] <=> [$b['campaign'], $order[$b['day']] ?? 9, $b['start']]);

        return $rows;
    }

    private static function audienceSegments(AdConnection $c, Period $p, string $cw, bool $excluded): array
    {
        $types = "('USER_LIST', 'USER_INTEREST', 'CUSTOM_AUDIENCE', 'COMBINED_AUDIENCE', 'AUDIENCE', 'CUSTOM_AFFINITY', 'CUSTOM_INTENT')";
        $neg = $excluded ? 'TRUE' : 'FALSE';
        $mc = $excluded ? [] : self::viewMetrics($c, 'campaign_audience_view', $p);
        $mg = $excluded ? [] : self::viewMetrics($c, 'ad_group_audience_view', $p);
        $row = fn ($r, $path, $key, $level, $m) => ['id' => $key, 'segment' => data_get($r, "$path.displayName") ?: self::w(data_get($r, "$path.type")), 'name' => data_get($r, "$path.displayName") ?: self::w(data_get($r, "$path.type")),
            'type' => self::w(data_get($r, "$path.type")), 'level' => $level, 'campaign' => $r['campaign']['name'] ?? '', 'campaign_id' => (string) ($r['campaign']['id'] ?? ''),
            'ad_group' => $r['adGroup']['name'] ?? '—', 'bid_adj' => self::bidAdj(data_get($r, "$path.bidModifier")), 'active' => true];

        $camp = array_map(function ($r) use ($row, $mc) {
            $k = $r['campaign']['id'].'~'.data_get($r, 'campaignCriterion.criterionId');

            return $row($r, 'campaignCriterion', "c~$k", 'Campaign', null) + ($mc[$k] ?? GoogleAds::zero());
        }, self::q($c, 'SELECT campaign.id, campaign.name, campaign_criterion.criterion_id, campaign_criterion.type, campaign_criterion.display_name, campaign_criterion.bid_modifier '
            ."FROM campaign_criterion WHERE campaign_criterion.type IN $types AND campaign_criterion.negative = $neg$cw"));
        $group = array_map(function ($r) use ($row, $mg) {
            $k = $r['adGroup']['id'].'~'.data_get($r, 'adGroupCriterion.criterionId');

            return $row($r, 'adGroupCriterion', "g~$k", 'Ad group', null) + ($mg[$k] ?? GoogleAds::zero());
        }, self::q($c, 'SELECT campaign.id, campaign.name, ad_group.id, ad_group.name, ad_group_criterion.criterion_id, ad_group_criterion.type, ad_group_criterion.display_name, ad_group_criterion.bid_modifier '
            ."FROM ad_group_criterion WHERE ad_group_criterion.type IN $types AND ad_group_criterion.negative = $neg AND ad_group_criterion.status != 'REMOVED'$cw"));

        return [...$camp, ...$group];
    }

    private static function demographics(AdConnection $c, Period $p): array
    {
        $out = [];
        $label = fn (string $v) => match (true) {
            str_starts_with($v, 'AGE_RANGE_') => ['65_UP' => '65+', 'UNDETERMINED' => 'Unknown age'][substr($v, 10)] ?? str_replace('_', '–', substr($v, 10)),
            default => ['MALE' => 'Male', 'FEMALE' => 'Female', 'UNDETERMINED' => 'Unknown', 'PARENT' => 'Parent', 'NOT_A_PARENT' => 'Not a parent'][$v] ?? self::w($v),
        };
        foreach ([['age_range_view', 'ad_group_criterion.age_range.type', 'adGroupCriterion.ageRange.type', 'Age'], ['gender_view', 'ad_group_criterion.gender.type', 'adGroupCriterion.gender.type', 'Gender'],
            ['parental_status_view', 'ad_group_criterion.parental_status.type', 'adGroupCriterion.parentalStatus.type', 'Parental status']] as [$view, $field, $path, $type]) {
            $rows = GoogleAds::sumBy(self::q($c, "SELECT $field, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions FROM $view WHERE ".GoogleAds::during($p)), fn ($r) => data_get($r, $path));
            foreach (collect($rows)->sortKeys() as $k => $m) {
                $out[] = ['label' => $label((string) $k), 'name' => $label((string) $k), 'type' => $type] + $m;
            }
        }

        return $out;
    }

    /** The text, link or image an asset shows, in a line. */
    private static function assetText(array $a): array
    {
        $text = data_get($a, 'textAsset.text') ?? data_get($a, 'calloutAsset.calloutText') ?? data_get($a, 'callAsset.phoneNumber')
            ?? data_get($a, 'leadFormAsset.headline') ?? data_get($a, 'promotionAsset.promotionTarget') ?? data_get($a, 'mobileAppAsset.linkText');
        if ($link = data_get($a, 'sitelinkAsset.linkText')) {
            $text = $link.(($d = trim(data_get($a, 'sitelinkAsset.description1', '').' '.data_get($a, 'sitelinkAsset.description2', ''))) ? " — $d" : '');
        }
        if ($h = data_get($a, 'structuredSnippetAsset.header')) {
            $text = "$h: ".implode(', ', (array) data_get($a, 'structuredSnippetAsset.values', []));
        }

        return ['text' => $text ?: ($a['name'] ?? '') ?: self::w($a['type'] ?? 'Asset'), 'image' => data_get($a, 'imageAsset.fullSize.url'), 'url' => $a['finalUrls'][0] ?? null];
    }

    private const ASSET_FIELDS = 'asset.id, asset.type, asset.name, asset.final_urls, asset.text_asset.text, asset.callout_asset.callout_text, asset.sitelink_asset.link_text, '
        .'asset.sitelink_asset.description1, asset.sitelink_asset.description2, asset.call_asset.phone_number, asset.structured_snippet_asset.header, '
        .'asset.structured_snippet_asset.values, asset.image_asset.full_size.url, asset.lead_form_asset.headline, asset.promotion_asset.promotion_target, asset.mobile_app_asset.link_text';

    /** Assets linked to the account, its campaigns and ad groups (Associations), with the period's metrics of each link. */
    private static function assets(AdConnection $c, Period $p, string $cw, bool $wholeAccount): array
    {
        $out = [];
        $metric = fn (string $view, string $res) => GoogleAds::sumBy(self::q($c, "SELECT $res, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions FROM $view WHERE ".GoogleAds::during($p)),
            fn ($r) => basename((string) data_get($r, lcfirst(str_replace('_', '', ucwords($view, '_'))).'.resourceName')));
        $row = function ($r, string $link, string $id, string $level, array $m, ?string $campaign = null, ?string $campaignId = null) {
            $field = (string) data_get($r, "$link.fieldType", '');
            $t = self::assetText($r['asset'] ?? []);

            return ['id' => $id, 'asset' => $t['text'], 'name' => $t['text'], 'preview' => $t['image'], 'asset_type' => self::w($field), 'chip' => self::CHIPS[$field] ?? 'other',
                'level' => $level, 'campaign' => $campaign ?? '—', 'campaign_id' => $campaignId, 'active' => data_get($r, "$link.status") === 'ENABLED',
                'status' => self::w(data_get($r, "$link.status")), 'detail' => array_filter(['Final URL' => $t['url']]), ...$m];
        };
        if ($wholeAccount) {   // account-level assets, not when looking at one campaign
            $m = $metric('customer_asset', 'customer_asset.resource_name');
            foreach (self::q($c, 'SELECT '.self::ASSET_FIELDS.", customer_asset.field_type, customer_asset.status FROM customer_asset WHERE customer_asset.status != 'REMOVED'") as $r) {
                $tail = data_get($r, 'asset.id').'~'.data_get($r, 'customerAsset.fieldType');
                $out[] = $row($r, 'customerAsset', "u~$tail", 'Account', $m[$tail] ?? GoogleAds::zero());
            }
        }
        $m = $metric('campaign_asset', 'campaign_asset.resource_name');
        foreach (self::q($c, 'SELECT campaign.id, campaign.name, '.self::ASSET_FIELDS.", campaign_asset.field_type, campaign_asset.status FROM campaign_asset WHERE campaign_asset.status != 'REMOVED'$cw") as $r) {
            $tail = $r['campaign']['id'].'~'.data_get($r, 'asset.id').'~'.data_get($r, 'campaignAsset.fieldType');
            $out[] = $row($r, 'campaignAsset', "c~$tail", 'Campaign', $m[$tail] ?? GoogleAds::zero(), $r['campaign']['name'] ?? '', (string) $r['campaign']['id']);
        }
        $m = $metric('ad_group_asset', 'ad_group_asset.resource_name');
        foreach (self::q($c, 'SELECT campaign.id, campaign.name, ad_group.id, ad_group.name, '.self::ASSET_FIELDS.", ad_group_asset.field_type, ad_group_asset.status FROM ad_group_asset WHERE ad_group_asset.status != 'REMOVED'$cw") as $r) {
            $tail = $r['adGroup']['id'].'~'.data_get($r, 'asset.id').'~'.data_get($r, 'adGroupAsset.fieldType');
            $out[] = $row($r, 'adGroupAsset', "g~$tail", 'Ad group: '.($r['adGroup']['name'] ?? ''), $m[$tail] ?? GoogleAds::zero(), $r['campaign']['name'] ?? '', (string) $r['campaign']['id']);
        }

        return [...$out, ...array_map(fn ($x) => array_merge($x, ['id' => 'a~'.$x['id'], 'level' => 'Ad', 'status' => 'Enabled', 'active' => true]), self::assetPerformance($c, $p, $cw))];
    }

    /** Headlines and descriptions inside responsive search ads, with Google's performance label and the period's metrics. */
    private static function assetPerformance(AdConnection $c, Period $p, string $cw): array
    {
        $key = fn ($r) => data_get($r, 'adGroup.id').'~'.data_get($r, 'adGroupAdAssetView.resourceName');
        $m = GoogleAds::sumBy(self::q($c, 'SELECT ad_group.id, ad_group_ad_asset_view.resource_name, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions FROM ad_group_ad_asset_view WHERE '
            .GoogleAds::during($p).$cw), $key);

        return array_map(function ($r) use ($m, $key) {
            $field = (string) data_get($r, 'adGroupAdAssetView.fieldType', '');
            $label = (string) data_get($r, 'adGroupAdAssetView.performanceLabel', '');

            return ['id' => md5($key($r)), 'asset' => (string) data_get($r, 'asset.textAsset.text', ''), 'name' => (string) data_get($r, 'asset.textAsset.text', ''), 'asset_type' => self::w($field),
                'chip' => self::CHIPS[$field] ?? 'other', 'campaign' => $r['campaign']['name'] ?? '', 'campaign_id' => (string) ($r['campaign']['id'] ?? ''), 'ad_group' => $r['adGroup']['name'] ?? '',
                'performance' => ['BEST' => 'Best', 'GOOD' => 'Good', 'LOW' => 'Low', 'LEARNING' => 'Learning', 'PENDING' => 'Pending', 'UNKNOWN' => '—', 'UNSPECIFIED' => '—'][$label] ?? self::w($label),
                'active' => true, ...($m[$key($r)] ?? GoogleAds::zero())];
        }, self::q($c, 'SELECT campaign.id, campaign.name, ad_group.id, ad_group.name, asset.text_asset.text, ad_group_ad_asset_view.resource_name, ad_group_ad_asset_view.field_type, '
            ."ad_group_ad_asset_view.performance_label FROM ad_group_ad_asset_view WHERE ad_group_ad_asset_view.enabled = TRUE AND ad_group_ad_asset_view.field_type IN ('HEADLINE', 'DESCRIPTION')$cw LIMIT 5000"));
    }

    /** Removes one row of these levels (the criterion, list link or asset link; the asset itself stays in the account's library). */
    public static function remove(AdConnection $c, string $level, string $id): void
    {
        $p = explode('~', $id);
        $n = fn (int $i) => (int) ($p[$i] ?? 0);
        $field = fn (int $i) => preg_match('/^[A-Z_]+$/', $p[$i] ?? '') ? $p[$i] : throw new AdsException('Unknown asset.');
        [$service, $resource] = match (true) {
            in_array($level, ['negative_keywords', 'audience_segments', 'audience_exclusions', 'url_inclusions', 'url_exclusions'], true) && $p[0] === 'c' => ['campaignCriteria', self::res($c, 'campaignCriteria', $n(1).'~'.$n(2))],
            in_array($level, ['negative_keywords', 'audience_segments', 'audience_exclusions', 'url_inclusions', 'url_exclusions'], true) && $p[0] === 'g' => ['adGroupCriteria', self::res($c, 'adGroupCriteria', $n(1).'~'.$n(2))],
            $level === 'negative_keywords' && $p[0] === 'l' => ['campaignSharedSets', self::res($c, 'campaignSharedSets', $n(1).'~'.$n(2))],
            in_array($level, ['locations', 'location_exclusions', 'ad_schedule'], true) => ['campaignCriteria', self::res($c, 'campaignCriteria', $n(0).'~'.$n(1))],
            $level === 'assets' && $p[0] === 'u' => ['customerAssets', self::res($c, 'customerAssets', $n(1).'~'.$field(2))],
            $level === 'assets' && $p[0] === 'c' => ['campaignAssets', self::res($c, 'campaignAssets', $n(1).'~'.$n(2).'~'.$field(3))],
            $level === 'assets' && $p[0] === 'g' => ['adGroupAssets', self::res($c, 'adGroupAssets', $n(1).'~'.$n(2).'~'.$field(3))],
            $level === 'assets' && $p[0] === 'a' => throw new AdsException('Headlines and descriptions are part of their ad: edit the ad in Google Ads to change them.'),
            default => throw new AdsException('Google Ads cannot remove this from the CRM.'),
        };
        GoogleAds::post($c, "$service:mutate", ['operations' => [['remove' => $resource]]]);
    }

    /** Negative keywords on a campaign, an ad group, or into a negative keyword list (which applies to every campaign using it). */
    public static function addNegativeKeywords(AdConnection $c, string $scope, string $id, array $keywords, string $match): void
    {
        if ($scope === 'list') {
            GoogleAds::post($c, 'sharedCriteria:mutate', ['operations' => array_map(fn ($k) => ['create' => [
                'sharedSet' => self::res($c, 'sharedSets', (string) (int) $id), 'keyword' => ['text' => $k, 'matchType' => strtoupper($match)],
            ]], $keywords)]);

            return;
        }
        $campaign = $scope === 'campaign';
        GoogleAds::post($c, ($campaign ? 'campaignCriteria' : 'adGroupCriteria').':mutate', ['operations' => array_map(fn ($k) => ['create' => [
            ($campaign ? 'campaign' : 'adGroup') => self::res($c, $campaign ? 'campaigns' : 'adGroups', (string) (int) $id), 'negative' => true,
            'keyword' => ['text' => $k, 'matchType' => strtoupper($match)],
        ]], $keywords)]);
    }

    /** A URL rule on a campaign: an exclusion (never send people there) or an inclusion (Performance Max / AI Max: pages to use). */
    public static function addUrlRule(AdConnection $c, string $scope, string $id, string $operator, string $value, bool $exclude): void
    {
        $campaign = $scope === 'campaign';
        GoogleAds::post($c, ($campaign ? 'campaignCriteria' : 'adGroupCriteria').':mutate', ['operations' => [['create' => [
            ($campaign ? 'campaign' : 'adGroup') => self::res($c, $campaign ? 'campaigns' : 'adGroups', (string) (int) $id), 'negative' => $exclude,
            'webpage' => ['criterionName' => mb_substr($value, 0, 120), 'conditions' => [['operand' => 'URL', 'operator' => $operator === 'equals' ? 'EQUALS' : 'CONTAINS', 'argument' => $value]]],
        ]]]]);
    }

    /** Targets (or excludes) these locations (geo target constant ids) on a campaign. */
    public static function addLocations(AdConnection $c, string $campaignId, array $geoIds, bool $exclude): void
    {
        GoogleAds::post($c, 'campaignCriteria:mutate', ['operations' => array_map(fn ($g) => ['create' => [
            'campaign' => self::res($c, 'campaigns', (string) (int) $campaignId), 'negative' => $exclude, 'location' => ['geoTargetConstant' => 'geoTargetConstants/'.(int) $g],
        ]], $geoIds)]);
    }

    /** Ad schedule: the campaign runs on these days between the hours given (end 24 = midnight). Days outside any schedule get no ads. */
    public static function addSchedule(AdConnection $c, string $campaignId, array $days, int $start, int $end): void
    {
        $end > $start || throw new AdsException('The end time must be after the start time.');
        GoogleAds::post($c, 'campaignCriteria:mutate', ['operations' => array_map(fn ($d) => ['create' => [
            'campaign' => self::res($c, 'campaigns', (string) (int) $campaignId),
            'adSchedule' => ['dayOfWeek' => $d, 'startHour' => $start, 'startMinute' => 'ZERO', 'endHour' => $end, 'endMinute' => 'ZERO'],
        ]], array_values(array_intersect($days, array_keys(self::DAYS))))]);
    }

    /** Adds (or excludes) the account's own audience lists on a campaign or an ad group. */
    public static function addAudiences(AdConnection $c, string $scope, string $id, array $listIds, bool $exclude): void
    {
        $campaign = $scope === 'campaign';
        GoogleAds::post($c, ($campaign ? 'campaignCriteria' : 'adGroupCriteria').':mutate', ['operations' => array_map(fn ($l) => ['create' => [
            ($campaign ? 'campaign' : 'adGroup') => self::res($c, $campaign ? 'campaigns' : 'adGroups', (string) (int) $id), 'negative' => $exclude, 'userList' => ['userList' => self::res($c, 'userLists', (string) (int) $l)],
        ]], $listIds)]);
    }

    /** Creates a callout, sitelink, call or lead form asset and links it to the account or one campaign, in one request. */
    public static function addAsset(AdConnection $c, string $kind, array $d, ?string $campaignId): void
    {
        $asset = self::res($c, 'assets', '-1');
        [$body, $field] = match ($kind) {
            'callout' => [['calloutAsset' => ['calloutText' => $d['text']]], 'CALLOUT'],
            'sitelink' => [['sitelinkAsset' => array_filter(['linkText' => $d['text'], 'description1' => $d['description1'] ?? null, 'description2' => $d['description2'] ?? null]), 'finalUrls' => [$d['url']]], 'SITELINK'],
            'call' => [['callAsset' => ['countryCode' => strtoupper($d['country']), 'phoneNumber' => $d['phone']]], 'CALL'],
            'lead_form' => [['name' => 'Lead form '.now()->format('YmdHis'), 'leadFormAsset' => array_filter([   // submissions go straight to the CRM (this account's webhook)
                'businessName' => $d['lf_business'], 'headline' => $d['lf_headline'], 'description' => $d['lf_description'], 'privacyPolicyUrl' => $d['lf_privacy'],
                'callToActionType' => $d['lf_cta'], 'callToActionDescription' => ($d['lf_cta_text'] ?? '') ?: null,
                'fields' => array_map(fn ($q) => ['inputType' => $q], array_values(array_unique(['FULL_NAME', 'EMAIL', 'PHONE_NUMBER', ...($d['lf_questions'] ?? [])]))),
                'deliveryMethods' => [['webhook' => ['advertiserWebhookUrl' => url('/api/webhooks/ad-manager/google/'.$c->webhook_token), 'googleSecret' => $c->webhook_token, 'payloadSchemaVersion' => 3]]],
            ])], 'LEAD_FORM'],
            default => throw new AdsException('Unknown asset type.'),
        };
        GoogleAds::post($c, 'googleAds:mutate', ['mutateOperations' => [
            ['assetOperation' => ['create' => ['resourceName' => $asset] + $body]],
            $campaignId ? ['campaignAssetOperation' => ['create' => ['campaign' => self::res($c, 'campaigns', (string) (int) $campaignId), 'asset' => $asset, 'fieldType' => $field]]]
                : ['customerAssetOperation' => ['create' => ['asset' => $asset, 'fieldType' => $field]]],
        ]]);
    }

    /** Places matching a name ("Kochi", "Ontario"), for the location picker. @return array<int, array{id:string, name:string, type:string}> */
    public static function geoSuggest(AdConnection $c, string $q): array
    {
        $j = AdConnection::http($c->token())->post(GoogleAds::api('/geoTargetConstants:suggest'), ['locale' => 'en', 'locationNames' => ['names' => [$q]]])->throw()->json('geoTargetConstantSuggestions', []);

        return array_values(array_filter(array_map(fn ($s) => ($id = data_get($s, 'geoTargetConstant.id')) ? [
            'id' => (string) $id, 'name' => (string) (data_get($s, 'geoTargetConstant.canonicalName') ?: data_get($s, 'geoTargetConstant.name')), 'type' => (string) data_get($s, 'geoTargetConstant.targetType', ''),
        ] : null, array_slice($j, 0, 15))));
    }
}
