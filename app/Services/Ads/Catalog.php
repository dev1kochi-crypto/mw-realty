<?php

namespace App\Services\Ads;

/**
 * What each platform's account dashboard shows: its sections, the columns of each table and the changes the CRM can make there.
 * This is display configuration only; every platform call lives in its own service (GoogleAds, Meta, MicrosoftAds), which fills rows
 * with the keys named here. One set of views renders all three platforms from this.
 */
final class Catalog
{
    /** Non-metric columns: key => [label, format]. Metric columns come from Metrics::LABELS. */
    public const COLUMNS = [
        'name' => ['Name', 'text'], 'campaign' => ['Campaign', 'text'], 'ad_group' => ['Ad group', 'text'], 'ad_set' => ['Ad set', 'text'],
        'type' => ['Type', 'text'], 'objective' => ['Objective', 'text'], 'status' => ['Status', 'status'], 'budget' => ['Budget', 'budget'],
        'bid' => ['Bid strategy / bid', 'text'], 'match_type' => ['Match type', 'text'], 'keyword' => ['Keyword', 'text'], 'audience' => ['Audience', 'text'],
        'schedule' => ['Schedule', 'text'], 'placements' => ['Placements', 'text'], 'preview' => ['Creative', 'preview'], 'size' => ['Size', 'text'],
        'description' => ['Description', 'text'], 'label' => ['', 'text'], 'date' => ['Date', 'text'], 'value' => ['Conv. value', 'money'],
        'networks' => ['Networks', 'text'], 'locations' => ['Locations', 'text'], 'languages' => ['Languages', 'text'], 'delivery' => ['Budget delivery', 'text'],
        'buying_type' => ['Buying type', 'text'], 'special_categories' => ['Special ad categories', 'text'], 'budget_type' => ['Budget type', 'text'],
        'time_zone' => ['Time zone', 'text'], 'budget_text' => ['Budget', 'text'], 'used_by' => ['Used by', 'text'], 'source' => ['Source', 'text'],
        'rec_type' => ['Recommendation', 'text'], 'detail_text' => ['Details', 'text'], 'est_impressions' => ['Est. more impressions', 'num'], 'est_clicks' => ['Est. more clicks', 'num'],
        'est_conversions' => ['Est. more conversions', 'num'], 'est_cost' => ['Est. extra cost', 'money'],
        'domain' => ['Display URL domain', 'text'], 'impression_share' => ['Impression share', 'pct'], 'overlap_rate' => ['Overlap rate', 'pct'], 'above_rate' => ['Position above rate', 'pct'],
        'top_rate' => ['Top of page rate', 'pct'], 'abs_top_rate' => ['Absolute top of page rate', 'pct'], 'outranking_share' => ['Outranking share', 'pct'],
        'changed_at' => ['Date and time', 'text'], 'changed_by' => ['Changed by', 'text'], 'item' => ['Item changed', 'text'], 'attribute' => ['Attribute', 'text'],
        'how' => ['Change', 'text'], 'old_value' => ['Old value', 'text'], 'new_value' => ['New value', 'text'], 'tool' => ['Tool', 'text'],
        'base_campaign' => ['Original campaign', 'text'], 'experiment_campaign' => ['Experiment campaign', 'text'], 'split' => ['Traffic split', 'text'], 'exp_type' => ['Type', 'text'],
        'coverage' => ['Website coverage', 'pct'],
        'level' => ['Level', 'text'], 'rule' => ['URL rule', 'text'], 'location' => ['Location', 'text'], 'bid_adj' => ['Bid adj.', 'text'],
        'schedule_day' => ['Day & time', 'text'], 'segment' => ['Audience segment', 'text'], 'asset' => ['Asset', 'text'], 'asset_type' => ['Asset type', 'text'],
        'performance' => ['Performance', 'text'], 'delivery' => ['Delivery', 'delivery'], 'ends' => ['Ends', 'text'],
        'actions' => ['Actions', 'actions'], 'attribution' => ['Attribution setting', 'text'], 'starts' => ['Starts', 'text'], 'optimization' => ['Optimisation goal', 'text'],
    ];

    /** Meta Ads Manager column presets per level ("Columns: Performance"). The first is the default. */
    public const META_PRESETS = [
        'campaigns' => [
            'performance' => ['Performance', ['name', 'delivery', 'actions', 'attribution', 'results', 'cost_per_result', 'budget', 'cost', 'impressions', 'reach', 'ends', 'bid']],
            'clicks' => ['Performance and clicks', ['name', 'delivery', 'actions', 'results', 'reach', 'frequency', 'cost_per_result', 'budget', 'cost', 'impressions', 'cpm', 'link_clicks', 'cpc', 'ctr', 'clicks']],
            'setup' => ['Setup', ['name', 'delivery', 'actions', 'objective', 'buying_type', 'budget_type', 'budget', 'bid', 'attribution', 'starts', 'ends']],
            'delivery' => ['Delivery', ['name', 'delivery', 'actions', 'budget', 'reach', 'frequency', 'impressions', 'cpm', 'cost', 'ends']],
            'engagement' => ['Engagement', ['name', 'delivery', 'actions', 'link_clicks', 'clicks', 'ctr', 'cpc', 'leads', 'cost_per_conv', 'cost']],
        ],
        'ad_sets' => [
            'performance' => ['Performance', ['name', 'delivery', 'actions', 'campaign', 'attribution', 'results', 'cost_per_result', 'budget', 'cost', 'impressions', 'reach', 'ends', 'bid']],
            'clicks' => ['Performance and clicks', ['name', 'delivery', 'actions', 'results', 'reach', 'frequency', 'cost_per_result', 'budget', 'cost', 'impressions', 'cpm', 'link_clicks', 'cpc', 'ctr', 'clicks']],
            'setup' => ['Setup', ['name', 'delivery', 'actions', 'campaign', 'optimization', 'budget_type', 'budget', 'bid', 'attribution', 'audience', 'placements', 'starts', 'ends']],
            'delivery' => ['Delivery', ['name', 'delivery', 'actions', 'audience', 'placements', 'budget', 'reach', 'frequency', 'impressions', 'cpm', 'schedule']],
            'engagement' => ['Engagement', ['name', 'delivery', 'actions', 'link_clicks', 'clicks', 'ctr', 'cpc', 'leads', 'cost_per_conv', 'cost']],
        ],
        'ads' => [
            'performance' => ['Performance', ['preview', 'name', 'delivery', 'actions', 'ad_set', 'attribution', 'results', 'cost_per_result', 'cost', 'impressions', 'reach']],
            'clicks' => ['Performance and clicks', ['preview', 'name', 'delivery', 'actions', 'results', 'reach', 'frequency', 'cost_per_result', 'cost', 'impressions', 'cpm', 'link_clicks', 'cpc', 'ctr', 'clicks']],
            'setup' => ['Setup', ['preview', 'name', 'delivery', 'actions', 'campaign', 'ad_set', 'objective', 'attribution']],
            'delivery' => ['Delivery', ['preview', 'name', 'delivery', 'actions', 'campaign', 'ad_set', 'reach', 'frequency', 'impressions', 'cpm', 'cost']],
            'engagement' => ['Engagement', ['preview', 'name', 'delivery', 'actions', 'link_clicks', 'clicks', 'ctr', 'cpc', 'leads', 'cost_per_conv', 'cost']],
        ],
    ];

    /** Meta: every column "Customise columns" offers per level, in Ads Manager's order. Name and Delivery always show. */
    public const META_COLUMNS = [
        'campaigns' => ['actions', 'attribution', 'objective', 'buying_type', 'results', 'cost_per_result', 'budget_type', 'budget', 'cost', 'impressions', 'reach', 'frequency',
            'cpm', 'link_clicks', 'clicks', 'ctr', 'cpc', 'leads', 'cost_per_conv', 'bid', 'starts', 'ends'],
        'ad_sets' => ['actions', 'campaign', 'attribution', 'optimization', 'results', 'cost_per_result', 'budget_type', 'budget', 'cost', 'impressions', 'reach', 'frequency',
            'cpm', 'link_clicks', 'clicks', 'ctr', 'cpc', 'leads', 'cost_per_conv', 'bid', 'audience', 'placements', 'schedule', 'starts', 'ends'],
        'ads' => ['preview', 'actions', 'campaign', 'ad_set', 'objective', 'attribution', 'results', 'cost_per_result', 'cost', 'impressions', 'reach', 'frequency',
            'cpm', 'link_clicks', 'clicks', 'ctr', 'cpc', 'leads', 'cost_per_conv'],
    ];

    /** Meta: the table's Breakdown menu, group => [key => label]. */
    public const META_ROW_BREAKDOWNS = [
        'By time' => ['day' => 'Day', 'week' => 'Week', 'month' => 'Month'],
        'By delivery' => ['age' => 'Age', 'gender' => 'Gender', 'age_gender' => 'Age and gender', 'country' => 'Country', 'region' => 'Region',
            'platform' => 'Platform', 'placement' => 'Placement', 'device' => 'Impression device'],
    ];

    /** Bulk changes (tick rows, then Edit): action => label. Which ones each platform and level offers is in BULK. */
    public const BULK_ACTIONS = [
        'enable' => 'Enable', 'pause' => 'Pause', 'remove' => 'Remove', 'budget' => 'Change budgets', 'locations' => 'Change locations',
        'languages' => 'Change languages', 'bid_strategy' => 'Change bid strategy', 'tracking' => 'Change tracking template', 'duplicate' => 'Duplicate',
    ];

    /** provider => level => bulk actions its API supports. */
    public const BULK = [
        'google' => [
            'campaigns' => ['enable', 'pause', 'remove', 'budget', 'locations', 'languages', 'bid_strategy', 'tracking'],
            'ad_groups' => ['enable', 'pause', 'remove'], 'ads' => ['enable', 'pause', 'remove'], 'keywords' => ['enable', 'pause', 'remove'],
            'negative_keywords' => ['remove'], 'url_inclusions' => ['remove'], 'url_exclusions' => ['remove'], 'locations' => ['remove'], 'location_exclusions' => ['remove'],
            'ad_schedule' => ['remove'], 'audience_segments' => ['remove'], 'audience_exclusions' => ['remove'], 'assets' => ['remove'],
        ],
        'meta' => [
            'campaigns' => ['enable', 'pause', 'duplicate', 'remove', 'budget'], 'ad_sets' => ['enable', 'pause', 'duplicate', 'remove', 'budget'], 'ads' => ['enable', 'pause', 'duplicate', 'remove'],
        ],
        'microsoft' => [
            'campaigns' => ['enable', 'pause', 'remove', 'budget', 'tracking'],
            'ad_groups' => ['enable', 'pause', 'remove'], 'ads' => ['enable', 'pause', 'remove'], 'keywords' => ['enable', 'pause', 'remove'],
        ],
    ];

    /** Google bid strategies a campaign can be switched to in bulk: key => [label, API field]. */
    public const BID_STRATEGIES = [
        'maximize_clicks' => ['Maximise clicks', 'target_spend'], 'maximize_conversions' => ['Maximise conversions', 'maximize_conversions'],
        'manual_cpc' => ['Manual CPC', 'manual_cpc'],
    ];

    /** Google language criteria offered in bulk: language constant id => name. */
    public const LANGUAGES = [1000 => 'English', 1019 => 'Arabic', 1023 => 'Hindi', 1002 => 'French', 1001 => 'German', 1003 => 'Spanish'];

    /** Campaigns > Settings: the columns of each platform's campaign settings table ('budget_text' is the budget as text). */
    public const CAMPAIGN_SETTINGS = [
        'google' => ['name', 'status', 'type', 'bid', 'budget_text', 'delivery', 'networks', 'locations', 'languages'],
        'meta' => ['name', 'status', 'objective', 'buying_type', 'bid', 'budget_text', 'schedule', 'special_categories'],
        'microsoft' => ['name', 'status', 'type', 'bid', 'budget_type', 'budget_text', 'time_zone', 'languages'],
    ];

    /**
     * provider => section key => spec.
     *  rows: the service method level ('campaigns' uses campaigns(), others rows($level)); filter: can be narrowed to one campaign;
     *  columns: table columns in order; actions: status|budget|rename|delete|create|add (add = add child rows such as keywords).
     */
    public const SECTIONS = [
        'google' => [
            'overview' => ['label' => 'Overview', 'icon' => 'home'],
            'insights' => ['label' => 'Insights', 'icon' => 'trend'],
            'campaigns' => ['label' => 'Campaigns', 'icon' => 'chart', 'columns' => ['name', 'type', 'status', 'budget', 'impressions', 'clicks', 'ctr', 'cpc', 'cost', 'conversions', 'conv_rate'], 'actions' => ['status', 'budget', 'rename', 'delete', 'create']],
            'ad_groups' => ['label' => 'Ad groups', 'icon' => 'list', 'filter' => true, 'columns' => ['name', 'campaign', 'status', 'bid', 'impressions', 'clicks', 'ctr', 'cost', 'conversions'], 'actions' => ['status', 'create']],
            'ads' => ['label' => 'Ads', 'icon' => 'layers', 'filter' => true, 'columns' => ['name', 'type', 'campaign', 'ad_group', 'status', 'impressions', 'clicks', 'ctr', 'cost', 'conversions'], 'actions' => ['status', 'edit']],
            'assets' => ['label' => 'Assets', 'icon' => 'card', 'views' => [
                'assets' => ['label' => 'Associations', 'columns' => ['preview', 'asset', 'asset_type', 'level', 'campaign', 'status', 'impressions', 'clicks', 'ctr', 'cost', 'conversions'], 'actions' => ['add'], 'chips' => true],
                'asset_performance' => ['label' => 'Performance', 'columns' => ['asset', 'asset_type', 'campaign', 'ad_group', 'performance', 'impressions', 'clicks', 'ctr', 'cost', 'conversions'], 'chips' => true,
                    'note' => 'Headlines and descriptions of responsive search ads, rated by Google: Best, Good, Low, Learning.'],
            ]],
            'keywords' => ['label' => 'Keywords', 'icon' => 'search', 'filter' => true, 'views' => [
                'keywords' => ['label' => 'Keywords', 'columns' => ['keyword', 'match_type', 'campaign', 'ad_group', 'status', 'impressions', 'clicks', 'ctr', 'cpc', 'cost', 'conversions', 'quality_score'], 'actions' => ['status', 'add']],
                'negative_keywords' => ['label' => 'Negative keywords', 'columns' => ['keyword', 'match_type', 'level', 'campaign', 'ad_group'], 'actions' => ['add']],
                'url_inclusions' => ['label' => 'URL inclusions', 'columns' => ['rule', 'campaign'],   // read only, as in Google Ads
                    'note' => 'URL inclusions tell Performance Max and AI Max campaigns which pages of your site to send people to.'],
                'url_exclusions' => ['label' => 'URL exclusions', 'columns' => ['rule', 'level', 'campaign', 'ad_group'], 'actions' => ['add'],
                    'note' => 'URL exclusions can prevent your ad from showing to people who search for or browse the content specified.'],
            ]],
            'audiences' => ['label' => 'Audiences', 'icon' => 'users', 'views' => [
                'audience_segments' => ['label' => 'Audience segments', 'columns' => ['segment', 'type', 'level', 'campaign', 'ad_group', 'bid_adj', 'impressions', 'clicks', 'ctr', 'cost', 'conversions'], 'actions' => ['add']],
                'audience_exclusions' => ['label' => 'Exclusions', 'columns' => ['segment', 'type', 'level', 'campaign', 'ad_group'], 'actions' => ['add']],
                'demographics' => ['label' => 'Demographics', 'columns' => ['label', 'type', 'impressions', 'clicks', 'ctr', 'cost', 'conversions', 'conv_rate']],
                'audiences' => ['label' => 'Your data segments', 'columns' => ['name', 'type', 'status', 'size', 'description']],
            ]],
            'locations' => ['label' => 'Locations', 'icon' => 'pin', 'views' => [
                'locations' => ['label' => 'Locations', 'columns' => ['location', 'type', 'campaign', 'bid_adj', 'impressions', 'clicks', 'ctr', 'cpc', 'cost', 'conversions'], 'actions' => ['add']],
                'location_exclusions' => ['label' => 'Location exclusions', 'columns' => ['location', 'type', 'campaign'], 'actions' => ['add']],
                'locations_of_interest' => ['label' => 'Locations of interest', 'columns' => ['label', 'impressions', 'clicks', 'ctr', 'cpc', 'cost', 'conversions'],
                    'note' => 'Countries people were interested in when your ads reached them (for example, searching for a service in a city there).'],
            ]],
            'ad_schedule' => ['label' => 'Ad schedule', 'icon' => 'clock', 'columns' => ['schedule_day', 'campaign', 'bid_adj', 'clicks', 'impressions', 'ctr', 'cpc', 'cost', 'conversions'], 'actions' => ['add']],
            'assets' => ['label' => 'Assets', 'icon' => 'card', 'filter' => true, 'columns' => ['asset', 'asset_type', 'used_by', 'source', 'impressions', 'clicks', 'ctr', 'cost', 'conversions'],
                'note' => 'Asset performance is updated once a day, and only assets that had at least one impression are listed. Edit assets in Microsoft Advertising.'],
            'insights' => ['label' => 'Insights', 'icon' => 'trend', 'nav' => false],
            'recommendations' => ['label' => 'Recommendations', 'icon' => 'sparkle', 'columns' => ['rec_type', 'campaign', 'ad_group', 'detail_text', 'est_impressions', 'est_clicks', 'est_conversions', 'est_cost'],
                'note' => 'Estimated increases are Microsoft Advertising\'s own estimates. Apply or dismiss recommendations in Microsoft Advertising (Optimize > Recommendations); its optimization score is shown there only.'],
            'experiments' => ['label' => 'Experiments', 'icon' => 'flask', 'columns' => ['name', 'status', 'base_campaign', 'experiment_campaign', 'split', 'exp_type', 'starts', 'ends'],
                'note' => 'Active experiments of this account. Create, end or apply experiments in Microsoft Advertising.'],
            'competition' => ['label' => 'Competition', 'icon' => 'users', 'columns' => ['domain', 'impression_share', 'overlap_rate', 'above_rate', 'top_rate', 'abs_top_rate', 'outranking_share'],
                'note' => 'Auction insights: the other advertisers in the same auctions as you. Microsoft keeps 180 days; new campaigns or ones with few impressions have none.'],
            'dynamic_ad_targets' => ['label' => 'Dynamic ad targets', 'icon' => 'target', 'filter' => true, 'columns' => ['name', 'campaign', 'ad_group', 'status', 'coverage', 'impressions', 'clicks', 'ctr', 'cost', 'conversions'],
                'note' => 'Dynamic search ad targets that had impressions in the period. Website coverage is the share of your site\'s pages each target can show for.'],
            'change_history' => ['label' => 'Change history', 'icon' => 'clock', 'columns' => ['changed_at', 'changed_by', 'campaign', 'ad_group', 'item', 'attribute', 'how', 'old_value', 'new_value', 'tool'],
                'note' => 'Changes take about an hour to show here.'],
            'reports' => ['label' => 'Insights & reports', 'icon' => 'trend'],
            'settings' => ['label' => 'Settings', 'icon' => 'sliders'],
        ],
        'meta' => [   // Meta Ads Manager: Account overview, then Campaigns > Ad sets > Ads as tabs of one Campaigns area
            'overview' => ['label' => 'Account overview', 'icon' => 'home'],
            'campaigns' => ['label' => 'Campaigns', 'icon' => 'chart', 'manager' => true, 'columns' => ['name', 'delivery', 'bid', 'budget', 'results', 'reach', 'impressions', 'cost_per_result', 'cost', 'ends'], 'actions' => ['status', 'budget', 'rename', 'delete', 'create']],
            'ad_sets' => ['label' => 'Ad sets', 'icon' => 'list', 'manager' => true, 'nav' => false, 'filter' => true, 'columns' => ['name', 'delivery', 'campaign', 'bid', 'budget', 'results', 'reach', 'impressions', 'cost_per_result', 'cost', 'ends'], 'actions' => ['status', 'budget']],
            'ads' => ['label' => 'Ads', 'icon' => 'layers', 'manager' => true, 'nav' => false, 'filter' => true, 'columns' => ['preview', 'name', 'delivery', 'ad_set', 'results', 'reach', 'impressions', 'cost_per_result', 'cost'], 'actions' => ['status', 'edit']],
            'reports' => ['label' => 'Ads Reporting', 'icon' => 'trend'],
            'audiences' => ['label' => 'Audiences', 'icon' => 'users', 'columns' => ['name', 'type', 'status', 'size', 'description']],
            'settings' => ['label' => 'Advertising settings', 'icon' => 'sliders'],
        ],
        'microsoft' => [
            'overview' => ['label' => 'Overview', 'icon' => 'home'],
            'campaigns' => ['label' => 'Campaigns', 'icon' => 'chart', 'columns' => ['name', 'type', 'status', 'budget', 'impressions', 'clicks', 'ctr', 'cpc', 'cost', 'conversions', 'conv_rate'], 'actions' => ['status', 'budget', 'rename', 'delete', 'create']],
            'ad_groups' => ['label' => 'Ad groups', 'icon' => 'list', 'filter' => true, 'columns' => ['name', 'campaign', 'status', 'impressions', 'clicks', 'ctr', 'cost', 'conversions'], 'actions' => ['status', 'create'],
                'note' => 'Microsoft reports list ad groups that had impressions in the period.'],
            'ads' => ['label' => 'Ads', 'icon' => 'layers', 'filter' => true, 'columns' => ['name', 'type', 'campaign', 'ad_group', 'status', 'impressions', 'clicks', 'ctr', 'cost', 'conversions'], 'actions' => ['status', 'edit'],
                'note' => 'Microsoft reports list ads that had impressions in the period.'],
            'keywords' => ['label' => 'Keywords', 'icon' => 'search', 'filter' => true, 'columns' => ['keyword', 'match_type', 'campaign', 'ad_group', 'status', 'impressions', 'clicks', 'ctr', 'cpc', 'cost', 'conversions', 'quality_score'], 'actions' => ['status', 'add'],
                'note' => 'Microsoft reports list keywords that had impressions in the period.'],
            'reports' => ['label' => 'Insights & reports', 'icon' => 'trend'],
            'settings' => ['label' => 'Settings', 'icon' => 'sliders'],
        ],
    ];

    /**
     * Insights & reports: provider => report key => [label, kind]. kind: daily (the account by day, with the previous period), section (a
     * section's table), breakdown (the service's breakdown($key)).
     */
    public const REPORTS = [
        'google' => [
            'daily' => ['Account performance by day', 'daily'], 'campaigns' => ['Campaign performance', 'section'], 'ad_groups' => ['Ad group performance', 'section'],
            'ads' => ['Ad performance', 'section'], 'keywords' => ['Keyword performance', 'section'], 'search_terms' => ['Search terms', 'breakdown'],
            'device' => ['Devices', 'breakdown'], 'network' => ['Networks', 'breakdown'], 'geo' => ['Countries', 'breakdown'],
            'conversions' => ['Conversions by action', 'breakdown'], 'day_of_week' => ['Day of the week', 'breakdown'], 'landing_pages' => ['Landing pages', 'breakdown'],
        ],
        'meta' => [
            'daily' => ['Account performance by day', 'daily'], 'campaigns' => ['Campaign performance', 'section'], 'ad_sets' => ['Ad set performance', 'section'],
            'ads' => ['Ad performance', 'section'], 'leads' => ['Lead generation', 'breakdown'], 'age_gender' => ['Age and gender', 'breakdown'],
            'age' => ['Age', 'breakdown'], 'gender' => ['Gender', 'breakdown'], 'geo' => ['Countries', 'breakdown'], 'region' => ['Regions', 'breakdown'],
            'placement' => ['Placements', 'breakdown'], 'device' => ['Devices', 'breakdown'],
        ],
        'microsoft' => [
            'daily' => ['Account performance by day', 'daily'], 'campaigns' => ['Campaign performance', 'section'], 'ad_groups' => ['Ad group performance', 'section'],
            'ads' => ['Ad performance', 'section'], 'keywords' => ['Keyword performance', 'section'], 'search_terms' => ['Search terms', 'breakdown'],
            'device' => ['Devices', 'breakdown'], 'network' => ['Networks', 'breakdown'], 'geo' => ['Countries', 'breakdown'], 'day_of_week' => ['Day of the week', 'breakdown'],
            'assets' => ['Asset performance', 'section'], 'age_gender' => ['Demographics (age and gender)', 'breakdown'], 'hour_of_day' => ['Hour of the day', 'breakdown'],
            'region' => ['States and regions', 'breakdown'], 'city' => ['Cities', 'breakdown'], 'audiences' => ['Audiences', 'breakdown'], 'landing_pages' => ['Landing pages', 'breakdown'],
        ],
    ];

    /**
     * Google Ads' grouped menu (left of the account dashboard): [label, section, query] items, or [group label, [items]] groups.
     * Platforms without one keep the tab row.
     */
    public const NAV = [
        'google' => [
            ['Overview', 'overview'],
            ['Insights and reports', [
                ['Insights', 'insights'], ['Search terms', 'reports', ['report' => 'search_terms']], ['When and where ads showed', 'reports', ['report' => 'day_of_week']],
                ['Channel performance', 'reports', ['report' => 'network']], ['Landing pages', 'reports', ['report' => 'landing_pages']], ['Report editor', 'reports'],
            ]],
            ['Campaigns', [['Campaigns', 'campaigns'], ['Ad groups', 'ad_groups'], ['Ads', 'ads']]],
            ['Assets', [['Assets', 'assets']]],
            ['Audiences, keywords and content', [['Keywords', 'keywords'], ['Audiences', 'audiences'], ['Locations', 'locations'], ['Ad schedule', 'ad_schedule']]],
            ['Settings', 'settings'],
        ],
        'microsoft' => [   // Microsoft Advertising's menu: Campaigns, Optimize, Target, then reports and settings
            ['Overview', 'overview'],
            ['Campaigns', [['Campaigns', 'campaigns'], ['Ad groups', 'ad_groups'], ['Ads', 'ads'], ['Assets', 'assets'], ['Keywords', 'keywords']]],
            ['Optimize', [['Recommendations', 'recommendations'], ['Insights', 'insights'], ['Search insights', 'reports', ['report' => 'search_terms']], ['Experiments', 'experiments'],
                ['Competition', 'competition'], ['Landing pages', 'reports', ['report' => 'landing_pages']]]],
            ['Target', [['Locations', 'reports', ['report' => 'geo']], ['Audiences', 'reports', ['report' => 'audiences']], ['Demographics', 'reports', ['report' => 'age_gender']],
                ['Ad schedule', 'reports', ['report' => 'day_of_week']], ['Devices', 'reports', ['report' => 'device']], ['Dynamic ad targets', 'dynamic_ad_targets']]],
            ['Reports', [['Report editor', 'reports'], ['Hour of the day', 'reports', ['report' => 'hour_of_day']], ['States and regions', 'reports', ['report' => 'region']], ['Cities', 'reports', ['report' => 'city']]]],
            ['Manage', [['Change history', 'change_history'], ['Settings', 'settings']]],
        ],
    ];

    /** Columns of each breakdown report (after the label column). */
    public const BREAKDOWN_COLUMNS = [
        'search' => ['impressions', 'clicks', 'ctr', 'cpc', 'cost', 'conversions', 'conv_rate', 'cost_per_conv'],
        'meta' => ['impressions', 'reach', 'clicks', 'link_clicks', 'ctr', 'cpc', 'cost', 'leads', 'cost_per_conv'],
        'conversions' => ['conversions', 'value'],
    ];

    /** Overview: KPI tiles in order. */
    public const KPIS = [
        'google' => ['impressions', 'clicks', 'ctr', 'cost', 'cpc', 'cpm', 'conversions', 'conv_rate', 'cost_per_conv'],
        'meta' => ['cost', 'impressions', 'reach', 'frequency', 'link_clicks', 'ctr', 'cpc', 'cpm', 'leads', 'results', 'cost_per_result'],
        'microsoft' => ['impressions', 'clicks', 'ctr', 'cost', 'cpc', 'cpm', 'conversions', 'conv_rate', 'cost_per_conv'],
    ];

    /** Overview: metrics the trend chart can switch between. */
    public const CHART = [
        'google' => ['impressions', 'clicks', 'cost', 'conversions'],
        'meta' => ['cost', 'impressions', 'link_clicks', 'leads', 'results'],
        'microsoft' => ['impressions', 'clicks', 'cost', 'conversions'],
    ];

    /** Overview: breakdown shown under the chart. */
    public const OVERVIEW_BREAKDOWNS = ['google' => ['device', 'network'], 'meta' => ['placement', 'device'], 'microsoft' => ['device', 'network', 'geo']];

    public static function sections(string $provider): array
    {
        return self::SECTIONS[$provider];
    }

    /**
     * The table a section shows: its own, or one of its sub-views (Keywords > Negative keywords...). The view key doubles as the level the
     * services read and change ('negative_keywords'...); a section without views is its own level.
     *
     * @return array{0:string, 1:array} [level, spec with label/columns/actions/note/chips/filter]
     */
    public static function view(string $provider, string $section, ?string $view): array
    {
        $s = self::SECTIONS[$provider][$section] ?? [];
        if (empty($s['views'])) {
            return [$section, $s];
        }
        $key = isset($s['views'][$view]) ? $view : array_key_first($s['views']);

        return [$key, $s['views'][$key] + ['filter' => $s['filter'] ?? false]];
    }

    /** The spec of a level, whether it is a section ('campaigns') or a sub-view ('negative_keywords'). [] when the platform has no such level. */
    public static function level(string $provider, string $level): array
    {
        foreach (self::SECTIONS[$provider] as $key => $s) {
            if (isset($s['views'][$level])) {
                return $s['views'][$level] + ['filter' => $s['filter'] ?? false];
            }
            if ($key === $level && empty($s['views'])) {
                return $s;
            }
        }

        return [];
    }

    /** Meta Ads Manager's own names for columns. */
    private const META_LABELS = [
        'cost' => 'Amount spent', 'cost_per_result' => 'Cost per result', 'clicks' => 'Clicks (all)', 'ctr' => 'CTR (all)', 'cpc' => 'CPC (all)',
        'cpm' => 'CPM (cost per 1,000 impressions)', 'bid' => 'Bid strategy', 'cost_per_conv' => 'Cost per lead', 'name' => 'Name', 'ad_set' => 'Ad set name',
        'budget_type' => 'Budget type', 'objective' => 'Objective', 'buying_type' => 'Buying type',
    ];

    public static function column(string $key, ?string $provider = null): array
    {
        $col = self::COLUMNS[$key] ?? Metrics::LABELS[$key] ?? [ucfirst(str_replace('_', ' ', $key)), 'text'];
        $provider === 'meta' && isset(self::META_LABELS[$key]) && $col[0] = self::META_LABELS[$key];

        return $col;
    }

    public static function breakdownColumns(string $provider, string $report): array
    {
        return $report === 'conversions' ? self::BREAKDOWN_COLUMNS['conversions'] : self::BREAKDOWN_COLUMNS[$provider === 'meta' ? 'meta' : 'search'];
    }
}
