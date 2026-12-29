<?php

namespace App\Http\Controllers\Crm\Ads;

use App\Http\Controllers\Crm\Ads\Concerns\AdsResponses;
use App\Http\Controllers\Crm\Concerns\ScopesPortalOwner;
use App\Jobs\SyncAdAccount;
use App\Models\AdConnection;
use App\Models\AdLead;
use App\Models\PortalUser;
use App\Services\Ads\AccountData;
use App\Services\Ads\AccountLimits;
use App\Services\Ads\AdsException;
use App\Services\Ads\Catalog;
use App\Services\Ads\GoogleAdsTargeting;
use App\Services\Ads\Meta;
use App\Services\Ads\Metrics;
use App\Services\Ads\MicrosoftAds;
use App\Services\Ads\Period;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * @group CRM Ads
 *
 * CRM › Ads › Ad accounts (ported from LeadSnap): connect any number of the account's own Meta
 * (Facebook & Instagram), Google Ads and Microsoft Advertising (Bing) ad accounts with OAuth. One
 * sign-in can reach several ad accounts; the user picks which to connect, each becoming its own
 * connection. Ads › Dashboard puts every connected account together. Facebook Pages for lead
 * delivery are connected in Integrations › Facebook.
 */
class AdsController extends Controller
{
    use AdsResponses, ScopesPortalOwner;

    private const STATE_CACHE = 'ad_manager.state.';
    private const PENDING_CACHE = 'ad_manager.pending.';
    private const PENDING_MINUTES = 30;
    /** Held by the browser that started a sign-in (+ signInId), so only that browser can finish it. */
    private const STATE_COOKIE = 'ads_sign_in_';

    /**
     * Catalog
     *
     * Everything the Ads screens render from: providers (and whether each is set up on the server),
     * sections, menus, columns, presets, bulk actions, reports, periods and the campaign builders' lists.
     */
    public function catalog()
    {
        $columns = [];
        foreach (array_keys(AdConnection::PROVIDERS) as $p) {
            foreach (array_unique([...array_keys(Catalog::COLUMNS), ...array_keys(Metrics::LABELS)]) as $k) {
                $columns[$p][$k] = Catalog::column($k, $p);
            }
        }

        return response()->json([
            'providers' => collect(AdConnection::PROVIDERS)->map(fn ($x, $key) => ['key' => $key, 'label' => $x[0], 'short' => AdConnection::SHORT[$key], 'configured' => $x[1]::configured()])->values(),
            'ms_sign_in' => ['microsoft' => MicrosoftAds::microsoftSignIn(), 'google' => MicrosoftAds::googleSignIn()],
            'sections' => Catalog::SECTIONS, 'nav' => Catalog::NAV, 'reports' => Catalog::REPORTS, 'kpis' => Catalog::KPIS, 'chart' => Catalog::CHART,
            'columns' => $columns, 'metrics' => Metrics::LABELS, 'meta_presets' => Catalog::META_PRESETS, 'meta_columns' => Catalog::META_COLUMNS,
            'meta_row_breakdowns' => Catalog::META_ROW_BREAKDOWNS, 'bulk_actions' => Catalog::BULK_ACTIONS, 'bulk' => Catalog::BULK,
            'bid_strategies' => collect(Catalog::BID_STRATEGIES)->map(fn ($x) => $x[0]), 'languages' => Catalog::LANGUAGES,
            'campaign_settings' => Catalog::CAMPAIGN_SETTINGS, 'periods' => Period::PRESETS, 'max_days' => Period::MAX_DAYS,
            'countries' => collect(AdCampaignController::COUNTRIES)->map(fn ($x) => $x[0]), 'lead_form_ctas' => AdCampaignController::LEAD_FORM_CTAS,
            'questions' => AdCampaignController::QUESTIONS, 'meta_objectives' => Meta::OBJECTIVES, 'days' => GoogleAdsTargeting::DAYS,
        ]);
    }

    /**
     * Ad accounts
     *
     * The three platform cards with their connected accounts.
     */
    public function index()
    {
        $all = AdConnection::with('agent')->orderBy('name')->get();

        return response()->json([
            'platforms' => collect(AdConnection::PROVIDERS)->map(fn ($x, $key) => [
                'key' => $key, 'label' => $x[0], 'short' => AdConnection::SHORT[$key], 'configured' => $x[1]::configured(),
                'accounts' => $all->where('provider', $key)->values()->map(fn ($c) => self::connectionJson($c)),
                'limit' => AccountLimits::for($key),
            ])->values(),
            'failed_leads' => AdLead::whereNull('lead_id')->whereNull('duplicate_of')->where('is_test', false)->where('created_at', '>', now()->subDays(30))->count(),
        ]);
    }

    /**
     * Dashboard
     *
     * Every connected ad account together: totals (spend, impressions, clicks, conversions, leads)
     * against the period before, a combined daily chart, one row per platform and per account, and
     * the top campaigns across accounts. Spend is only added up when the accounts share a currency.
     */
    public function dashboard(Request $r)
    {
        $p = $this->period($r);
        $all = AdConnection::orderBy('provider')->orderBy('name')->get();
        $ready = $all->filter(fn ($c) => $c->ready());
        if ($r->boolean('refresh')) {
            $ready->each->flush();
        }

        $range = fn (Period $x) => [$x->from->startOfDay()->utc(), $x->to->endOfDay()->utc()];
        $leadCount = fn (Period $x) => AdLead::where('is_test', false)->whereBetween('submitted_at', $range($x))
            ->selectRaw('ad_connection_id, count(*) as n')->groupBy('ad_connection_id')->pluck('n', 'ad_connection_id');
        $leadsNow = $leadCount($p);
        $leadsBefore = $leadCount($p->previous());
        // What the period's ad leads turned into: leads now in a won stage (a closed stage that is not a lost one, LeadStage::isWon).
        // Per account the CRM lead ids, because one person's enquiries from several ads are one lead (one deal).
        $wonLeads = fn (Period $x) => AdLead::where('is_test', false)->whereBetween('submitted_at', $range($x))->whereNotNull('lead_id')
            ->with('lead:id,stage_id', 'lead.stage:id,name,is_closed')->get(['id', 'ad_connection_id', 'lead_id'])->groupBy('ad_connection_id')
            ->map(fn ($g) => $g->filter(fn ($al) => $al->lead?->stage?->isWon())->pluck('lead_id')->unique()->values()->all());
        $wonNow = $wonLeads($p);
        $wonBefore = $wonLeads($p->previous());

        // One display currency (default AED): every account's money figures are converted with the rates kept in
        // General Settings › Currencies (units per 1 AED). An account whose currency has no rate keeps its own.
        $rates = \App\Models\Currency::active()->pluck('rate', 'code')->map(fn ($x) => (float) $x)->filter(fn ($x) => $x > 0);
        $show = strtoupper((string) $r->query('currency', \App\Models\Currency::BASE));
        $show = $rates->has($show) ? $show : \App\Models\Currency::BASE;
        $money = ['cost', 'cpc', 'cpm', 'cost_per_conv', 'cost_per_result'];
        $convert = function (?array $row, float $f) use ($money) {
            foreach ($money as $k) {
                if ($row !== null && isset($row[$k]) && is_numeric($row[$k])) {
                    $row[$k] = (float) $row[$k] * $f;
                }
            }

            return $row;
        };

        $accounts = $ready->map(function (AdConnection $c) use ($p, $leadsNow, $leadsBefore, $wonNow, $wonBefore, $rates, $show, $convert) {
            $error = null;
            $o = self::attempt(fn () => AccountData::overview($c, $p), $error);
            $prev = $o ? self::attempt(fn () => AccountData::overview($c, $p->previous()), $e) : null;
            $campaigns = $o ? self::attempt(fn () => AccountData::campaigns($c, $p), $e) ?? [] : [];
            $own = strtoupper((string) $c->currency);
            $f = $own !== '' && $rates->has($own) ? $rates[$show] / $rates[$own] : null;   // null: not convertible
            $cur = $f === null ? ($c->currency ?: null) : $show;
            $f ??= 1.0;

            return [
                'c' => $c, 'cur' => $cur, 'error' => $error,
                'series' => array_map(fn ($day) => $convert($day, $f), $o['series'] ?? []),
                'campaigns' => array_map(fn ($x) => $convert($x, $f) + ['cur' => $cur], $campaigns),
                'totals' => $o ? self::leadRatios($convert($o['totals'], $f) + ['ad_leads' => (int) ($leadsNow[$c->id] ?? 0), 'won' => count($wonNow[$c->id] ?? [])]) : null,
                'previous' => $prev ? self::leadRatios($convert($prev['totals'], $f) + ['ad_leads' => (int) ($leadsBefore[$c->id] ?? 0), 'won' => count($wonBefore[$c->id] ?? [])]) : null,
            ];
        })->values();

        $ok = $accounts->filter(fn ($a) => $a['totals'] !== null);
        $currencies = $ok->map(fn ($a) => $a['cur'] ?: '')->unique()->values();
        $currency = $currencies->count() === 1 ? ($currencies[0] ?: null) : null;
        $mixed = $currencies->count() > 1;

        $sum = function ($list, string $key) use ($wonNow, $wonBefore) {
            $rows = $list->pluck($key)->filter();
            if ($rows->isEmpty()) {
                return null;
            }
            $t = Metrics::total($rows->all());
            $t['ad_leads'] = $rows->sum(fn ($x) => $x['ad_leads'] ?? 0);
            $won = $key === 'previous' ? $wonBefore : $wonNow;
            $t['won'] = $list->filter(fn ($a) => $a[$key])->flatMap(fn ($a) => $won[$a['c']->id] ?? [])->unique()->count();
            $t['spend'] = $list->filter(fn ($a) => $a[$key])->groupBy(fn ($a) => $a['cur'] ?: '')->map(fn ($g) => $g->sum(fn ($a) => (float) ($a[$key]['cost'] ?? 0)))->all();
            if (count($t['spend']) > 1) {   // money in several currencies cannot be added up
                unset($t['cost'], $t['cpc'], $t['cpm'], $t['cost_per_conv']);
            }

            return self::leadRatios($t);
        };

        $platforms = collect(AdConnection::SHORT)->map(fn ($label, $prov) => [
            'key' => $prov, 'label' => $label,
            'connected' => $ready->where('provider', $prov)->count(),
            'attention' => $all->where('provider', $prov)->filter(fn ($c) => !$c->ready())->count(),
            'totals' => $sum($ok->filter(fn ($a) => $a['c']->provider === $prov), 'totals'),
            'previous' => $sum($ok->filter(fn ($a) => $a['c']->provider === $prov), 'previous'),
        ])->filter(fn ($x) => $x['connected'] || $x['attention'])->values();

        $chart = ['impressions', 'clicks', 'cost', 'conversions', 'leads'];
        $mixed && $chart = array_values(array_diff($chart, ['cost']));
        $series = [];
        foreach ($p->dates() as $d) {
            $series[$d] = array_fill_keys($chart, 0);
            foreach ($ok as $a) {
                foreach ($chart as $m) {
                    $series[$d][$m] += (float) ($a['series'][$d][$m] ?? 0);
                }
            }
        }

        $topCampaigns = $ok->flatMap(fn ($a) => collect($a['campaigns'])->map(fn ($x) => $x + ['account' => $a['c']]))
            ->sortByDesc(fn ($x) => $mixed ? [(float) ($x['impressions'] ?? 0)] : [(float) ($x['cost'] ?? 0), (float) ($x['impressions'] ?? 0)])
            ->take(10)->values();

        return response()->json($this->serialize([
            'p' => $p, 'accounts' => $accounts->map(fn ($a) => array_diff_key($a, ['campaigns' => 1])), 'platforms' => $platforms,
            'attention' => $all->filter(fn ($c) => !$c->ready())->values(), 'connected' => $all->count(),
            'totals' => $sum($ok, 'totals'), 'previous' => $sum($ok->filter(fn ($a) => $a['previous']), 'previous'),
            'display' => $show, 'currencies' => \App\Models\Currency::active()->whereIn('code', $rates->keys())->orderBy('order_index')->get(['code', 'name', 'symbol']),
            'currency' => $currency, 'mixed' => $mixed, 'series' => $series, 'chartMetrics' => $chart, 'topCampaigns' => $topCampaigns,
            'fetchedAt' => AccountData::$fetchedAt,
        ]));
    }

    /**
     * Cost per lead on a row of totals: spend / leads received in the CRM. Left out when it cannot be worked out
     * (no spend figure, no leads), so the page shows no tile for it.
     */
    private static function leadRatios(array $t): array
    {
        unset($t['cpl']);
        $cost = isset($t['cost']) && is_numeric($t['cost']) ? (float) $t['cost'] : null;
        if ($cost !== null && ($t['ad_leads'] ?? 0) > 0) {
            $t['cpl'] = $cost / $t['ad_leads'];
        }

        return $t;
    }

    /**
     * One platform
     *
     * Its connected accounts.
     */
    public function platform(string $provider)
    {
        AdConnection::service($provider);

        return response()->json([
            'provider' => $provider, 'label' => AdConnection::PROVIDERS[$provider][0], 'short' => AdConnection::SHORT[$provider],
            'configured' => AdConnection::service($provider)::configured(),
            'accounts' => AdConnection::where('provider', $provider)->with('agent')->orderBy('name')->get()->map(fn ($c) => self::connectionJson($c)
                + ['failed_leads' => AdLead::where('ad_connection_id', $c->id)->whereNull('lead_id')->whereNull('duplicate_of')->where('is_test', false)->count(),
                    'expires_at' => $c->expires_at?->toIso8601String()]),
            'has_agents' => $this->hasAgents(),   // any agent to send an account's leads to (none: an independent agent)
            'limit' => AccountLimits::for($provider),   // accounts the plan includes on this platform, and extra ones bought with credits
        ]);
    }

    /**
     * Start a sign-in
     *
     * The platform's OAuth address to open. `account` reconnects that account (its sign-in must still
     * reach it). Microsoft: `via` = microsoft | google; without it, `choose_via` asks which login to use.
     *
     * @queryParam account integer Reconnect this connection. Example: 4
     * @queryParam via string Microsoft only. Example: microsoft
     */
    public function connect(Request $r, string $provider)
    {
        $svc = AdConnection::service($provider);
        if (!$svc::configured()) {
            return $this->fail(AdConnection::PROVIDERS[$provider][0] . ' is not set up on the server yet.');
        }
        $target = $r->query('account') ? AdConnection::where('provider', $provider)->findOrFail((int) $r->query('account'))->id : '';
        $via = null;
        if ($provider === 'microsoft') {   // Microsoft Advertising users log in with a Microsoft account or with Google
            $via = in_array($r->query('via'), ['google', 'microsoft'], true) ? $r->query('via')
                : ($target ? (AdConnection::find($target)->meta['ms_idp'] ?? 'microsoft') : null);
            // Never go to Google on our own: Microsoft Advertising is a Microsoft sign-in unless the user picks "Sign in with Google".
            // (Before, a server with only the Google client set skipped the choice and opened Google's login for Microsoft Ads.)
            $via ??= MicrosoftAds::microsoftSignIn() && !MicrosoftAds::googleSignIn() ? 'microsoft' : null;
            if (!$via) {   // MsSignInDialog asks; its Microsoft option is greyed out when that sign-in is not set up on the server
                return response()->json(['choose_via' => true, 'ms_sign_in' => ['microsoft' => MicrosoftAds::microsoftSignIn(), 'google' => MicrosoftAds::googleSignIn()]]);
            }
            if (!($via === 'google' ? MicrosoftAds::googleSignIn() : MicrosoftAds::microsoftSignIn())) {
                return $this->fail('Sign in with ' . ucfirst($via) . ' is not set up on the server yet.');
            }
        }
        $state = Str::random(40);
        $browser = Str::random(40);
        Cache::put(self::STATE_CACHE . $state, ['browser' => hash('sha256', $browser), 'provider' => $provider, 'target' => $target, 'owner' => $this->effectiveOwnerId(), 'user' => AccountLimits::user()?->id, 'actor' => $this->actorName(), 'via' => $via],
            now()->addMinutes(self::PENDING_MINUTES));
        // Microsoft: which login the sign-in uses (MicrosoftAds reads it from the session; the callback sets it again from the state).
        $provider === 'microsoft' && session(['ads_ms_idp' => $via]);

        // `sign_in`: the tab that started it takes the result of this sign-in only (useAdsConnect).
        return response()->json(['url' => $svc::authUrl(route('ad-manager.callback', $provider), $state), 'sign_in' => self::signInId($state)])
            ->cookie(self::STATE_COOKIE . self::signInId($state), $browser, self::PENDING_MINUTES, null, null, null, true, false, 'lax');
    }

    /**
     * Sign-in callback (public; the one-time state identifies who started it, and it must end in the browser
     * that started it — otherwise a link sent to someone else would connect their ad account to the sender)
     *
     * @unauthenticated
     */
    public function callback(Request $r, string $provider)
    {
        $svc = AdConnection::service($provider);
        $label = AdConnection::PROVIDERS[$provider][0];
        $start = Cache::pull(self::STATE_CACHE . (string) $r->query('state'));
        $back = fn (array $q = []) => $this->signInDone("ad-manager/platform/$provider" . ($q ? '?' . http_build_query($q) : ''));
        if (!$start || ($start['provider'] ?? null) !== $provider || !$r->code) {
            return $back(['error' => $r->error ? "$label sign-in was cancelled." : "$label sign-in failed. Try again."]);
        }
        if (!hash_equals((string) ($start['browser'] ?? ''), hash('sha256', (string) $r->cookie(self::STATE_COOKIE . self::signInId((string) $r->query('state')))))) {
            return $back(['error' => "This $label sign-in was not started in this browser. Click Connect and sign in again here."]);
        }
        $owner = (int) $start['owner'];
        $target = $start['target'] ?: null;
        $provider === 'microsoft' && session(['ads_ms_idp' => $start['via'] ?? 'microsoft']);
        try {
            $d = $svc::connect((string) $r->code, route('ad-manager.callback', $provider));
        } catch (RequestException $e) {
            report($e);

            return $back(['error' => "$label refused the connection: " . AdsException::reason($e)]);
        } catch (\Throwable $e) {
            report($e);

            return $back(['error' => "$label refused the connection: " . $e->getMessage()]);
        }
        $reach = array_column($d['meta']['accounts'], 'id');
        $mine = AdConnection::withoutGlobalScopes()->where('portal_user_id', $owner)->where('provider', $provider);
        if ($provider === 'meta' && config('services.meta.webhook_verify_token')) {
            rescue(fn () => Meta::subscribePages($d['meta']['pages'] ?? []), null, true);   // new leads pushed within seconds (polling stays as the fallback)
        }

        // Accounts already connected that this sign-in reaches get its fresh tokens: that is what reconnecting does.
        $renewed = (clone $mine)->whereIn('external_account_id', $reach)->get()
            ->filter(fn ($c) => $target ? $c->id === (int) $target || $c->status !== 'active' : $c->status !== 'active')
            ->each(fn ($c) => $this->signIn($c, $d)->save());

        if ($target) {
            $c = (clone $mine)->find((int) $target);
            if ($c && $c->external_account_id && !in_array($c->external_account_id, $reach, true)) {
                return $back(['error' => "This $label sign-in cannot reach {$c->display()}. Sign in with a login that has access to it."]);
            }
            if ($c && $c->external_account_id) {
                return $back(['ok' => "{$c->display()} is reconnected."]);
            }
        }
        if ($reach === []) {
            return $back(['error' => "$label is signed in, but this login has no ad accounts. Create one in $label or sign in with another login."]);
        }
        $open = array_values(array_diff($reach, (clone $mine)->whereNotNull('external_account_id')->pluck('external_account_id')->all()));
        if ($open === []) {
            return $back(['ok' => $renewed->isNotEmpty() ? 'Every ad account of this sign-in was already connected; their sign-in is renewed.' : 'Every ad account of this sign-in is already connected.']);
        }
        $pending = ['provider' => $provider, 'into' => $target, 'from' => null, 'owner' => $owner, 'actor' => $start['actor'] ?? null] + $d;
        // Nothing to choose: the sign-in reaches one ad account. Past the plan's limit the choose page asks to pay with credits instead.
        $limit = !empty($start['user']) && ($u = PortalUser::find($start['user'])) ? AccountLimits::for($provider, $u, $owner) : null;
        if (count($reach) === 1 && (!$limit || $limit['left'] > 0)) {
            $made = $this->connectAccounts($pending, $open);

            // Google: the account page then offers to connect the account's existing lead forms (asked, never done unasked)
            return $this->signInDone("ad-manager/accounts/{$made[0]->id}?" . http_build_query(['ok' => AdConnection::SHORT[$provider] . " account {$made[0]->display()} is connected."]
                + ($provider === 'google' ? ['ask_forms' => $made[0]->id] : [])));
        }
        $selection = Str::random(40);
        Cache::put(self::PENDING_CACHE . $selection, encrypt($pending), now()->addMinutes(self::PENDING_MINUTES));

        return $this->signInDone("ad-manager/platform/$provider/choose?selection=$selection");
    }

    /** A public id for a sign-in, from its secret state. */
    private static function signInId(string $state): string
    {
        return substr(hash('sha256', $state), 0, 20);
    }

    /**
     * End of a sign-in, which runs in its own window (Connect opens the platform in a popup): the page
     * hands the CRM path of the result to the Ads screen that opened it and closes; without a popup
     * (blocked, or the link opened directly) it continues to that path itself.
     */
    private function signInDone(string $path)
    {
        [$route, $query] = array_pad(explode('?', $path, 2), 2, '');

        return response()->view('crm.ad-manager.sign-in-done', ['path' => $path, 'signIn' => self::signInId((string) request()->query('state')), 'url' => route('crm.app', $route) . ($query !== '' ? "?$query" : '')]);
    }

    /**
     * Connects the given ad accounts of a sign-in, each as its own connection with a copy of its tokens.
     *
     * @return AdConnection[]
     */
    private function connectAccounts(array $d, array $ids): array
    {
        $provider = $d['provider'];
        $offer = collect($d['meta']['accounts'] ?? [])->keyBy('id');
        $into = $d['into'] ? AdConnection::withoutGlobalScopes()->where('portal_user_id', $d['owner'])->where('provider', $provider)->whereNull('external_account_id')->find($d['into']) : null;
        $made = [];
        foreach (array_unique($ids) as $id) {
            $a = $offer[$id];
            $c = $into ?? new AdConnection(['provider' => $provider, 'connected_by' => $d['actor'] ?? null]);
            $into = null;
            $c->portal_user_id ??= $d['owner'];
            $this->signIn($c, ['access_token' => $d['access_token'], 'refresh_token' => $d['refresh_token'] ?? null, 'expires_at' => $d['expires_at'], 'meta' => $d['meta']]);
            $c->fill(['external_account_id' => $a['id'], 'name' => $a['name'], 'currency' => $a['currency'] ?? null])->save();
            Log::info('crm.ads.ad_account_connected', ['ad_connection' => $c->id, 'owner' => $c->portal_user_id, 'provider' => $provider, 'account' => $a['id'], 'name' => $a['name']]);
            SyncAdAccount::dispatch($c->id);
            $made[] = $c;
        }

        return $made;
    }

    /** Copies a sign-in's tokens and account list onto a connection and marks it working again. */
    private function signIn(AdConnection $c, array $d): AdConnection
    {
        $meta = $c->meta ?? [];
        $meta['accounts'] = $d['meta']['accounts'];
        isset($d['meta']['pages']) && $meta['pages'] = $d['meta']['pages'];
        isset($d['meta']['ms_idp']) && $meta['ms_idp'] = $d['meta']['ms_idp'];

        return $c->fill(['access_token' => $d['access_token'], 'refresh_token' => $d['refresh_token'] ?? $c->refresh_token, 'expires_at' => $d['expires_at'],
            'meta' => $meta, 'status' => 'active', 'last_error' => null]);
    }

    /**
     * The accounts a sign-in can reach, to pick from: the sign-in that just finished (?selection=), or
     * ?from=ID, the sign-in of an account already connected ("Add accounts from this sign-in").
     */
    private function pending(Request $r, string $provider): ?array
    {
        if ($from = $r->input('from')) {
            $c = AdConnection::where('provider', $provider)->findOrFail((int) $from);
            $c->ready() && $c->token();   // renews an expired token now; a dead one sends the user to Reconnect

            return ['provider' => $provider, 'into' => $c->external_account_id ? null : $c->id, 'from' => $c->id, 'owner' => $c->portal_user_id, 'actor' => $this->actorName(),
                'access_token' => $c->access_token, 'refresh_token' => $c->refresh_token, 'expires_at' => $c->expires_at, 'meta' => $c->meta ?? []];
        }
        $raw = Cache::get(self::PENDING_CACHE . (string) $r->input('selection'));
        $d = $raw ? rescue(fn () => decrypt($raw), null, false) : null;

        return ($d['provider'] ?? null) === $provider && (int) ($d['owner'] ?? 0) === (int) $this->effectiveOwnerId() ? $d : null;
    }

    /**
     * Choose ad accounts
     *
     * The ad accounts a sign-in reaches, and which are connected already.
     *
     * @queryParam selection string The sign-in's one-time id (from the callback). Example: 8fQx…
     * @queryParam from integer Or: a connected account whose sign-in to reuse. Example: 4
     */
    public function choose(Request $r, string $provider)
    {
        AdConnection::service($provider);
        try {
            $d = $this->pending($r, $provider);
        } catch (AdsException $e) {
            return $this->fail($e->getMessage());
        }
        if (!$d) {
            return $this->fail('Sign in again to choose ad accounts.', 410);
        }

        return response()->json([
            'provider' => $provider, 'label' => AdConnection::PROVIDERS[$provider][0], 'short' => AdConnection::SHORT[$provider], 'from' => $d['from'],
            'accounts' => $d['meta']['accounts'] ?? [],
            'connected' => AdConnection::where('provider', $provider)->whereNotNull('external_account_id')->pluck('id', 'external_account_id'),
            'limit' => AccountLimits::for($provider),
        ]);
    }

    /**
     * Connect the ticked ad accounts
     *
     * @bodyParam accounts string[] required Example: ["act_123"]
     * @bodyParam selection string The sign-in's one-time id. Example: 8fQx…
     * @bodyParam from integer Or: a connected account whose sign-in to reuse. Example: 4
     */
    public function storeChosen(Request $r, string $provider)
    {
        AdConnection::service($provider);
        try {
            $d = $this->pending($r, $provider);
        } catch (AdsException $e) {
            return $this->fail($e->getMessage());
        }
        if (!$d) {
            return $this->fail('Sign in again to choose ad accounts.', 410);
        }
        $taken = AdConnection::where('provider', $provider)->whereNotNull('external_account_id')->pluck('external_account_id')->all();
        $offer = collect($d['meta']['accounts'] ?? [])->keyBy('id')->except($taken);
        $v = $r->validate(['accounts' => 'required|array|min:1', 'accounts.*' => ['string', Rule::in($offer->keys()->all())], 'buy' => 'boolean'],
            ['accounts.required' => 'Tick at least one ad account.', 'accounts.*.in' => 'That ad account is already connected or this sign-in cannot reach it.']);

        // Past the plan's accounts on this platform, the extra ones are paid with credits (asked first: buy = true)
        $made = DB::transaction(function () use ($provider, $v, $d, $r) {
            AccountLimits::reserve($provider, count(array_unique($v['accounts'])), $r->boolean('buy'));

            return $this->connectAccounts($d, $v['accounts']);
        });
        $d['from'] || Cache::forget(self::PENDING_CACHE . (string) $r->input('selection'));
        $label = AdConnection::SHORT[$provider];

        return $this->ok(count($made) === 1 ? "$label account {$made[0]->display()} is connected." : count($made) . " $label accounts are connected. Import their earlier leads from each account's Settings.",
            ['accounts' => array_map(fn ($c) => self::connectionJson($c), $made), 'open' => count($made) === 1 ? $made[0]->id : null]);
    }

    /**
     * Lead settings
     *
     * Which agency agent gets this ad account's leads (none: the agency's assignment rules).
     *
     * @bodyParam agent_id integer Example: 31
     */
    public function update(Request $r, int $account)
    {
        $c = AdConnection::findOrFail($account);
        $v = $r->validate(['agent_id' => ['nullable', 'integer', function ($attr, $id, $fail) {
            $this->agentQuery()?->whereKey($id)->exists() || $fail('Choose one of your agents.');
        }]]);
        $c->fill(['agent_id' => $v['agent_id'] ?? null])->save();

        return $this->ok('Saved.', ['account' => self::connectionJson($c->load('agent'))]);
    }

    /**
     * Disconnect an ad account
     *
     * Forgets it and its tokens. Nothing changes on the platform; leads already in the CRM stay.
     */
    public function destroy(int $account)
    {
        $c = AdConnection::findOrFail($account);
        $c->delete();
        $this->audit($c, 'ad_account_disconnected', ['provider' => $c->provider, 'account' => $c->external_account_id, 'name' => $c->name]);

        return $this->ok(($c->external_account_id ? $c->display() : AdConnection::SHORT[$c->provider] . ' sign-in') . ' is disconnected.');
    }

    /**
     * Ads usage (Super Admin)
     *
     * Who uses the Ads module and on which platforms, across every agency and agent: per platform the users,
     * ad accounts (working / needing attention) and the ad leads of the last 30 days; then the users, searched
     * and paged on the server (20 a page), each with the platforms they connected. Counts only: no spend,
     * tokens or lead details.
     *
     * @queryParam search string Name, company or email. Example: warn
     * @queryParam provider string meta | google | microsoft. Example: google
     * @queryParam page integer Example: 2
     */
    public function usage(Request $r)
    {
        abort_unless($this->isAdmin(), 403);
        $since = now()->subDays(30);
        $conns = fn () => AdConnection::withoutGlobalScopes()->whereNotNull('external_account_id');
        $leads = fn () => AdLead::withoutGlobalScopes()->where('is_test', false)->where('submitted_at', '>=', $since);
        $broken = "(status <> 'active' OR last_error IS NOT NULL)";

        $per = $conns()->selectRaw("provider, COUNT(*) AS accounts, COUNT(DISTINCT portal_user_id) AS users, SUM(CASE WHEN $broken THEN 1 ELSE 0 END) AS attention")
            ->groupBy('provider')->get()->keyBy('provider');
        $leadsPer = $leads()->selectRaw('provider, COUNT(*) AS n, SUM(CASE WHEN lead_id IS NOT NULL THEN 1 ELSE 0 END) AS added')->groupBy('provider')->get()->keyBy('provider');
        $platforms = collect(AdConnection::SHORT)->map(fn ($short, $key) => [
            'key' => $key, 'short' => $short, 'label' => AdConnection::PROVIDERS[$key][0],
            'users' => (int) ($per[$key]->users ?? 0), 'accounts' => (int) ($per[$key]->accounts ?? 0), 'attention' => (int) ($per[$key]->attention ?? 0),
            'leads' => (int) ($leadsPer[$key]->n ?? 0), 'added' => (int) ($leadsPer[$key]->added ?? 0),
        ])->values();

        $term = mb_substr(trim((string) $r->query('search', '')), 0, 100);
        $provider = in_array($r->query('provider'), array_keys(AdConnection::SHORT), true) ? $r->query('provider') : null;
        $page = PortalUser::whereIn('id', $conns()->when($provider, fn ($q) => $q->where('provider', $provider))->select('portal_user_id'))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%$term%")->orWhere('company_name', 'like', "%$term%")->orWhere('email', 'like', "%$term%")))
            ->orderBy('name')->paginate(20, ['id', 'name', 'company_name', 'email', 'type'], 'page', max(1, $r->integer('page', 1)));
        $ids = collect($page->items())->pluck('id');
        $rows = $conns()->whereIn('portal_user_id', $ids)
            ->selectRaw("portal_user_id, provider, COUNT(*) AS accounts, SUM(CASE WHEN $broken THEN 1 ELSE 0 END) AS attention, MAX(last_synced_at) AS synced, MIN(created_at) AS since")
            ->groupBy('portal_user_id', 'provider')->get()->groupBy('portal_user_id');
        $userLeads = $leads()->whereIn('portal_user_id', $ids)->selectRaw('portal_user_id, COUNT(*) AS n')->groupBy('portal_user_id')->pluck('n', 'portal_user_id');

        return response()->json([
            'totals' => [
                'users' => $conns()->distinct()->count('portal_user_id'),
                'accounts' => $platforms->sum('accounts'), 'attention' => $platforms->sum('attention'),
                'leads' => $platforms->sum('leads'), 'added' => $platforms->sum('added'),
            ],
            'platforms' => $platforms,
            'users' => collect($page->items())->map(function ($u) use ($rows, $userLeads) {
                $mine = $rows[$u->id] ?? collect();

                return [
                    'id' => $u->id, 'name' => $u->displayName(), 'email' => $u->email, 'type' => $u->type === 'company' ? 'Agency' : 'Agent',
                    'platforms' => $mine->map(fn ($x) => ['key' => $x->provider, 'accounts' => (int) $x->accounts, 'attention' => (int) $x->attention])->values(),
                    'accounts' => (int) $mine->sum('accounts'), 'attention' => (int) $mine->sum('attention'),
                    'last_synced_at' => ($t = $mine->max('synced')) ? \Illuminate\Support\Carbon::parse($t)->toIso8601String() : null,
                    'since' => ($t = $mine->min('since')) ? \Illuminate\Support\Carbon::parse($t)->toIso8601String() : null,
                    'leads' => (int) ($userLeads[$u->id] ?? 0),
                ];
            })->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
        ]);
    }

    /** The agency's active agents a connection's leads can go to (an independent agent has none). */
    private function agentQuery()
    {
        return PortalUser::find($this->effectiveOwnerId())?->agents()->where('status', 'approved');
    }

    /** Whether there is any agent to send an account's leads to (shows the "New ad leads go to" picker). */
    public function hasAgents(): bool
    {
        return (bool) $this->agentQuery()?->exists();
    }

    /**
     * Agents for the lead picker
     *
     * The agency's active agents, searched and paged on the server (20 a page), for "New ad leads go to".
     *
     * @queryParam search string Example: aru
     * @queryParam page integer Example: 2
     */
    public function agentOptions(Request $r)
    {
        $term = mb_substr(trim((string) $r->query('search', '')), 0, 100);
        $page = $this->agentQuery()?->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%")))
            ->orderBy('name')->paginate(20, ['id', 'name', 'type', 'company_name'], 'page', max(1, $r->integer('page', 1)));

        return response()->json([
            'data' => $page ? collect($page->items())->map(fn ($u) => ['id' => $u->id, 'name' => $u->displayName()])->values() : [],
            'next_page' => $page?->hasMorePages() ? $page->currentPage() + 1 : null,
        ]);
    }
}
