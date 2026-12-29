<?php

namespace App\Http\Controllers\Crm\Ads;

use App\Http\Controllers\Crm\Ads\Concerns\AdsResponses;
use App\Http\Controllers\Crm\Concerns\ScopesPortalOwner;
use App\Models\AdConnection;
use App\Models\AdCampaignDraft;
use App\Models\AdLead;
use App\Services\Ads\AccountData;
use App\Services\Ads\AdLeads;
use App\Services\Ads\AdsException;
use App\Services\Ads\Catalog;
use App\Services\Ads\Metrics;
use App\Services\Ads\Period;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/**
 * @group CRM Ads
 *
 * One ad account's dashboard: overview, campaigns, ad groups / ad sets, ads, keywords, audiences, insights & reports and settings.
 * Every read and change goes to that account only (route model binding is scoped to the signed-in account; services act on the account's own id).
 */
class AdAccountController extends Controller
{
    use AdsResponses, ScopesPortalOwner;

    private const PER_PAGE = 50;

    /** Sidebar "Campaigns": the campaigns of the account used last (or the first one). */
    public function campaignsHome(Request $r)
    {
        $c = AdConnection::usable()->find(session('ads_account')) ?? AdConnection::usable()->orderBy('provider')->orderBy('name')->first();

        return $c ? response()->json(['account' => self::connectionJson($c)]) : $this->fail('Connect an ad account first. Its campaigns then show up here.', 404);
    }

    public function show(Request $r, int $account, string $section = 'overview')
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        $sections = Catalog::sections($account->provider);
        abort_unless(isset($sections[$section]), 404);
        if (! $account->ready() && $section !== 'settings') {
            return $this->fail($account->display().': '.strtolower($account->stateLabel()).' first.', 409, ['account' => self::connectionJson($account)]);
        }
        session(['ads_account' => $account->id]);
        if ($r->boolean('refresh')) {   // "Refresh": read everything from the platform again
            $account->flush();
        }
        $p = $this->period($r);
        $campaign = $r->query('campaign') && preg_match('/^\d+$/', (string) $r->query('campaign')) ? (string) $r->query('campaign') : null;
        $error = null;
        $data = ['c' => $account, 'section' => $section, 'sections' => $sections, 'p' => $p, 'campaignId' => $campaign];

        if ($section === 'overview') {
            $data += $this->overviewData($account, $p, null, $error);
            $account->provider === 'meta' && ! $error && $data['home'] = $this->metaHome($r, $account);
        } elseif ($section === 'reports') {
            $data += $this->reportData($r, $account, $p, $error);
            if ($r->query('export') === 'csv' && ! $error) {
                return $this->csv($account, $data['reportKey'], $data['columns'], $data['rows'], $p);
            }
        } elseif ($section === 'insights') {   // what changed, and where and when the ads ran
            $now = self::attempt(fn () => AccountData::campaigns($account, $p), $error) ?? [];
            $before = $now ? self::attempt(fn () => AccountData::campaigns($account, $p->previous()), $e) ?? [] : [];
            $data['insights'] = $before ? AccountData::insights($now, $before, $account->provider) : [];
            $data['movers'] = collect($now)->map(fn ($x) => $x + ['before' => (float) (collect($before)->firstWhere('id', $x['id'])['clicks'] ?? 0)])
                ->sortByDesc(fn ($x) => abs((float) ($x['clicks'] ?? 0) - $x['before']))->take(6)->values()->all();
            foreach (['device', 'network', 'day_of_week', 'geo'] as $dim) {
                $e = null;
                $rows = self::attempt(fn () => AccountData::breakdown($account, $dim, $p), $e);
                $data['breakdowns'][$dim] = ['rows' => $rows ?? [], 'error' => $e, 'label' => Catalog::REPORTS[$account->provider][$dim][0]];
            }
        } elseif ($section === 'settings') {
            $account->provider === 'meta' && $data['accountInfo'] = self::attempt(fn () => $account->remember('billing', fn () => $account->svc()::accountInfo($account)), $e);
            if (in_array($account->provider, ['meta', 'google'], true)) {   // instant lead delivery: pages subscribed (Meta), lead forms with the webhook (Google)
                $data['leadDelivery'] = self::attempt(fn () => $account->remember('lead-delivery', fn () => $account->provider === 'meta'
                    ? \App\Services\Ads\Meta::pageSubscriptions($account) : \App\Services\Ads\GoogleAds::leadForms($account), 600), $e);
                $data['leadDeliveryError'] = $e ?? null;
            }
            $account->provider === 'meta' && $data['metaWebhook'] = ['url' => url('/api/webhooks/facebook'), 'token_set' => (bool) config('services.meta.webhook_verify_token')];   // Settings › Meta app webhook
            $data += ['has_agents' => app(AdsController::class)->hasAgents(), 'pages' => \App\Models\FacebookPageConnection::where('portal_user_id', $account->portal_user_id)->orderBy('page_name')->get(['id', 'page_name', 'page_id'])] + ['adLeads' => AdLead::where('ad_connection_id', $account->id)->latest('id')->limit(10)->get()];
        } elseif ($section === 'campaigns' && $account->provider !== 'meta' && in_array($r->query('view'), ['drafts', 'settings'], true)) {   // Ads Manager has no such views
            $data['view'] = $r->query('view');
            if ($data['view'] === 'drafts') {   // drafts saved in the CRM, plus the ones made in the platform itself
                $data['drafts'] = AdCampaignDraft::where('ad_connection_id', $account->id)->latest('updated_at')->get();
                $data['platformDrafts'] = self::attempt(fn () => AccountData::platformDrafts($account), $e) ?? [];
                $data['platformDraftsError'] = $e ?? null;
            } else {
                $rows = self::attempt(fn () => AccountData::campaignSettings($account), $error) ?? [];
                $columns = Catalog::CAMPAIGN_SETTINGS[$account->provider];
                if ($r->query('export') === 'csv' && ! $error) {
                    return $this->csv($account, 'campaign settings', $columns, $this->filter($r, $rows), $p);
                }
                $data += $this->table($r, $rows, $columns);
            }
        } else {
            if ($section === 'campaigns' && $account->provider !== 'meta') {   // chart with metric tiles, and the top insights beside it (Google, Microsoft)
                $data['view'] = 'campaigns';
                $data += $this->overviewData($account, $p, null, $e, false);
                $now = self::attempt(fn () => AccountData::campaigns($account, $p), $e) ?? [];
                $before = $now ? self::attempt(fn () => AccountData::campaigns($account, $p->previous()), $e) ?? [] : [];
                $data['insights'] = $before ? AccountData::insights($now, $before, $account->provider) : [];
            }
            [$level, $spec] = Catalog::view($account->provider, $section, $r->query('view'));
            if (! empty($spec['manager'])) {   // Meta Ads Manager: column presets, and ad sets / ads of the ticked campaigns and ad sets
                $presets = Catalog::META_PRESETS[$level];
                $cols = (string) $r->query('cols');
                if ($cols === 'custom') {   // Customise columns: the ticked ones, kept for this user and level
                    $r->has('pick') && session(["ads.meta_cols.$level" => array_values(array_intersect(Catalog::META_COLUMNS[$level], (array) $r->query('pick')))]);
                    $picked = session("ads.meta_cols.$level") ?: $presets[array_key_first($presets)][1];
                    $spec['columns'] = array_values(array_unique([...($level === 'ads' && in_array('preview', $picked, true) ? ['preview'] : []), 'name', 'delivery', ...array_diff($picked, ['preview'])]));
                    $preset = 'custom';
                } else {
                    $preset = array_key_exists($cols, $presets) ? $cols : array_key_first($presets);
                    $spec['columns'] = $presets[$preset][1];
                }
                $ids = fn (string $k) => array_values(array_filter(explode(',', (string) $r->query($k)), fn ($x) => preg_match('/^\d+$/', $x)));
                $data += ['presets' => $presets, 'preset' => $preset, 'selCampaigns' => $ids('campaign'), 'selAdsets' => $ids('adset')];
                $bd = collect(Catalog::META_ROW_BREAKDOWNS)->collapse()->has((string) $r->query('bd')) ? (string) $r->query('bd') : null;
                if ($bd) {   // Breakdown: each row split by time or delivery, shown under it
                    $data['breakdown'] = $bd;
                    $data['rowBreakdown'] = self::attempt(fn () => AccountData::rowBreakdown($account, $level, $bd, $p), $e) ?? [];
                    $data['breakdownError'] = $e ?? null;
                }
                if ($level === 'campaigns' && in_array((string) $r->query('show'), ['', 'drafts'], true) && ! $r->query('f')) {   // New campaigns saved in the CRM, as "In draft" rows
                    $data['draftRows'] = AdCampaignDraft::where('ad_connection_id', $account->id)->latest('updated_at')->get()
                        ->filter(fn ($d) => ! $r->query('q') || str_contains(mb_strtolower($d->name), mb_strtolower((string) $r->query('q'))))->values();
                }
                $campaign = null;   // read the whole account once (cached), then narrow down here
            }
            $data += ['level' => $level, 'spec' => $spec];
            $rows = self::attempt(fn () => AccountData::rows($account, $level, $p, ! empty($spec['filter']) ? $campaign : null), $error) ?? [];
            if (! empty($spec['manager'])) {
                $data['selAdsets'] && $level === 'ads' && $rows = array_values(array_filter($rows, fn ($x) => in_array($x['adset_id'] ?? '', $data['selAdsets'], true)));
                $data['selCampaigns'] && $level !== 'campaigns' && $rows = array_values(array_filter($rows, fn ($x) => in_array($x['campaign_id'] ?? '', $data['selCampaigns'], true)));
                $opts = fn (string $k) => collect($rows)->pluck($k)->filter(fn ($v) => is_string($v) && $v !== '' && $v !== '—')->unique()->sort()->values()->all();
                $data['filterOptions'] = ['objective' => $opts('objective'), 'budget_type' => $opts('budget_type'), 'bid' => $opts('bid')];
                $r->query('show') === 'drafts' && $rows = [];   // the Drafts chip: only the CRM drafts
            }
            if (! empty($spec['chips'])) {   // Assets: chips by asset type, with how many of each
                $data['chipCounts'] = collect($rows)->countBy('chip')->all();
                $data['chipLabels'] = \App\Services\Ads\GoogleAdsTargeting::CHIP_LABELS;   // the chips, in Google Ads' order
                ($chip = $r->query('type')) && $rows = array_values(array_filter($rows, fn ($x) => ($x['chip'] ?? '') === $chip));
            }
            if ($r->query('export') === 'csv' && ! $error) {
                return $this->csv($account, $level, $spec['columns'], $this->filter($r, $rows), $p);
            }
            $data += $this->table($r, $rows, $spec['columns']);
            if ($campaign && ($cp = collect(self::attempt(fn () => AccountData::campaigns($account, $p), $e) ?? [])->firstWhere('id', $campaign))) {
                $data['campaignName'] = $cp['name'];
            }
            $adds = in_array('add', $spec['actions'] ?? [], true);
            in_array($level, ['keywords', 'negative_keywords', 'url_exclusions', 'audience_segments', 'audience_exclusions'], true) && $adds
                && $data['adGroups'] = self::attempt(fn () => AccountData::adGroupChoices($account, $campaign), $e) ?? [];
            $level === 'negative_keywords' && $adds && $data['negativeLists'] = self::attempt(fn () => $account->remember('negative-lists', fn () => \App\Services\Ads\GoogleAdsTargeting::negativeLists($account)), $e) ?? [];
            if (($level === 'ad_groups' && in_array('create', $spec['actions'] ?? [], true)) || ($adds && $level !== 'keywords')) {   // campaigns to add to
                $data['campaignChoices'] = collect(self::attempt(fn () => AccountData::campaigns($account, $p), $e) ?? [])
                    ->filter(fn ($x) => $level !== 'ad_groups' || strtolower($x['type'] ?? '') === 'search')->pluck('name', 'id')->all();
            }
            $adds && in_array($level, ['audience_segments', 'audience_exclusions'], true)
                && $data['userLists'] = collect(self::attempt(fn () => AccountData::rows($account, 'audiences', $p), $e) ?? [])->pluck('name', 'id')->all();
        }

        return response()->json($this->serialize($data + ['error' => $error, 'fetchedAt' => AccountData::$fetchedAt, 'accounts' => $this->switcher()]));
    }

    /** A campaign's own page: its settings, daily chart and its ad groups / ad sets. */
    public function campaign(Request $r, int $account, string $id)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->ready(), 404);
        $p = $this->period($r);
        $error = null;
        $cp = collect(self::attempt(fn () => AccountData::campaigns($account, $p), $error) ?? [])->firstWhere('id', $id);
        if (! $cp && ! $error) {
            abort(404);
        }
        $sections = Catalog::sections($account->provider);
        $child = $account->provider === 'meta' ? 'ad_sets' : 'ad_groups';
        $data = ['c' => $account, 'section' => 'campaigns', 'sections' => $sections, 'p' => $p, 'cp' => $cp, 'child' => $child, 'campaignId' => $id];
        if ($cp) {
            $data += $this->overviewData($account, $p, $id, $error);
            $rows = self::attempt(fn () => AccountData::rows($account, $child, $p, $id), $e) ?? [];
            $data += $this->table($r, $rows, Catalog::level($account->provider, $child)['columns']) + ['childError' => $e ?? null];
        }

        return response()->json($this->serialize($data + ['error' => $error, 'fetchedAt' => AccountData::$fetchedAt, 'accounts' => $this->switcher()]));
    }

    /**
     * The blocks of Meta's Ads Manager home, over its fixed windows (last 7 days; 14 for creative insights) whatever range the page shows:
     * latest results, campaign trends, ad creative insights, opportunity score with recommendations, and setup tasks. Each part fails on its own.
     */
    private function metaHome(Request $r, AdConnection $c): array
    {
        $tz = Period::TIMEZONE;
        $week = Period::last(7, $tz);
        $part = function (callable $fn) {
            $e = null;
            $v = self::attempt($fn, $e);

            return ['data' => $v, 'error' => $e];
        };
        $now = self::attempt(fn () => AccountData::overview($c, $week), $e)['totals'] ?? null;

        return [
            'week' => $week,
            'latest' => ['now' => $now, 'before' => $now ? (self::attempt(fn () => AccountData::overview($c, $week->previous()), $e)['totals'] ?? null) : null],
            'trends' => $part(fn () => AccountData::metaHome($c, 'trends', $week)),
            'creative' => $part(fn () => AccountData::metaHome($c, 'creative', Period::last(14, $tz))),
            'recommendations' => $part(fn () => AccountData::metaHome($c, 'recommendations')),
            'events' => $part(fn () => AccountData::metaHome($c, 'events')),
            'account' => $part(fn () => AccountData::metaHome($c, 'account')),
        ];
    }

    /**
     * The account's lead-form leads submitted in the period (newest first), each with its campaign, ad set and ad. $needAds: also place
     * leads stored before ad ids were kept, by their ad's name ($ads: the account's ads when already read).
     */
    private function attributedLeads(AdConnection $c, Period $p, bool $needAds, ?array $ads = null): \Illuminate\Support\Collection
    {
        $leads = AdLead::where('ad_connection_id', $c->id)->where('is_test', false)
            ->whereBetween('submitted_at', [$p->from->startOfDay()->utc(), $p->to->endOfDay()->utc()])->latest('submitted_at')->limit(5000)->get();
        $needAds && $ads === null && $leads->contains(fn ($l) => empty($l->info['ad_id'])) && $ads = self::attempt(fn () => AccountData::rows($c, 'ads', $p), $e);

        return AdLeads::attribute($leads, $needAds ? ($ads ?? []) : []);
    }

    /**
     * Ads Manager's leads window: click the Results of a lead campaign, ad set or ad to see its lead-form leads for the period, and download
     * them (CSV). ?campaign= | ?adset= | ?ad= names the row; the window's body is fetched into a dialog on the table.
     */
    public function leads(Request $r, int $account)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->ready(), 404);
        $p = $this->period($r);
        $data = $this->leadsData($r, $account, $p);
        if ($r->query('export') === 'csv') {
            return $this->leadsCsv($account, $data['leadList'], $p);
        }
        $rows = $data['leadRows'];
        $rows->setCollection($rows->getCollection()->map(fn ($x) => ['lead' => self::adLeadJson($x['lead'])] + array_diff_key($x, ['lead' => 1])));

        return response()->json($this->serialize(array_diff_key($data, ['leadList' => 1]) + ['p' => $p, 'title' => mb_substr((string) $r->query('name'), 0, 200)]));
    }

    /** How far back "Import existing leads" can look: Meta keeps lead-form leads for 90 days. */
    private const HISTORY_DAYS = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];

    /** The platform's lead-form leads of the last $days days, read once per 10 minutes (the import page and its form share them). */
    private function history(AdConnection $c, int $days): array
    {
        return $c->remember("lead-history:$days", function () use ($c, $days) {
            $since = now()->subDays($days)->startOfDay();
            if ($c->provider === 'meta') {
                $seen = [];

                return \App\Services\Ads\Meta::leads($c, $since, $seen);
            }

            return \App\Services\Ads\GoogleAds::leadSubmissions($c, $since);
        }, 600);
    }

    /**
     * Import existing leads: the account's lead-form leads from before it was connected (or any that were missed), each marked new, already
     * in Leads, a duplicate or not added. Tick the ones to bring in. New leads keep arriving by themselves.
     */
    public function importLeads(Request $r, int $account)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        if ($account->ready() && $account->provider === 'microsoft') {   // Microsoft's API has no way to read lead-form leads: a CSV export from Microsoft Advertising instead
            return response()->json(['csv' => true, 'c' => self::connectionJson($account)]);
        }
        abort_unless($account->ready() && in_array($account->provider, ['meta', 'google'], true), 404);
        if ($r->boolean('refresh')) {   // read the platform again
            $account->flush();
        }
        $days = array_key_exists($r->integer('days'), self::HISTORY_DAYS) ? $r->integer('days') : 30;
        $error = null;
        $rows = self::attempt(fn () => $this->history($account, $days), $error) ?? [];
        $known = AdLead::where('provider', $account->provider)->whereIn('external_id', array_column($rows, 'id'))->get()->keyBy('external_id');
        $rows = array_map(fn ($l) => $l + ['stored' => $known[$l['id']] ?? null, 'who' => AdLeads::person((new AdLead)->forceFill(['answers' => $l['answers'] ?? []]))], $rows);
        $campaigns = collect($rows)->filter(fn ($l) => ! empty($l['info']['campaign_id']))->mapWithKeys(fn ($l) => [$l['info']['campaign_id'] => $l['info']['campaign'] ?? $l['info']['campaign_id']])->sort()->all();
        $q = mb_strtolower(trim((string) $r->query('q')));
        $show = in_array($r->query('show'), ['new', 'all'], true) ? $r->query('show') : 'new';
        $list = array_values(array_filter($rows, fn ($l) => (! $r->query('campaign') || ($l['info']['campaign_id'] ?? '') === (string) $r->query('campaign'))
            && ($show === 'all' || ! $l['stored'] || (! $l['stored']->lead_id && ! $l['stored']->duplicate_of && ! $l['stored']->is_test))
            && ($q === '' || str_contains(mb_strtolower(collect($l['answers'])->pluck('value')->implode(' ').' '.($l['info']['campaign'] ?? '').' '.($l['info']['ad'] ?? '')), $q))));

        return response()->json($this->serialize([
            'c' => $account, 'section' => 'settings', 'p' => $this->period($r), 'error' => $error,
                        'days' => $days, 'dayOptions' => self::HISTORY_DAYS, 'rows' => $list, 'total' => count($rows), 'campaigns' => $campaigns, 'show' => $show,
            'newCount' => count(array_filter($rows, fn ($l) => ! $l['stored'])),
        ]));
    }

    /** Adds the ticked leads (or every new one) to Leads, with the usual rules: same person from the same ad is skipped as a duplicate. */
    public function storeImportLeads(Request $r, int $account)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->ready() && in_array($account->provider, ['meta', 'google'], true), 404);
        $d = $r->validate(['days' => 'required|integer', 'ids' => 'array|max:2000', 'ids.*' => 'string|max:120', 'all_new' => 'nullable|boolean'],
            ['ids.array' => 'Tick at least one lead.']);
        $days = array_key_exists((int) $d['days'], self::HISTORY_DAYS) ? (int) $d['days'] : 30;
        $rows = collect(self::attempt(fn () => $this->history($account, $days), $error) ?? []);
        if ($error) {
            return $this->back()->withErrors(['ads' => $account->label()." did not answer: $error"]);
        }
        $known = AdLead::where('provider', $account->provider)->whereIn('external_id', $rows->pluck('id'))->pluck('external_id')->all();
        $pick = ! empty($d['all_new']) ? $rows->reject(fn ($l) => in_array($l['id'], $known, true)) : $rows->whereIn('id', $d['ids'] ?? []);
        if ($pick->isEmpty()) {
            return $this->back()->withErrors(['ads' => 'Tick at least one lead to import.']);
        }
        $siblings = $account->provider === 'meta'
            ? AdConnection::withoutGlobalScopes()->where('portal_user_id', $account->portal_user_id)->where('provider', 'meta')->where('status', 'active')->whereNotNull('external_account_id')->get() : collect();
        $added = $dupes = 0;
        $failed = [];
        foreach ($pick as $l) {
            $owner = $account->provider === 'meta' ? AdLeads::metaOwner($siblings, $account, $l['info']) : $account;
            $al = AdLeads::receive($owner, $l['id'], $l['answers'], $l['info'], $l['at']);
            $al->wasRecentlyCreated || $al->lead_id || $al->duplicate_of || AdLeads::import($al);   // stored earlier but not added (e.g. no owner then): try again
            $al->refresh();
            $who = AdLeads::person($al);
            $al->lead_id ? $added++ : ($al->duplicate_of ? $dupes++ : $failed[] = ($who['name'] ?? $who['email'] ?? 'Lead '.$l['id']).': '.$al->error);
        }
        $this->audit($account, 'ads_import_leads', ['picked' => $pick->count(), 'added' => $added, 'duplicates' => $dupes, 'failed' => count($failed)]);
        $res = $this->back();
        $added && $res = $res->with('ok', "$added ".($added === 1 ? 'lead' : 'leads').' added to Leads.'.($dupes ? " $dupes skipped: the same person already came from the same ad." : ''));
        ! $added && $dupes && $res = $res->with('ok', "Nothing new: $dupes skipped because the same person already came from the same ad.");
        $failed && $res = $res->withErrors(['ads' => count($failed).' could not be added. '.implode(' · ', array_slice($failed, 0, 5)).(count($failed) > 5 ? ' …' : '')]);

        return $res;
    }

    /**
     * Microsoft Advertising leads from a CSV file (Microsoft Advertising > Tools > Lead forms > download). Each row is read like a webhook
     * lead (AdLeads::parseLoose): headers become fields, and the lead id, or the whole row when there is none, keeps an upload of the same
     * file from adding anyone twice. The usual duplicate rules apply.
     */
    public function importLeadsCsv(Request $r, int $account)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->ready() && $account->provider === 'microsoft', 404);
        $r->validate(['file' => 'required|file|max:5120|mimes:csv,txt'], ['file.required' => 'Choose the CSV file with the leads.', 'file.mimes' => 'Upload a CSV file (.csv).', 'file.max' => 'The file can be up to 5 MB.']);
        $rows = self::csvRows($r->file('file')->getRealPath(), 5000);
        if (count($rows) < 1) {
            return $this->back()->withErrors(['ads' => 'No leads found in the file. It needs a header row (Email, Phone, Name and so on) and one lead per line.']);
        }
        $added = $dupes = $known = $empty = 0;
        $failed = [];
        foreach ($rows as $i => $row) {
            $parsed = AdLeads::parseLoose($row);
            if (! $parsed) {
                $empty++;

                continue;
            }
            $at = $parsed['at'] && strtotime($parsed['at']) !== false ? $parsed['at'] : null;
            $al = AdLeads::receive($account, $parsed['id'], $parsed['answers'], $parsed['info'] + ['source' => 'csv'], $at, $parsed['test']);
            if (! $al->wasRecentlyCreated) {
                $known++;

                continue;
            }
            $al->refresh();
            $who = AdLeads::person($al);
            $al->lead_id ? $added++ : ($al->duplicate_of ? $dupes++ : ($al->is_test ? null : $failed[] = ($who['name'] ?? $who['email'] ?? 'Row '.($i + 2)).': '.$al->error));
        }
        $this->audit($account, 'ads_import_leads_csv', ['rows' => count($rows), 'added' => $added, 'duplicates' => $dupes, 'already' => $known, 'failed' => count($failed)]);
        $parts = array_filter([$added ? "$added ".($added === 1 ? 'lead' : 'leads').' added to Leads.' : null, $dupes ? "$dupes skipped: the same person already came from the same campaign." : null,
            $known ? "$known already imported before." : null, $empty ? "$empty empty ".($empty === 1 ? 'row' : 'rows').' skipped.' : null]);
        $res = $this->back()->with('ok', $parts ? implode(' ', $parts) : 'Nothing new in this file.');
        $failed && $res = $res->withErrors(['ads' => count($failed).' could not be added. '.implode(' · ', array_slice($failed, 0, 5)).(count($failed) > 5 ? ' …' : '')]);

        return $res;
    }

    /**
     * A CSV file as rows keyed by header, at most $max rows. Comma, semicolon or tab, found from the header line; a UTF-8 or UTF-16 byte order
     * mark is handled (spreadsheet exports). Headers become "LeadId", "SubmitTime", "PhoneNumber" so AdLeads::parseLoose recognises them.
     *
     * @return array<int, array<string, string>>
     */
    private static function csvRows(string $path, int $max): array
    {
        $raw = (string) file_get_contents($path);
        if (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', str_starts_with($raw, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
        }
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        mb_check_encoding($raw, 'UTF-8') || $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        $h = fopen('php://temp', 'r+');
        fwrite($h, $raw);
        rewind($h);
        $first = strtok($raw, "\n") ?: '';
        $sep = collect([',', ';', "\t"])->sortByDesc(fn ($s) => substr_count($first, $s))->first();
        $head = null;
        $out = [];
        while (($line = fgetcsv($h, 0, $sep, '"', '')) !== false && count($out) < $max) {
            if ($line === [null] || ! array_filter($line, fn ($v) => trim((string) $v) !== '')) {
                continue;
            }
            if ($head === null) {
                $head = array_map(fn ($x) => implode('', array_map(fn ($w) => ucfirst(strtolower($w)), preg_split('/[\s_\-]+/', trim((string) $x)) ?: [])) ?: 'Column', $line);

                continue;
            }
            $row = [];
            foreach ($head as $i => $k) {
                $v = trim((string) ($line[$i] ?? ''));
                $v !== '' && ! isset($row[$k]) && $row[$k] = mb_substr($v, 0, 2000);
            }
            $row && $out[] = $row;
        }
        fclose($h);

        return $out;
    }

    /**
     * Google lead forms
     *
     * The account's Google Ads lead forms and whether each already sends its leads to the CRM. Asked right after a
     * Google Ads account is connected, so the person can choose to connect the forms that do not yet.
     */
    public function leadForms(int $account)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->ready() && $account->provider === 'google', 404);
        $forms = self::attempt(fn () => $account->remember('lead-delivery', fn () => \App\Services\Ads\GoogleAds::leadForms($account), 600), $error);
        if ($error) {
            return $this->fail($account->label()." did not answer: $error");
        }

        return response()->json([
            'account' => $account->display(),
            'forms' => array_map(fn ($f) => ['name' => $f['name'], 'connected' => (bool) $f['connected']], $forms ?? []),
        ]);
    }

    /** Turns on instant lead delivery: Meta pages subscribed to the leadgen webhook; Google lead forms given this account's webhook. */
    public function leadDelivery(Request $r, int $account)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->ready() && in_array($account->provider, ['meta', 'google'], true), 404);
        $res = self::attempt(fn () => $account->provider === 'meta' ? \App\Services\Ads\Meta::subscribeLeadPages($account) : \App\Services\Ads\GoogleAds::connectLeadForms($account), $error);
        $account->flush();
        $this->audit($account, 'ads_lead_delivery', ['done' => $res['done'] ?? 0, 'failed' => count($res['failed'] ?? [])]);
        if ($error) {
            return $this->back()->withErrors(['ads' => $account->label()." did not answer: $error"]);
        }
        $what = $account->provider === 'meta' ? ['page', 'pages'] : ['lead form', 'lead forms'];
        $out = $this->back();
        ($res['done'] || ! $res['failed']) && $out = $out->with('ok', $res['done'] ? "Instant lead delivery is on for {$res['done']} ".$what[$res['done'] === 1 ? 0 : 1].'.' : 'Every '.$what[0].' already sends its leads to the CRM.');
        $res['failed'] && $out = $out->withErrors(['ads' => 'Not turned on for '.collect($res['failed'])->map(fn ($why, $n) => "$n ($why)")->implode(', ').'.']);

        return $out;
    }

    /** The leads window's list: the period's leads of one campaign, ad set or ad, with search and whether they are in Leads yet. */
    private function leadsData(Request $r, AdConnection $c, Period $p): array
    {
        $all = $this->attributedLeads($c, $p, true);
        $id = fn (string $k) => preg_match('/^\d+$/', (string) $r->query($k)) ? (string) $r->query($k) : null;
        $sel = ['campaign_id' => $id('campaign'), 'adset_id' => $id('adset'), 'ad_id' => $id('ad')];
        $opts = fn (string $k, string $name) => $all->filter(fn ($x) => $x[$k])->mapWithKeys(fn ($x) => [$x[$k] => $x[$name] ?: $x[$k]])->sort()->all();
        $q = mb_strtolower(trim((string) $r->query('q')));
        $st = (string) $r->query('status');
        $list = $all->filter(fn ($x) => collect($sel)->every(fn ($v, $k) => ! $v || $x[$k] === $v)
            && ($q === '' || str_contains(mb_strtolower(collect($x['lead']->answers)->pluck('value')->implode(' ')), $q))
            && match ($st) { 'in' => (bool) $x['lead']->lead_id, 'not' => ! $x['lead']->lead_id, default => true })->values();
        $page = max(1, (int) $r->query('page', 1));

        return [
            'leadList' => $list, 'leadSel' => $sel, 'leadAll' => $all->count(),
            'leadFilters' => ['campaign' => $opts('campaign_id', 'campaign'), 'adset' => $opts('adset_id', 'adset'), 'ad' => $opts('ad_id', 'ad')],
            'leadRows' => new LengthAwarePaginator($list->slice(($page - 1) * 50, 50)->values(), $list->count(), 50, $page, ['path' => $r->url(), 'query' => $r->except('page')]),
        ];
    }

    /** Text a spreadsheet would run as a formula is quoted. Phone numbers (+971 50…) stay as they are. */
    private static function csvCell(mixed $v): mixed
    {
        return is_string($v) && preg_match('/^\s*[=+\-@]/', $v) && ! preg_match('/^[+\-]?[\d\s().\-]+$/', $v) ? "'".$v : $v;
    }

    private function leadsCsv(AdConnection $c, \Illuminate\Support\Collection $list, Period $p)
    {
        $tz = Period::TIMEZONE;

        return response()->streamDownload(function () use ($list, $tz) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Submitted', 'Name', 'Email', 'Phone', 'Campaign', 'Ad set', 'Ad', 'Form', 'In the CRM', 'Answers']);
            foreach ($list as $x) {
                $l = $x['lead'];
                $who = AdLeads::person($l);
                fputcsv($out, array_map(self::csvCell(...), [$l->submitted_at?->copy()->setTimezone($tz)->format('Y-m-d H:i'), $who['name'], $who['email'], $who['phone'], $x['campaign'], $x['adset'], $x['ad'],
                    $l->info['form'] ?? '', $l->lead_id ? 'Yes' : 'No'.($l->error ? ' ('.$l->error.')' : ''), str_replace("\n", ' | ', $l->answerLines())]));
            }
            fclose($out);
        }, 'leads-'.\Illuminate\Support\Str::slug($c->name).'-'.$p->from->toDateString().'-'.$p->to->toDateString().'.csv', ['Content-Type' => 'text/csv']);
    }

    /** Microsoft Advertising's Overview cards: top keywords and search terms. Each part fails on its own. */
    private function msHome(AdConnection $c, Period $p): array
    {
        $part = function (callable $fn) {
            $e = null;
            $v = self::attempt($fn, $e);

            return ['data' => $v ?? [], 'error' => $e];
        };
        $top = fn (array $rows) => collect($rows)->sortByDesc(fn ($x) => [$x['clicks'] ?? 0, $x['impressions'] ?? 0])->take(6)->values()->all();

        return [
            'keywords' => $part(fn () => $top(AccountData::rows($c, 'keywords', $p))),
            'search_terms' => $part(fn () => $top(AccountData::breakdown($c, 'search_terms', $p))),
            'recommendations' => $part(fn () => AccountData::rows($c, 'recommendations', $p)),
            'competition' => $part(fn () => array_slice(AccountData::rows($c, 'competition', $p), 0, 6)),
            'changes' => $part(fn () => array_slice(AccountData::rows($c, 'change_history', $p), 0, 6)),
        ];
    }

    /** KPI totals with the previous period, the daily series and the overview's breakdowns. Each part fails on its own. */
    private function overviewData(AdConnection $c, Period $p, ?string $campaign, ?string &$error, bool $extras = true): array
    {
        $o = self::attempt(fn () => AccountData::overview($c, $p, $campaign), $error);
        $prev = $o ? self::attempt(fn () => AccountData::overview($c, $p->previous(), $campaign), $e) : null;
        $out = ['overview' => $o, 'previous' => $prev['totals'] ?? null, 'prevSeries' => $prev['series'] ?? null, 'breakdowns' => [], 'topCampaigns' => []];
        if ($o && ! $campaign && $extras) {   // top campaigns, breakdowns and leads count: the Overview tab only
            $out['topCampaigns'] = collect(self::attempt(fn () => AccountData::campaigns($c, $p), $e) ?? [])->sortByDesc(fn ($x) => [$x['cost'] ?? 0, $x['impressions'] ?? 0])->take(8)->values()->all();
            foreach (Catalog::OVERVIEW_BREAKDOWNS[$c->provider] as $dim) {
                $e = null;
                $rows = self::attempt(fn () => AccountData::breakdown($c, $dim, $p), $e);
                $out['breakdowns'][$dim] = ['rows' => $rows ?? [], 'error' => $e, 'label' => Catalog::REPORTS[$c->provider][$dim][0]];
            }
            $c->provider === 'microsoft' && $out['msHome'] = $this->msHome($c, $p);
            $out['leadsIn'] = AdLead::where('ad_connection_id', $c->id)->where('is_test', false)
                ->whereBetween('submitted_at', [$p->from->startOfDay()->utc(), $p->to->endOfDay()->utc()])->count();
        }

        return $out;
    }

    private function reportData(Request $r, AdConnection $c, Period $p, ?string &$error): array
    {
        $reports = Catalog::REPORTS[$c->provider];
        $key = array_key_exists((string) $r->query('report'), $reports) ? (string) $r->query('report') : 'daily';
        [$label, $kind] = $reports[$key];
        $out = ['reports' => $reports, 'reportKey' => $key, 'reportLabel' => $label, 'kind' => $kind];
        if ($kind === 'daily') {
            $o = self::attempt(fn () => AccountData::overview($c, $p), $error);
            $prev = $o ? self::attempt(fn () => AccountData::overview($c, $p->previous()), $e) : null;
            $rows = collect($o['series'] ?? [])->map(fn ($m, $d) => ['date' => $d] + Metrics::derive($m))->values()->all();
            $columns = ['date', ...Catalog::CHART[$c->provider], 'ctr', $c->provider === 'meta' ? 'cpm' : 'cpc'];

            return $out + ['rows' => $rows, 'columns' => $columns, 'totals' => $o['totals'] ?? null, 'previous' => $prev['totals'] ?? null, 'series' => $o['series'] ?? [], 'prevSeries' => $prev['series'] ?? null];
        }
        if ($kind === 'section') {
            $rows = self::attempt(fn () => AccountData::rows($c, $key, $p), $error) ?? [];

            return $out + ['rows' => $this->filter($r, $rows), 'columns' => Catalog::level($c->provider, $key)['columns']];
        }
        $rows = self::attempt(fn () => AccountData::breakdown($c, $key, $p), $error) ?? [];
        $columns = ['label', ...(in_array($key, ['search_terms'], true) ? ['campaign', 'ad_group'] : []), ...Catalog::breakdownColumns($c->provider, $key)];

        return $out + ['rows' => $rows, 'columns' => $columns];
    }

    /** ?q= text search, ?status=active|paused. */
    private function filter(Request $r, array $rows): array
    {
        $q = mb_strtolower(trim((string) $r->query('q')));
        $st = $r->query('status');
        $show = $r->query('show');   // Meta's quick filters: Had delivery, Active, Off, With issues, In review
        $f = array_filter((array) $r->query('f', []), fn ($v) => is_string($v) && $v !== '');   // Meta's Filters menu: objective, budget_type, bid, spent, results

        return array_values(array_filter($rows, fn ($x) => ($q === '' || str_contains(mb_strtolower(($x['name'] ?? '').' '.($x['campaign'] ?? '').' '.($x['ad_group'] ?? '').' '.($x['keyword'] ?? '').' '.($x['id'] ?? '')), $q))
            && ($st === 'active' ? ! empty($x['active']) : ($st === 'paused' ? empty($x['active']) : true))
            && match ($show) {
                'delivered' => (float) ($x['impressions'] ?? 0) > 0, 'active' => ($x['state'] ?? (empty($x['active']) ? 'off' : 'active')) === 'active',
                'off', 'issues', 'review' => ($x['state'] ?? (empty($x['active']) ? 'off' : 'active')) === $show, default => true,
            }
            && (! isset($f['objective']) || ($x['objective'] ?? '') === $f['objective'])
            && (! isset($f['budget_type']) || ($x['budget_type'] ?? '') === $f['budget_type'])
            && (! isset($f['bid']) || ($x['bid'] ?? '') === $f['bid'])
            && (! isset($f['spent']) || (float) ($x['cost'] ?? 0) > 0)
            && (! isset($f['results']) || (float) ($x['results'] ?? 0) > 0)));
    }

    /** Filtered, sorted (?sort=column&dir=asc|desc) and paginated rows, with the totals of all filtered rows. */
    private function table(Request $r, array $rows, array $columns): array
    {
        $rows = $this->filter($r, $rows);
        $sort = in_array($r->query('sort'), $columns, true) ? $r->query('sort') : (in_array('cost', $columns, true) ? 'cost' : null);
        $dir = $r->query('dir') === 'asc' ? 'asc' : 'desc';
        if ($sort) {
            usort($rows, function ($a, $b) use ($sort, $dir) {
                $x = $a[$sort] ?? null;
                $y = $b[$sort] ?? null;
                $cmp = is_numeric($x) || is_numeric($y) ? ((float) $x <=> (float) $y) : strnatcasecmp((string) $x, (string) $y);

                return $dir === 'asc' ? $cmp : -$cmp;
            });
        }
        $page = max(1, (int) $r->query('page', 1));
        $per = in_array((int) $r->query('per_page'), [25, 50, 100, 200, 300, 500], true) ? (int) $r->query('per_page') : self::PER_PAGE;
        $pager = new LengthAwarePaginator(array_slice($rows, ($page - 1) * $per, $per), count($rows), $per, $page,
            ['path' => $r->url(), 'query' => $r->except('page')]);

        return ['rows' => $pager, 'columns' => $columns, 'sort' => $sort, 'dir' => $dir, 'totals' => array_key_exists('impressions', $rows[0] ?? []) ? Metrics::total($rows) : null];
    }

    /** The table as CSV: raw numbers (no thousands separators) so it opens cleanly in a spreadsheet. */
    private function csv(AdConnection $c, string $name, array $columns, array $rows, Period $p)
    {
        $columns = array_values(array_diff($columns, ['preview']));
        $file = \Illuminate\Support\Str::slug(AdConnection::SHORT[$c->provider].' '.$c->name.' '.$name.' '.$p->from->toDateString().' '.$p->to->toDateString()).'.csv';
        $this->audit($c, 'report_exported', ['report' => $name, 'from' => $p->from->toDateString(), 'to' => $p->to->toDateString()]);

        return response()->streamDownload(function () use ($columns, $rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_map(fn ($k) => Catalog::column($k)[0] ?: 'Name', $columns), ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($out, array_map(function ($k) use ($row) {
                    $v = $row[$k] ?? '';
                    $v = is_float($v) ? round($v, 4) : $v;

                    return self::csvCell($v);
                }, $columns), ',', '"', '');
            }
            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ----------------------------------------------------------------------------------------- changes (they go live on the platform)

    private function act(Request $r, AdConnection $c, callable $fn, string $ok, string $action, array $audit, ?string $to = null)
    {
        abort_unless($c->ready(), 404);
        self::attempt($fn, $error);
        if ($error) {
            return $this->back()->withErrors(['ads' => $error])->withInput();
        }
        $c->flush();   // next read comes from the platform, not the cache
        $this->audit($c, $action, $audit);

        return $this->back()->with('ok', $ok)->with($to ? ['to' => $to] : []);
    }

    /** Levels that can be paused per platform, with the id shape each uses. */
    private function level(AdConnection $c, string $level, string $id, string $action): void
    {
        $actions = Catalog::level($c->provider, $level)['actions'] ?? [];
        abort_unless(in_array($action, $actions, true), 404);
        abort_unless(preg_match($level === 'campaigns' ? '/^\d+$/' : '/^\d+(~\d+)?(~[A-Za-z]+)?$/', $id), 404);
    }

    public function status(Request $r, int $account, string $level, string $id)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        $this->level($account, $level, $id, 'status');
        $d = $r->validate(['active' => 'required|boolean', 'name' => 'nullable|string|max:255']);
        $what = ($d['name'] ?? null) ?: 'It';

        return $this->act($r, $account, fn () => $account->svc()::setStatus($account, $id, (bool) $d['active'], $level),
            $what.($d['active'] ? ' is running.' : ' is paused.'), $level === 'campaigns' ? ($d['active'] ? 'campaign_enabled' : 'campaign_paused') : 'ads_status_changed',
            ['level' => $level, 'id' => $id, 'name' => $d['name'] ?? null, 'active' => (bool) $d['active'], ...($level === 'campaigns' ? ['campaign_id' => $id, 'campaign' => $d['name'] ?? null] : [])]);
    }

    public function budget(Request $r, int $account, string $level, string $id)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        $this->level($account, $level, $id, 'budget');
        $d = $r->validate(['amount' => 'required|numeric|min:1|max:10000000', 'name' => 'nullable|string|max:255', 'old' => 'nullable|numeric']);

        return $this->act($r, $account, fn () => $account->svc()::setBudget($account, $id, (float) $d['amount'], $level),
            'Daily budget of '.(($d['name'] ?? null) ?: 'the campaign').' is now '.number_format((float) $d['amount'], 2).' '.$account->currency.'.', 'campaign_budget',
            ['before' => ['daily_budget' => $d['old'] ?? null], 'level' => $level, 'campaign_id' => $id, 'campaign' => $d['name'] ?? null, 'daily_budget' => (float) $d['amount']]);
    }

    public function rename(Request $r, int $account, string $id)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        $this->level($account, 'campaigns', $id, 'rename');
        $d = $r->validate(['name' => 'required|string|max:255', 'old' => 'nullable|string|max:255']);

        return $this->act($r, $account, fn () => $account->svc()::rename($account, $id, trim($d['name'])), 'Campaign renamed to "'.trim($d['name']).'".', 'campaign_renamed',
            ['before' => ['name' => $d['old'] ?? null], 'campaign_id' => $id, 'name' => trim($d['name'])]);
    }

    /** Ads > Edit: the edit form of one ad with its current text from the platform (loaded into the edit dialog). */
    public function editAd(Request $r, int $account, string $id)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        $this->level($account, 'ads', $id, 'edit');
        $ad = self::attempt(fn () => $account->svc()::adText($account, $id), $error);

        return response()->json(['id' => $id, 'ad' => $ad, 'error' => $error, 'name' => (string) $r->query('name', ''), 'provider' => $account->provider]);
    }

    /** Saves an ad's new text on the platform. The platform reviews the ad again before it runs with the new text. */
    public function updateAd(Request $r, int $account, string $id)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        $this->level($account, 'ads', $id, 'edit');
        $clean = fn ($list) => array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) $list), 'strlen'));
        $r->merge(['headlines' => $clean($r->input('headlines')), 'descriptions' => $clean($r->input('descriptions'))]);
        $rules = $account->provider === 'meta'
            ? ['message' => 'required|string|max:2200', 'headline' => 'required|string|max:255', 'description' => 'nullable|string|max:255', 'link' => 'nullable|url:https,http|max:1000']
            : ['headlines' => 'required|array|min:3|max:15', 'headlines.*' => 'string|max:30|distinct:ignore_case', 'descriptions' => 'required|array|min:2|max:4', 'descriptions.*' => 'string|max:90|distinct:ignore_case',
                'final_url' => 'required|url:https,http|max:1000', 'path1' => 'nullable|string|max:15|regex:/^[^\s\/]*$/',
                'path2' => ['nullable', 'string', 'max:15', 'regex:/^[^\s\/]*$/', Rule::prohibitedIf(fn () => trim((string) $r->input('path1')) === '')]];
        $v = \Illuminate\Support\Facades\Validator::make($r->all(), $rules, [
            'headlines.min' => 'Add at least 3 headlines.', 'headlines.max' => 'Use at most 15 headlines.', 'headlines.*.max' => 'Each headline can have up to 30 characters.',
            'headlines.*.distinct' => 'Each headline must be different.', 'descriptions.min' => 'Add at least 2 descriptions.', 'descriptions.max' => 'Use at most 4 descriptions.',
            'descriptions.*.max' => 'Each description can have up to 90 characters.', 'descriptions.*.distinct' => 'Each description must be different.',
            'path1.regex' => 'Display path parts cannot contain spaces or slashes.', 'path2.regex' => 'Display path parts cannot contain spaces or slashes.',
            'path2.prohibited' => 'Fill in the first display path part before the second.', 'message.required' => 'Add the primary text.', 'headline.required' => 'Add a headline.',
        ]);
        if ($v->fails()) {   // shown above the table; the dialog opens again with what was typed
            return $this->back()->withErrors(['ads' => 'The ad was not saved: '.implode(' ', array_unique($v->errors()->all()))])->withInput();
        }
        $d = $v->validated();
        $name = mb_substr((string) $r->input('name', ''), 0, 255) ?: 'The ad';

        return $this->act($r, $account, fn () => $account->svc()::updateAd($account, $id, $d),
            "$name is updated. ".AdConnection::SHORT[$account->provider].' reviews the new text before it runs; until then the ad may show as under review.',
            'ad_text_updated', ['level' => 'ads', 'id' => $id, 'name' => $name] + array_map(fn ($x) => is_array($x) ? implode(' | ', $x) : $x, $d));
    }

    public function destroyCampaign(Request $r, int $account, string $id)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        $this->level($account, 'campaigns', $id, 'delete');
        $d = $r->validate(['name' => 'nullable|string|max:255', 'confirm' => 'accepted'], ['confirm.accepted' => 'Tick the box to confirm deleting the campaign.']);
        return $this->act($r, $account, fn () => $account->svc()::deleteCampaign($account, $id), '"'.($d['name'] ?? 'The campaign').'" is deleted.', 'campaign_deleted',
            ['campaign_id' => $id, 'campaign' => $d['name'] ?? null], 'campaigns');
    }

    public function storeAdGroup(Request $r, int $account)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        $level = 'ad_groups';
        abort_unless(in_array('create', Catalog::level($account->provider, $level)['actions'] ?? [], true), 404);
        $d = $r->validate(['campaign_id' => 'required|regex:/^\d+$/', 'name' => 'required|string|max:255', 'bid' => 'nullable|numeric|min:0.01|max:100000', 'active' => 'nullable|boolean']);
        $d['active'] = (bool) ($d['active'] ?? false);

        return $this->act($r, $account, fn () => $account->svc()::createAdGroup($account, $d['campaign_id'], $d), 'Ad group "'.$d['name'].'" is created'.($d['active'] ? '.' : ', paused.'),
            'ad_group_created', ['campaign_id' => $d['campaign_id'], 'name' => $d['name']]);
    }

    public function storeKeywords(Request $r, int $account)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless(in_array('add', Catalog::level($account->provider, 'keywords')['actions'] ?? [], true), 404);
        $d = $r->validate(['ad_group_id' => 'required|regex:/^\d+$/', 'keywords' => 'required|string|max:5000', 'match' => ['required', Rule::in(['broad', 'phrase', 'exact'])]]);
        $words = array_slice(array_values(array_unique(array_filter(array_map(fn ($k) => mb_substr(trim($k), 0, 80), preg_split('/[\r\n,]+/', $d['keywords'])), 'strlen'))), 0, 100);
        $words || throw \Illuminate\Validation\ValidationException::withMessages(['keywords' => 'Add at least one keyword.']);

        return $this->act($r, $account, fn () => $account->svc()::addKeywords($account, $d['ad_group_id'], $words, $d['match']), count($words).' keyword(s) added.',
            'keywords_added', ['ad_group_id' => $d['ad_group_id'], 'keywords' => $words, 'match' => $d['match']]);
    }

    /**
     * Ticked rows + Edit: one change applied to every selected campaign, ad group / ad set, ad or keyword, one platform call each. What
     * worked is kept even when some rows fail; the message says which failed and why.
     */
    public function bulk(Request $r, int $account, string $level)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->ready(), 404);
        $allowed = Catalog::BULK[$account->provider][$level] ?? abort(404);
        $d = $r->validate([
            'ids' => 'required|array|min:1|max:200', 'ids.*' => ['string', 'max:120', 'regex:'.($level === 'campaigns' ? '/^\d+$/' : '/^[A-Za-z0-9_~]+$/')],   // services rebuild resource names from the parts
            'action' => ['required', Rule::in($allowed)],
            'budget_mode' => 'required_if:action,budget|nullable|in:set,up,down', 'budget_value' => 'required_if:action,budget|nullable|numeric|min:0.01|max:10000000',
            'countries' => 'nullable|array|max:25', 'countries.*' => Rule::in(array_keys(AdCampaignController::COUNTRIES)),
            'languages' => 'nullable|array', 'languages.*' => Rule::in(array_keys(Catalog::LANGUAGES)),
            'bid_strategy' => ['required_if:action,bid_strategy', 'nullable', Rule::in(array_keys(Catalog::BID_STRATEGIES))],
            'tracking' => ['nullable', 'string', 'max:2048', 'regex:/^(https?:\/\/|\{lpurl\})/i'],
        ], ['ids.required' => 'Tick at least one row.', 'tracking.regex' => 'A tracking template starts with http(s):// or {lpurl}.']);
        $svc = $account->svc();
        $rows = collect(self::attempt(fn () => AccountData::rows($account, $level, Period::preset('30', Period::TIMEZONE)), $e) ?? [])->keyBy('id');
        $done = 0;
        $failed = [];
        foreach (array_unique($d['ids']) as $id) {
            $row = $rows->get($id);
            $name = $row['name'] ?? $id;
            self::attempt(function () use ($svc, $account, $level, $id, $d, $row) {
                match ($d['action']) {
                    'enable', 'pause' => $svc::setStatus($account, $id, $d['action'] === 'enable', $level),
                    'remove' => $svc::remove($account, $level, $id),
                    'duplicate' => $svc::duplicate($account, $level, $id),
                    'budget' => $svc::setBudget($account, $id, $this->newBudget($row, $d), $level),
                    'locations' => $svc::setLocations($account, $id, $d['countries'] ?? []),
                    'languages' => $svc::setLanguages($account, $id, $d['languages'] ?? []),
                    'bid_strategy' => $svc::setBidStrategy($account, $id, $d['bid_strategy']),
                    'tracking' => $svc::setTracking($account, $id, trim((string) ($d['tracking'] ?? ''))),
                };
            }, $error);
            $error ? $failed[] = "$name: $error" : $done++;
            $error = null;
        }
        $account->flush();
        $label = Catalog::BULK_ACTIONS[$d['action']];
        $this->audit($account, 'ads_bulk_change', ['level' => $level, 'action' => $d['action'], 'ids' => $d['ids'], 'done' => $done, 'failed' => count($failed)]
            + array_intersect_key($d, array_flip(['budget_mode', 'budget_value', 'countries', 'languages', 'bid_strategy', 'tracking'])));
        $total = count(array_unique($d['ids']));
        $res = $this->back();
        $done && $res = $res->with('ok', "$label: done for $done of $total.");
        $failed && $res = $res->withErrors(['ads' => ($done ? count($failed).' could not be changed. ' : "$label did not work. ").implode(' · ', array_slice($failed, 0, 5)).(count($failed) > 5 ? ' …' : '')]);

        return $res;
    }

    /**
     * The "add" dialogs of Keywords (negative keywords, URL rules), Locations, Ad schedule, Audiences and Assets. One platform request per
     * campaign; the message lists any campaign that refused.
     */
    public function add(Request $r, int $account, string $level)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->ready() && in_array('add', Catalog::level($account->provider, $level)['actions'] ?? [], true) && $level !== 'keywords', 404);
        $t = \App\Services\Ads\GoogleAdsTargeting::class;
        $campaigns = ['campaign_ids' => 'required|array|min:1|max:50', 'campaign_ids.*' => 'regex:/^\d+$/'];
        $lines = fn (string $v, int $max) => array_slice(array_values(array_unique(array_filter(array_map(fn ($k) => mb_substr(trim($k), 0, 80), preg_split('/[\r\n,]+/', $v)), 'strlen'))), 0, $max);
        [$d, $calls, $ok] = match ($level) {
            'negative_keywords' => (function () use ($r, $account, $t, $lines) {
                $d = $r->validate(['scope' => 'required|in:campaign,ad_group,list', 'target_id' => 'required|regex:/^\d+$/', 'keywords' => 'required|string|max:5000', 'match' => 'required|in:broad,phrase,exact'],
                    ['target_id.required' => 'Choose where the negative keywords go.']);
                $words = $lines($d['keywords'], 200) ?: throw \Illuminate\Validation\ValidationException::withMessages(['keywords' => 'Add at least one keyword.']);

                return [$d, [$d['target_id'] => fn () => $t::addNegativeKeywords($account, $d['scope'], $d['target_id'], $words, $d['match'])], count($words).' negative keyword(s) added.'];
            })(),
            'url_exclusions' => (function () use ($r, $account, $t) {   // as in Google Ads: on one campaign or one ad group
                $d = $r->validate(['scope' => 'required|in:campaign,ad_group', 'target_id' => 'required|regex:/^\d+$/', 'operator' => 'required|in:contains,equals', 'value' => 'required|string|max:1000'],
                    ['target_id.required' => 'Choose where the URL exclusion goes.']);

                return [$d, [$d['target_id'] => fn () => $t::addUrlRule($account, $d['scope'], $d['target_id'], $d['operator'], trim($d['value']), true)], 'URL exclusion added.'];
            })(),
            'locations', 'location_exclusions' => (function () use ($r, $account, $t, $level, $campaigns) {
                $d = $r->validate($campaigns + ['geo_ids' => 'required|array|min:1|max:50', 'geo_ids.*' => 'regex:/^\d+$/'], ['geo_ids.required' => 'Search for a place and tick it.']);

                return [$d, collect($d['campaign_ids'])->mapWithKeys(fn ($cid) => [$cid => fn () => $t::addLocations($account, $cid, $d['geo_ids'], $level === 'location_exclusions')])->all(),
                    count($d['geo_ids']).' location(s) '.($level === 'location_exclusions' ? 'excluded.' : 'added.')];
            })(),
            'ad_schedule' => (function () use ($r, $account, $t, $campaigns) {
                $d = $r->validate($campaigns + ['days' => 'required|array|min:1', 'days.*' => Rule::in(array_keys(\App\Services\Ads\GoogleAdsTargeting::DAYS)),
                    'start' => 'required|integer|between:0,23', 'end' => 'required|integer|between:1,24|gt:start'], ['end.gt' => 'The end time must be after the start time.', 'days.required' => 'Choose at least one day.']);

                return [$d, collect($d['campaign_ids'])->mapWithKeys(fn ($cid) => [$cid => fn () => $t::addSchedule($account, $cid, $d['days'], (int) $d['start'], (int) $d['end'])])->all(), 'Ad schedule saved.'];
            })(),
            'audience_segments', 'audience_exclusions' => (function () use ($r, $account, $t, $level) {   // on campaigns, or on one ad group
                $d = $r->validate(['scope' => 'required|in:campaign,ad_group', 'campaign_ids' => 'required_if:scope,campaign|array|max:50', 'campaign_ids.*' => 'regex:/^\d+$/',
                    'target_id' => 'required_if:scope,ad_group|nullable|regex:/^\d+$/', 'lists' => 'required|array|min:1|max:50', 'lists.*' => 'regex:/^\d+$/'],
                    ['lists.required' => 'Choose at least one segment.', 'campaign_ids.required_if' => 'Choose at least one campaign.', 'target_id.required_if' => 'Choose an ad group.']);
                $targets = $d['scope'] === 'campaign' ? $d['campaign_ids'] : [$d['target_id']];

                return [$d, collect($targets)->mapWithKeys(fn ($id) => [$id => fn () => $t::addAudiences($account, $d['scope'], $id, $d['lists'], $level === 'audience_exclusions')])->all(),
                    count($d['lists']).' segment(s) '.($level === 'audience_exclusions' ? 'excluded.' : 'added.')];
            })(),
            'assets' => (function () use ($r, $account, $t) {
                $kind = $r->input('kind');
                $d = $r->validate(['kind' => 'required|in:callout,sitelink,call,lead_form', 'scope' => 'required|in:account,campaign', 'campaign_ids' => 'required_if:scope,campaign|array|max:50', 'campaign_ids.*' => 'regex:/^\d+$/',
                    'text' => [Rule::requiredIf(in_array($kind, ['callout', 'sitelink'], true)), 'nullable', 'string', 'max:25'],
                    'url' => [Rule::requiredIf($kind === 'sitelink'), 'nullable', 'url:https,http', 'max:1000'],
                    'description1' => 'nullable|string|max:35|required_with:description2', 'description2' => 'nullable|string|max:35|required_with:description1',
                    'country' => [Rule::requiredIf($kind === 'call'), 'nullable', 'alpha', 'size:2'], 'phone' => [Rule::requiredIf($kind === 'call'), 'nullable', 'string', 'max:30', 'regex:/^[0-9+()\-\s]+$/'],
                    ...($kind === 'lead_form' ? ['lf_business' => 'required|string|max:25', 'lf_headline' => 'required|string|max:30', 'lf_description' => 'required|string|max:200',
                        'lf_privacy' => 'required|url:https,http|max:500', 'lf_cta' => ['required', Rule::in(array_keys(AdCampaignController::LEAD_FORM_CTAS))], 'lf_cta_text' => 'nullable|string|max:30',
                        'lf_questions' => 'nullable|array', 'lf_questions.*' => 'in:CITY,COMPANY_NAME,JOB_TITLE'] : []),
                ], ['description1.required_with' => 'Sitelinks need both description lines, or neither.', 'description2.required_with' => 'Sitelinks need both description lines, or neither.']);
                $targets = $d['scope'] === 'account' ? ['account' => null] : array_fill_keys($d['campaign_ids'] ?? [], true);

                return [$d, collect($targets)->mapWithKeys(fn ($v, $cid) => [$cid => fn () => $t::addAsset($account, $d['kind'], $d, $cid === 'account' ? null : (string) $cid)])->all(), ($d['kind'] === 'lead_form' ? 'Lead form added. Its leads come straight into the CRM.' : ucfirst($d['kind']).' asset added.')];
            })(),
            default => abort(404),
        };
        $failed = [];
        foreach ($calls as $target => $call) {
            self::attempt($call, $error);
            $error && $failed[] = (count($calls) > 1 ? "Campaign $target: " : '').$error;
            $error = null;
        }
        $account->flush();
        $this->audit($account, 'ads_added', ['level' => $level] + array_diff_key($d, ['keywords' => 1]) + (isset($d['keywords']) ? ['keywords' => mb_substr($d['keywords'], 0, 500)] : []));
        if (count($failed) === count($calls)) {
            return $this->back()->withInput()->withErrors(['ads' => implode(' · ', array_slice($failed, 0, 5))]);
        }

        return $failed ? $this->back()->with('ok', $ok)->withErrors(['ads' => count($failed).' could not be changed. '.implode(' · ', array_slice($failed, 0, 5))]) : $this->back()->with('ok', $ok);
    }

    /** New campaign > Keywords: Google's keyword ideas for a page and/or products and services. */
    public function keywordIdeas(Request $r, int $account)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->ready() && $account->provider === 'google', 404);
        $d = $r->validate(['url' => 'nullable|url:https,http|max:1000', 'seed' => 'nullable|string|max:500']);
        $seeds = array_slice(array_values(array_filter(array_map('trim', preg_split('/[,\r\n]+/', (string) ($d['seed'] ?? ''))), 'strlen')), 0, 10);
        if (! ($d['url'] ?? null) && ! $seeds) {
            return response()->json(['error' => 'Enter a web page or some products or services.'], 422);
        }
        $out = self::attempt(fn () => \Illuminate\Support\Facades\Cache::remember('kw-ideas:'.$account->id.':'.md5(json_encode([$d['url'] ?? null, $seeds])), now()->addHours(6),
            fn () => \App\Services\Ads\GoogleAds::keywordIdeas($account, $d['url'] ?? null, $seeds)), $error);

        return $error ? response()->json(['error' => $error], 502) : response()->json($out);
    }

    /** Meta create flow: places or interests matching what was typed, and a page's instant forms. */
    public function metaLookup(Request $r, int $account, string $what)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->ready() && $account->provider === 'meta' && in_array($what, ['geo', 'interest', 'forms'], true), 404);
        if ($what === 'forms') {
            $page = (string) $r->query('page');
            $out = self::attempt(fn () => \App\Services\Ads\Meta::pageForms($account, $page), $error);
        } else {
            $q = mb_substr(trim((string) $r->query('q')), 0, 80);
            if (mb_strlen($q) < 2) {
                return response()->json([]);
            }
            $out = self::attempt(fn () => \Illuminate\Support\Facades\Cache::remember("meta-search:$what:".md5(mb_strtolower($q)), now()->addDay(), fn () => \App\Services\Ads\Meta::searchTargeting($account, $what, $q)), $error);
        }

        return $error ? response()->json(['error' => $error], 502) : response()->json($out);
    }

    /** Location picker: places matching what was typed (Google's geo target suggestions). */
    public function geoSuggest(Request $r, int $account)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->ready() && $account->provider === 'google', 404);
        $q = mb_substr(trim((string) $r->query('q')), 0, 80);
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }
        $out = self::attempt(fn () => \Illuminate\Support\Facades\Cache::remember('geo-suggest:'.md5(mb_strtolower($q)), now()->addDay(), fn () => \App\Services\Ads\GoogleAdsTargeting::geoSuggest($account, $q)), $error);

        return $error ? response()->json(['error' => $error], 502) : response()->json($out);
    }

    /** A budget change in bulk: set to an amount, or raise/lower the current daily budget by a percentage. */
    private function newBudget(?array $row, array $d): float
    {
        $v = (float) $d['budget_value'];
        if ($d['budget_mode'] === 'set') {
            return round($v, 2);
        }
        $cur = $row['budget'] ?? null;
        ($cur === null || ! empty($row['budget_note'])) && throw new AdsException($row['budget_note'] ?? 'it has no daily budget of its own');
        $new = round((float) $cur * (1 + ($d['budget_mode'] === 'up' ? $v : -$v) / 100), 2);
        $new >= 1 || throw new AdsException('the new budget would be below 1');

        return $new;
    }

    public function destroyDraft(Request $r, int $account, int $draft)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        $draft = AdCampaignDraft::findOrFail($draft);
        abort_unless($draft->ad_connection_id === $account->id, 404);
        $draft->delete();

        return $this->ok("Draft \"{$draft->name}\" is deleted.");
    }

    /** Settings: "Check for leads now" (Meta lead forms). */
    public function syncLeads(Request $r, int $account)
    {
        $account = AdConnection::findOrFail($account);   // loaded here, after sign-in: the owner scope applies
        abort_unless($account->provider === 'meta' && $account->ready(), 404);
        $n = \App\Services\Ads\AdLeads::syncMeta($account);

        return $account->sync_error ? $this->back()->withErrors(['ads' => 'Facebook lead forms could not be read: '.$account->sync_error])
            : $this->back()->with('ok', $n ? "$n new lead(s) from Facebook lead forms." : 'No new leads from Facebook lead forms.');
    }

    /** The account switcher: every usable ad account, by platform. */
    private function switcher(): array
    {
        return AdConnection::usable()->orderBy('provider')->orderBy('name')->get()->groupBy('provider')
            ->map(fn ($g) => $g->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'display' => $c->display(), 'provider' => $c->provider])->values())->all();
    }
}
