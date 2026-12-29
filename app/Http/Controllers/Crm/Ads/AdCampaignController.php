<?php

namespace App\Http\Controllers\Crm\Ads;

use App\Http\Controllers\Crm\Ads\Concerns\AdsResponses;
use App\Http\Controllers\Crm\Concerns\ScopesPortalOwner;
use App\Models\AdConnection;
use App\Services\Ads\AdLeads;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/**
 * @group CRM Ads
 *
 * Ads > New campaign on a connected ad account (Google's builder, Meta's Campaign > Ad set > Ad flow, the
 * quick form for Microsoft), drafts, plus the lead-form webhooks. Everything else about campaigns is on the account dashboard (AdAccountController). */
class AdCampaignController extends Controller
{
    use AdsResponses, ScopesPortalOwner;

    /** Countries offered for targeting: ISO code => [name, Google Ads geo target id (2000 + ISO numeric)]. Meta uses the ISO code. */
    public const COUNTRIES = [
        'AE' => ['United Arab Emirates', 2784], 'SA' => ['Saudi Arabia', 2682], 'QA' => ['Qatar', 2634], 'OM' => ['Oman', 2512], 'KW' => ['Kuwait', 2414], 'BH' => ['Bahrain', 2048],
        'IN' => ['India', 2356], 'US' => ['United States', 2840], 'GB' => ['United Kingdom', 2826], 'CA' => ['Canada', 2124], 'AU' => ['Australia', 2036],
        'SG' => ['Singapore', 2702], 'DE' => ['Germany', 2276], 'FR' => ['France', 2250], 'EG' => ['Egypt', 2818], 'ZA' => ['South Africa', 2710],
    ];

    /** Google lead form calls to action (API value => button text). */
    public const LEAD_FORM_CTAS = [
        'LEARN_MORE' => 'Learn more', 'GET_QUOTE' => 'Get quote', 'CONTACT_US' => 'Contact us', 'SIGN_UP' => 'Sign up', 'BOOK_NOW' => 'Book now', 'REQUEST_DEMO' => 'Request demo',
        'GET_INFO' => 'Get info', 'GET_OFFER' => 'Get offer', 'APPLY_NOW' => 'Apply now', 'REGISTER' => 'Register', 'SUBSCRIBE' => 'Subscribe', 'GET_STARTED' => 'Get started',
    ];

    /** Extra questions for a Facebook lead form (name, email and phone are always asked). */
    public const QUESTIONS = ['COMPANY_NAME' => 'Company name', 'JOB_TITLE' => 'Job title', 'CITY' => 'City', 'COUNTRY' => 'Country'];

    /** Connected accounts that can run campaigns, keyed by connection id. */
    private function ready()
    {
        return AdConnection::usable()->orderBy('provider')->orderBy('name')->get()->keyBy('id');
    }

    public function create(Request $r)
    {
        $ready = $this->ready();
        $draft = $r->query('draft') ? \App\Models\AdCampaignDraft::find((int) $r->query('draft')) : null;   // only this owner's drafts
        if ($draft && ! $ready->has($draft->ad_connection_id)) {
            return $this->fail('The ad account of this draft needs to be connected again: open Ads › Ad accounts and click Reconnect, then open the draft.');
        }
        if ($ready->isEmpty()) {
            return $this->fail('Connect an ad account first.', 404);
        }
        abort_if($r->query('draft') && ! $draft, 404);

        $account = $ready->has((int) $r->query('account')) ? (int) $r->query('account') : $ready->keys()->first();
        if ($draft) {   // continue a draft: its fields fill the form
            $account = $draft->ad_connection_id;
        }
        $now = now(\App\Services\Ads\Period::TIMEZONE);   // default dates of the builders: the time zone start/end times are read in
        $base = ['ready' => $ready->values(), 'account' => $account, 'draft' => $draft, 'old' => $draft ? $draft->data + ['account' => $draft->ad_connection_id] : null,
            'today' => $now->toDateString(), 'now' => $now->format('Y-m-d\TH:i')];

        if ($ready[$account]->provider === 'google') {   // Google's own campaign builder: the same steps and inputs as in Google Ads
            $c = $ready[$account];
            $lists = rescue(fn () => collect(\App\Services\Ads\AccountData::rows($c, 'audiences', \App\Services\Ads\Period::preset('30', \App\Services\Ads\Period::TIMEZONE)))->pluck('name', 'id')->all(), [], false);

            return response()->json($this->serialize($base + ['flow' => 'google', 'c' => $c, 'audienceList' => $lists]));
        }
        if ($ready[$account]->provider === 'meta') {   // Meta Ads Manager's create flow: Campaign > Ad set > Ad
            $c = $ready[$account];
            $p = \App\Services\Ads\Period::preset('30', \App\Services\Ads\Period::TIMEZONE);
            $read = fn ($fn) => rescue($fn, [], false);

            return response()->json($this->serialize($base + ['flow' => 'meta', 'c' => $c,
                'pages' => array_map(fn ($p) => ['id' => (string) $p['id'], 'name' => $p['name'] ?? $p['id']], $c->meta['pages'] ?? []),
                'pixels' => $read(fn () => $c->remember('events', fn () => \App\Services\Ads\Meta::events($c))['pixels'] ?? []),
                'igAccounts' => $read(fn () => $c->remember('ig-accounts', fn () => \App\Services\Ads\Meta::instagramAccounts($c))),
                'campaignList' => collect($read(fn () => \App\Services\Ads\AccountData::campaigns($c, $p)))->map(fn ($x) => ['id' => $x['id'], 'name' => $x['name'], 'objective' => $x['objective'] ?? '', 'cbo' => empty($x['budget_note'])])->all(),
                'adsetList' => collect($read(fn () => \App\Services\Ads\AccountData::rows($c, 'ad_sets', $p)))->map(fn ($x) => ['id' => $x['id'], 'name' => $x['name'], 'campaign_id' => $x['campaign_id'] ?? ''])->all(),
                'audienceList' => collect($read(fn () => \App\Services\Ads\AccountData::rows($c, 'audiences', $p)))->pluck('name', 'id')->all(),
            ]));
        }

        return response()->json($this->serialize($base + ['flow' => 'quick', 'c' => $ready[$account]]));
    }

    /**
     * The Google builder's fields (flow=google): objective, Search campaign, bidding focus with its optional target, networks, locations
     * (countries and any searched place), presence option, languages, dates, ad group, keywords with match type, responsive search ad, budget.
     */
    private function googleStore(Request $r, AdConnection $c)
    {
        $focus = $r->input('bid_focus');
        $d = $r->validate([
            'objective' => 'required|in:sales,leads,traffic,none', 'type' => 'required|in:search', 'name' => 'required|string|max:120',
            'bid_focus' => 'required|in:conversions,conversion_value,clicks,impression_share',
            'target_cpa' => 'nullable|numeric|min:0.01|max:100000', 'target_roas' => 'nullable|numeric|min:1|max:10000',
            'max_cpc' => 'nullable|numeric|min:0.01|max:100000', 'is_location' => [Rule::requiredIf($focus === 'impression_share'), 'nullable', 'in:anywhere,top,absolute_top'],
            'is_percent' => [Rule::requiredIf($focus === 'impression_share'), 'nullable', 'numeric', 'min:1', 'max:100'],
            'search_partners' => 'nullable|boolean', 'display_network' => 'nullable|boolean',
            'location_mode' => 'required|in:all,custom', 'countries' => 'nullable|array|max:25', 'countries.*' => Rule::in(array_keys(self::COUNTRIES)),
            'geo_ids' => 'nullable|array|max:50', 'geo_ids.*' => 'regex:/^\d+$/', 'location_option' => 'required|in:presence_or_interest,presence',
            'languages' => 'nullable|array', 'languages.*' => Rule::in(array_keys(\App\Services\Ads\Catalog::LANGUAGES)),
            'eu_political' => 'required|in:no,yes', 'start_date' => 'nullable|date|after_or_equal:today', 'end_date' => 'nullable|date|after_or_equal:start_date|after_or_equal:today',
            'ad_group_name' => 'required|string|max:255', 'match' => 'required|in:broad,phrase,exact', 'keywords' => 'required|string|max:5000',
            'website' => 'required|url:https,http|max:500', 'path1' => 'nullable|string|max:15|regex:/^[^\s\/]*$/', 'path2' => 'nullable|string|max:15|regex:/^[^\s\/]*$/',
            'headlines' => 'required|array', 'headlines.*' => 'nullable|string|max:30', 'descriptions' => 'required|array', 'descriptions.*' => 'nullable|string|max:90',
            'budget' => 'required|numeric|min:1|max:10000000', 'start_now' => 'nullable|boolean', 'confirm' => 'accepted',
            'budget_type' => 'nullable|in:daily,total', 'new_customers' => 'nullable|boolean', 'ad_rotation' => 'nullable|in:optimize,rotate',
            'audience_lists' => 'nullable|array|max:20', 'audience_lists.*' => 'regex:/^\d+$/',
            'sched_day' => 'nullable|array|max:14', 'sched_day.*' => 'nullable|in:ALL,WEEKDAYS,WEEKEND,MONDAY,TUESDAY,WEDNESDAY,THURSDAY,FRIDAY,SATURDAY,SUNDAY',
            'sched_start' => 'nullable|array', 'sched_start.*' => 'nullable|integer|between:0,23', 'sched_end' => 'nullable|array', 'sched_end.*' => 'nullable|integer|between:1,24',
            'tracking' => ['nullable', 'string', 'max:2048', 'regex:/^(https?:\/\/|\{lpurl\})/i'], 'url_suffix' => 'nullable|string|max:2048|regex:/^[^?#\s]*$/',
            'param_key' => 'nullable|array|max:8', 'param_key.*' => 'nullable|regex:/^[A-Za-z0-9]{1,16}$/', 'param_value' => 'nullable|array', 'param_value.*' => 'nullable|string|max:250',
            'ai_max' => 'nullable|boolean', 'ai_text' => 'nullable|boolean', 'ai_url' => 'nullable|boolean',
            'business_name' => 'nullable|string|max:25', 'business_logo' => 'nullable|image|mimes:jpg,jpeg,png|max:5120',
            'images' => 'nullable|array|max:5', 'images.*' => 'image|mimes:jpg,jpeg,png|max:5120',
            'sl_text' => 'nullable|array|max:6', 'sl_text.*' => 'nullable|string|max:25', 'sl_url' => 'nullable|array', 'sl_url.*' => 'nullable|url:https,http|max:1000',
            'sl_d1' => 'nullable|array', 'sl_d1.*' => 'nullable|string|max:35', 'sl_d2' => 'nullable|array', 'sl_d2.*' => 'nullable|string|max:35',
            'callouts' => 'nullable|array|max:6', 'callouts.*' => 'nullable|string|max:25',
            // ways to reach the goal
            'goals' => 'nullable|array', 'goals.*' => 'in:website,calls,lead_form',
            'call_country' => [Rule::requiredIf(in_array('calls', (array) $r->input('goals'), true)), 'nullable', 'alpha', 'size:2'],
            'call_phone' => [Rule::requiredIf(in_array('calls', (array) $r->input('goals'), true)), 'nullable', 'string', 'max:30', 'regex:/^[0-9+()\-\s]+$/'],
            ...(in_array('lead_form', (array) $r->input('goals'), true) ? [
                'lf_business' => 'required|string|max:25', 'lf_headline' => 'required|string|max:30', 'lf_description' => 'required|string|max:200',
                'lf_privacy' => 'required|url:https,http|max:500', 'lf_cta' => ['required', Rule::in(array_keys(self::LEAD_FORM_CTAS))], 'lf_cta_text' => 'nullable|string|max:30',
                'lf_questions' => 'nullable|array', 'lf_questions.*' => 'in:CITY,COMPANY_NAME,JOB_TITLE',
            ] : []),
        ], ['confirm.accepted' => 'Tick the box to confirm the budget.', 'eu_political.required' => 'Say whether the campaign has EU political ads.',
            'call_phone.required' => 'Enter the phone number people should call.', 'lf_privacy.required' => 'Lead forms need a link to your privacy policy.',
            'path1.regex' => 'Paths cannot contain spaces or slashes.', 'path2.regex' => 'Paths cannot contain spaces or slashes.',
            'tracking.regex' => 'A tracking template starts with http(s):// or {lpurl}.', 'url_suffix.regex' => 'The final URL suffix is only the parameters, like param1=value1&param2=value2.',
            'param_key.*.regex' => 'Custom parameter names are letters and numbers only, up to 16.']);
        $d['eu_political'] === 'yes' && throw \Illuminate\Validation\ValidationException::withMessages(['eu_political' => 'Campaigns with EU political ads must be created in Google Ads, which asks for the extra declarations.']);
        $lines = fn ($v) => array_values(array_unique(array_filter(array_map(fn ($x) => trim((string) $x), (array) $v), 'strlen')));
        $d['keywords'] = array_slice($lines(preg_split('/[\r\n,]+/', $d['keywords'])), 0, 100);
        $d['headlines'] = array_slice($lines($d['headlines']), 0, 15);
        $d['descriptions'] = array_slice($lines($d['descriptions']), 0, 4);
        $errors = array_filter(['keywords' => $d['keywords'] ? null : 'Add at least one keyword.', 'headlines' => count($d['headlines']) >= 3 ? null : 'Write at least 3 different headlines.',
            'descriptions' => count($d['descriptions']) >= 2 ? null : 'Write at least 2 different descriptions.',
            'countries' => $d['location_mode'] === 'custom' && empty($d['countries']) && empty($d['geo_ids']) ? 'Choose at least one location, or target all countries.' : null]);
        $errors && throw \Illuminate\Validation\ValidationException::withMessages($errors);
        if ($d['location_mode'] === 'all') {
            $d['countries'] = $d['geo_ids'] = [];
        }
        $d['budget'] = (float) $d['budget'];
        $d['goal'] = in_array($d['bid_focus'], ['conversions', 'conversion_value'], true) ? 'leads' : 'traffic';
        $d['goals'] ??= [];
        $d['budget_type'] ??= 'daily';
        $d['ad_rotation'] ??= 'optimize';
        $d['budget_type'] === 'total' && empty($d['end_date']) && throw \Illuminate\Validation\ValidationException::withMessages(['end_date' => 'A campaign total budget needs an end date.']);
        // ad schedule rows: "All days", "Monday – Friday", "Saturday – Sunday" or one day, each with hours
        $days = ['ALL' => ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'], 'WEEKDAYS' => ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY'], 'WEEKEND' => ['SATURDAY', 'SUNDAY']];
        $d['schedule'] = [];
        foreach ($d['sched_day'] ?? [] as $i => $day) {
            if (! $day) {
                continue;
            }
            [$from, $to] = [(int) ($d['sched_start'][$i] ?? 0), (int) ($d['sched_end'][$i] ?? 24)];
            $to > $from || throw \Illuminate\Validation\ValidationException::withMessages(['sched_end' => 'Each ad schedule row must end after it starts.']);
            foreach ($days[$day] ?? [$day] as $one) {
                $d['schedule'][] = [$one, $from, $to];
            }
        }
        $d['url_params'] = collect($d['param_key'] ?? [])->map(fn ($k, $i) => $k ? ['key' => $k, 'value' => (string) ($d['param_value'][$i] ?? '')] : null)->filter()->values()->all();
        $d['sitelinks'] = collect($d['sl_text'] ?? [])->map(fn ($t, $i) => trim((string) $t) !== '' ? ['text' => trim($t), 'url' => $d['sl_url'][$i] ?? null,
            'description1' => ($d['sl_d1'][$i] ?? '') ?: null, 'description2' => ($d['sl_d2'][$i] ?? '') ?: null] : null)->filter()->values()->all();
        foreach ($d['sitelinks'] as $sl) {
            $sl['url'] || throw \Illuminate\Validation\ValidationException::withMessages(['sl_url' => "Sitelink \"{$sl['text']}\" needs a final URL."]);
            (bool) $sl['description1'] === (bool) $sl['description2'] || throw \Illuminate\Validation\ValidationException::withMessages(['sl_d1' => "Sitelink \"{$sl['text']}\" needs both description lines, or neither."]);
        }
        $d['callouts'] = $lines($d['callouts'] ?? []);
        // images: Google takes landscape (1.91:1) and square (1:1) images; the logo is square
        $d['image_assets'] = [];
        foreach ($r->file('images', []) as $img) {
            [$w, $h] = getimagesize($img->getRealPath()) ?: [0, 0];
            $field = $h && abs($w / $h - 1.91) < 0.05 && $w >= 600 ? 'MARKETING_IMAGE' : ($h && abs($w / $h - 1) < 0.02 && $w >= 300 ? 'SQUARE_MARKETING_IMAGE' : null);
            $field || throw \Illuminate\Validation\ValidationException::withMessages(['images' => 'Images must be landscape 1.91:1 (at least 600×314) or square 1:1 (at least 300×300).']);
            $d['image_assets'][] = ['field' => $field, 'data' => base64_encode(file_get_contents($img->getRealPath()))];
        }
        if ($logo = $r->file('business_logo')) {
            [$w, $h] = getimagesize($logo->getRealPath()) ?: [0, 0];
            $h && abs($w / $h - 1) < 0.02 && $w >= 128 || throw \Illuminate\Validation\ValidationException::withMessages(['business_logo' => 'The business logo must be square (1:1), at least 128×128.']);
            $d['logo_data'] = base64_encode(file_get_contents($logo->getRealPath()));
        }
        unset($d['images'], $d['business_logo']);
        in_array('lead_form', $d['goals'], true) && $d['lf_questions'] = array_values(array_unique(['FULL_NAME', 'EMAIL', 'PHONE_NUMBER', ...($d['lf_questions'] ?? [])]));   // the CRM needs a name, email or phone

        return $d;
    }

    /** Meta's create flow (flow=meta): see Meta::build. */
    private function metaStore(Request $r, AdConnection $c)
    {
        $mode = $r->input('mode');
        $newAdset = $mode === 'new' || $r->input('adset_mode') === 'create';
        $cbo = $mode === 'new' && $r->boolean('cbo');
        $objective = $r->input('objective');
        $form = $r->input('destination') === 'instant_form';
        $pages = array_column($c->meta['pages'] ?? [], 'id');
        $d = $r->validate([
            'mode' => 'required|in:new,existing', 'start_now' => 'nullable|boolean', 'confirm' => 'accepted', 'existing_cbo' => 'nullable|boolean',
            // campaign
            'campaign_name' => [Rule::requiredIf($mode === 'new'), 'nullable', 'string', 'max:255'],
            'objective' => ['required', Rule::in(array_keys(\App\Services\Ads\Meta::OBJECTIVES))],
            'special_categories' => 'nullable|array', 'special_categories.*' => 'in:FINANCIAL_PRODUCTS_SERVICES,EMPLOYMENT,HOUSING,ISSUES_ELECTIONS_POLITICS',
            'cbo' => 'nullable|boolean', 'budget_type' => [Rule::requiredIf($cbo), 'nullable', 'in:daily,lifetime'], 'budget' => [Rule::requiredIf($cbo), 'nullable', 'numeric', 'min:1', 'max:10000000'],
            'bid_strategy' => 'required|in:LOWEST_COST_WITHOUT_CAP,COST_CAP,LOWEST_COST_WITH_BID_CAP',
            'bid_amount' => [Rule::requiredIf(in_array($r->input('bid_strategy'), ['COST_CAP', 'LOWEST_COST_WITH_BID_CAP'], true) && $newAdset), 'nullable', 'numeric', 'min:0.01', 'max:1000000'],
            // existing campaign / ad set
            'target_campaign' => [Rule::requiredIf($mode === 'existing'), 'nullable', 'regex:/^\d+$/'], 'adset_mode' => [Rule::requiredIf($mode === 'existing'), 'nullable', 'in:create,existing'],
            'target_adset' => [Rule::requiredIf($mode === 'existing' && $r->input('adset_mode') === 'existing'), 'nullable', 'regex:/^\d+$/'],
            // ad set
            'adset_name' => [Rule::requiredIf($newAdset), 'nullable', 'string', 'max:255'],
            'conversion_location' => [Rule::requiredIf($newAdset), 'nullable', 'in:instant_forms,website,none'],
            'performance_goal' => [Rule::requiredIf($newAdset), 'nullable', 'in:REACH,IMPRESSIONS,LINK_CLICKS,LANDING_PAGE_VIEWS,POST_ENGAGEMENT,LEAD_GENERATION,OFFSITE_CONVERSIONS'],
            'pixel_id' => [Rule::requiredIf($newAdset && $r->input('conversion_location') === 'website' && in_array($objective, ['leads', 'sales'], true)), 'nullable', 'regex:/^\d+$/'],
            'adset_budget_type' => [Rule::requiredIf($newAdset && ! $cbo && $mode === 'new' || ($mode === 'existing' && $newAdset && ! $r->boolean('existing_cbo'))), 'nullable', 'in:daily,lifetime'],
            'adset_budget' => [Rule::requiredIf($newAdset && ! $cbo && $mode === 'new' || ($mode === 'existing' && $newAdset && ! $r->boolean('existing_cbo'))), 'nullable', 'numeric', 'min:1', 'max:10000000'],
            'start_time' => 'nullable|date', 'end_time' => 'nullable|date|after:start_time',
            'countries' => 'nullable|array|max:50', 'countries.*' => 'alpha|size:2',   // any country: ticked or found with Meta's place search
            'regions' => 'nullable|array|max:50', 'regions.*' => 'regex:/^\d+$/', 'cities' => 'nullable|array|max:50', 'cities.*' => 'regex:/^\d+$/',
            'age_min' => 'nullable|integer|between:18,65', 'age_max' => 'nullable|integer|between:18,65|gte:age_min', 'gender' => 'nullable|in:all,men,women',
            'interests' => 'nullable|array|max:50', 'interests.*' => 'regex:/^\d+$/', 'custom_audiences' => 'nullable|array|max:20', 'custom_audiences.*' => 'regex:/^\d+$/',
            'advantage_audience' => 'nullable|boolean', 'placements' => 'nullable|in:advantage,manual',
            'platforms' => [Rule::requiredIf($newAdset && $r->input('placements') === 'manual'), 'nullable', 'array'], 'platforms.*' => 'in:facebook,instagram,messenger,audience_network',
            // ad
            'ad_name' => 'required|string|max:255', 'page_id' => ['required', Rule::in($pages)], 'instagram_id' => 'nullable|regex:/^\d+$/',
            'image' => 'required|image|mimes:jpg,jpeg,png|max:8192', 'primary_text' => 'required|string|max:2000', 'headline' => 'required|string|max:255',
            'description' => 'nullable|string|max:255', 'cta' => 'required|in:LEARN_MORE,SIGN_UP,APPLY_NOW,GET_QUOTE,CONTACT_US,DOWNLOAD,SUBSCRIBE,BOOK_TRAVEL,SHOP_NOW,ORDER_NOW,GET_OFFER',
            'destination' => 'required|in:website,instant_form', 'website' => [Rule::requiredIf(! $form), 'nullable', 'url:https,http', 'max:1000'],
            'form_mode' => [Rule::requiredIf($form), 'nullable', 'in:new,existing'], 'form_id' => [Rule::requiredIf($form && $r->input('form_mode') === 'existing'), 'nullable', 'regex:/^\d+$/'],
            'form_name' => 'nullable|string|max:90', 'questions' => 'nullable|array', 'questions.*' => Rule::in([...array_keys(self::QUESTIONS), 'WORK_EMAIL']),
            'privacy_url' => [Rule::requiredIf($form && $r->input('form_mode') !== 'existing'), 'nullable', 'url:https,http', 'max:500'],
            'multi_advertiser' => 'nullable|boolean', 'higher_intent' => 'nullable|boolean',
            'intro_headline' => 'nullable|string|max:60', 'intro_text' => 'nullable|string|max:600',
            'thanks_title' => 'nullable|string|max:60', 'thanks_body' => 'nullable|string|max:600', 'thanks_button' => 'nullable|string|max:30',
            'url_tags' => ['nullable', 'string', 'max:1000', 'regex:/^[^\s?#]+=[^\s]*$/'], 'track_website' => 'nullable|boolean',
            'track_pixel' => [Rule::requiredIf($r->boolean('track_website')), 'nullable', 'regex:/^\d+$/'],
        ], ['confirm.accepted' => 'Tick the box to confirm the budget.', 'privacy_url.required' => 'Instant forms need a link to your privacy policy.',
            'url_tags.regex' => 'URL parameters look like key1=value1&key2=value2 (no spaces).', 'track_pixel.required' => 'Choose the pixel whose website events to track.',
            'pixel_id.required' => 'Website conversions need a Meta pixel (see Events Manager).', 'platforms.required' => 'Choose at least one placement.',
            'bid_amount.required' => 'Enter the cost per result goal or bid cap.']);
        foreach (['adset_budget_type' => 'adset_budget', 'budget_type' => 'budget'] as $type => $amount) {
            ($d[$type] ?? null) === 'lifetime' && ! empty($d[$amount]) && empty($d['end_time'])
                && throw \Illuminate\Validation\ValidationException::withMessages(['end_time' => 'A lifetime budget needs an end date.']);
        }
        $newAdset && empty($d['countries']) && empty($d['regions']) && empty($d['cities'])
            && throw \Illuminate\Validation\ValidationException::withMessages(['countries' => 'Choose at least one location.']);
        $form && $d['objective'] !== 'leads' && throw \Illuminate\Validation\ValidationException::withMessages(['destination' => 'Instant forms are for the Leads objective.']);

        return array_merge(['countries' => [], 'regions' => [], 'cities' => [], 'interests' => [], 'custom_audiences' => [], 'special_categories' => [], 'gender' => 'all',
            'age_min' => 18, 'age_max' => 65, 'placements' => 'advantage', 'platforms' => []], array_filter($d, fn ($v) => $v !== null), [
            'builder' => 'meta', 'cbo' => $cbo, 'image' => file_get_contents($r->file('image')->getRealPath()), 'tz' => \App\Services\Ads\Period::TIMEZONE,
            'questions' => array_values(array_unique(['FULL_NAME', 'EMAIL', 'PHONE', ...($d['questions'] ?? [])])),
            'name' => $d['campaign_name'] ?? $d['ad_name'], 'goal' => $d['objective'], 'budget' => (float) ($d['budget'] ?? $d['adset_budget'] ?? 0),
        ]);
    }

    /** "Save as draft": keeps the form in the CRM without sending anything to the platform. Only the account and a name are needed. */
    private function saveDraft(Request $r, $ready)
    {
        $r->filled('name') || $r->merge(['name' => $r->input('campaign_name') ?: $r->input('ad_name')]);   // Meta's builder names the campaign campaign_name
        $v = $r->validate(['account' => ['required', Rule::in($ready->keys()->all())], 'name' => 'required|string|max:120'],
            ['name.required' => 'Give the campaign a name to save it as a draft.']);
        $data = $r->except(['_token', 'image', 'images', 'business_logo', 'confirm', 'save_draft', 'draft_id', 'account', 'flow']);   // files are chosen again when publishing
        $draft = $r->input('draft_id') ? \App\Models\AdCampaignDraft::find((int) $r->input('draft_id')) : null;
        $draft ??= new \App\Models\AdCampaignDraft(['created_by' => $this->actorName()]);
        $draft->fill(['ad_connection_id' => (int) $v['account'], 'name' => $v['name'], 'data' => $data])->save();

        return $this->ok("Draft \"{$v['name']}\" is saved. Nothing was sent to the ad platform yet."
            .($r->hasFile('image') || $r->hasFile('images') || $r->hasFile('business_logo') ? ' Choose the images again when you publish it.' : ''), ['account' => (int) $v['account'], 'draft_id' => $draft->id]);
    }

    public function store(Request $r)
    {
        $ready = $this->ready();
        if ($r->boolean('save_draft')) {
            return $this->saveDraft($r, $ready);
        }
        $p = $ready->get((int) $r->input('account'))?->provider;
        if ($p === 'meta' && $r->input('flow') === 'meta') {
            $c = $ready[(int) $r->input('account')];

            return $this->publish($r, $c, $this->metaStore($r, $c));
        }
        if ($p === 'google' && $r->input('flow') === 'google') {
            $c = $ready[(int) $r->input('account')];

            return $this->publish($r, $c, $this->googleStore($r, $c));
        }
        $search = in_array($p, ['google', 'microsoft'], true);
        $metaAd = $p === 'meta';
        $d = $r->validate([
            'account' => ['required', Rule::in($ready->keys()->all())], 'goal' => 'required|in:leads,traffic',
            'name' => 'required|string|max:120', 'budget' => 'required|numeric|min:1|max:10000000', 'confirm' => 'accepted',
            'website' => 'required|url:https,http|max:500',
            'countries' => [Rule::requiredIf($p !== 'microsoft'), 'array', 'max:25'], 'countries.*' => Rule::in(array_keys(self::COUNTRIES)),
            // Google / Bing responsive search ad
            'keywords' => [Rule::requiredIf($search), 'nullable', 'string', 'max:5000'],
            'headlines' => [Rule::requiredIf($search), 'array'], 'headlines.*' => 'nullable|string|max:30',
            'descriptions' => [Rule::requiredIf($search), 'array'], 'descriptions.*' => 'nullable|string|max:90',
            // Meta
            'page_id' => [Rule::requiredIf($metaAd), 'nullable', Rule::in(array_column($metaAd ? $ready[(int) $r->input('account')]->meta['pages'] ?? [] : [], 'id'))],
            'message' => [Rule::requiredIf($metaAd), 'nullable', 'string', 'max:2000'], 'headline' => [Rule::requiredIf($metaAd), 'nullable', 'string', 'max:255'],
            'image' => [Rule::requiredIf($metaAd), 'nullable', 'image', 'mimes:jpg,jpeg,png', 'max:8192'],
            'age_min' => 'nullable|integer|between:18,65', 'age_max' => 'nullable|integer|between:18,65|gte:age_min',
            'questions' => 'nullable|array', 'questions.*' => Rule::in(array_keys(self::QUESTIONS)),
            'privacy_url' => [Rule::requiredIf($metaAd && $r->input('goal') === 'leads'), 'nullable', 'url:https,http', 'max:500'],
        ], ['confirm.accepted' => 'Tick the box to confirm the budget.', 'privacy_url.required' => 'Facebook lead forms need a link to your privacy policy.']);
        $c = $ready[(int) $d['account']];
        $d['budget'] = (float) $d['budget'];
        $d['countries'] ??= [];
        if ($search) {
            $lines = fn ($v) => array_values(array_unique(array_filter(array_map(fn ($x) => trim((string) $x), (array) $v), 'strlen')));
            $d['keywords'] = array_slice($lines(preg_split('/[\r\n,]+/', (string) $d['keywords'])), 0, 50);
            $d['headlines'] = array_slice($lines($d['headlines']), 0, 15);
            $d['descriptions'] = array_slice($lines($d['descriptions']), 0, 4);
            $errors = array_filter(['keywords' => $d['keywords'] ? null : 'Add at least one keyword.', 'headlines' => count($d['headlines']) >= 3 ? null : 'Write at least 3 different headlines.',
                'descriptions' => count($d['descriptions']) >= 2 ? null : 'Write at least 2 different descriptions.']);
            $errors && throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
        if ($metaAd) {
            $d['image'] = file_get_contents($r->file('image')->getRealPath());
            $d['age_min'] = (int) ($d['age_min'] ?? 18);
            $d['age_max'] = (int) ($d['age_max'] ?? 65);
            $d['questions'] = array_values(array_unique(['FULL_NAME', 'EMAIL', 'PHONE', ...($d['questions'] ?? [])]));   // name, email and phone always: the CRM needs one of them
        }

        return $this->publish($r, $c, $d);
    }

    /** Sends the campaign to the platform; on success the draft it came from is done. */
    private function publish(Request $r, AdConnection $c, array $d)
    {
        $id = AdAccountController::attempt(fn () => ($d['builder'] ?? null) === 'meta' ? \App\Services\Ads\Meta::build($c, $d) : $c->svc()::createCampaign($c, $d), $error);
        if ($error) {
            report(new \RuntimeException("Ad campaign publish did not finish ({$c->provider}, connection {$c->id}): $error"));   // in the log too, so a failed publish can be looked into
            return $this->fail("Publishing to {$c->label()} did not finish: $error");   // a refusal, a timeout or a campaign that was only partly made: the reason says which
        }
        $c->flush();
        $r->input('draft_id') && \App\Models\AdCampaignDraft::whereKey((int) $r->input('draft_id'))->delete();   // published: the draft is done
        $this->audit($c, 'campaign_created', ['campaign_id' => $id, 'campaign' => $d['name'], 'goal' => $d['goal'], 'daily_budget' => $d['budget']]);

        $warn = match ($c->provider) {
            'google' => \App\Services\Ads\GoogleAds::$warnings,
            'meta' => \App\Services\Ads\Meta::$warnings,   // created, but not (surely) switched on
            default => [],
        };
        $state = match (true) {
            $c->provider === 'meta' && $warn => 'was created with its ad.',
            ! empty($d['start_now']) => 'is published and running.',
            default => "created with its ad, paused. Check it in {$c->label()} if you like, then click Enable here to start it.",
        };

        return $this->ok("Campaign \"{$d['name']}\" ".$state.($warn ? ' '.implode(' ', $warn) : ''), ['account' => $c->id, 'campaign_id' => $id]);
    }

    /**
     * POST /api/webhooks/ad-manager/google/{token}: Google Ads lead form webhook. The form's webhook URL holds the connection's secret and its key must match it.
     * Body: lead_id, campaign_id, form_id, is_test, google_key, user_column_data[{column_id, column_name, string_value}].
     */
    public function googleWebhook(Request $r, string $token)
    {
        $c = AdConnection::withoutGlobalScopes()->where('provider', 'google')->where('webhook_token', $token)->firstOrFail();
        abort_unless(hash_equals($c->webhook_token, (string) $r->input('google_key')), 403);
        $r->validate(['lead_id' => 'required|string|max:255', 'user_column_data' => 'array|max:100']);

        $answers = collect($r->input('user_column_data', []))->filter(fn ($x) => is_array($x))->map(fn ($x) => [
            'key' => strtolower((string) ($x['column_id'] ?? '')), 'label' => (string) ($x['column_name'] ?? $x['column_id'] ?? ''), 'value' => mb_substr((string) ($x['string_value'] ?? ''), 0, 2000),
        ])->values()->all();
        $info = array_map('strval', array_filter(['campaign_id' => $r->input('campaign_id'), 'ad_group_id' => $r->input('adgroup_id'), 'ad_id' => $r->input('creative_id'),
            'form_id' => $r->input('form_id'), 'gclid' => $r->input('gcl_id')], fn ($v) => is_scalar($v) && (string) $v !== ''));
        AdLeads::receive($c, (string) $r->input('lead_id'), $answers, $info, null, $r->boolean('is_test'));

        return response()->json(['status' => 'received']);
    }

    /**
     * POST /api/webhooks/ad-manager/microsoft/{token}: Microsoft Advertising lead form webhook. The URL's secret is the key. The payload is read tolerantly
     * (a lead id plus either a list of question/answer objects or flat fields), because the format is not pinned down here.
     */
    public function microsoftWebhook(Request $r, string $token)
    {
        $c = AdConnection::withoutGlobalScopes()->where('provider', 'microsoft')->where('webhook_token', $token)->firstOrFail();
        foreach ($r->has('Leads') || $r->has('leads') ? (array) $r->input('Leads', $r->input('leads')) : [$r->all()] as $lead) {
            if (is_array($lead) && ($parsed = AdLeads::parseLoose($lead))) {
                AdLeads::receive($c, $parsed['id'], $parsed['answers'], $parsed['info'], $parsed['at'], $parsed['test']);
            }
        }

        return response()->json(['status' => 'received']);
    }
}
