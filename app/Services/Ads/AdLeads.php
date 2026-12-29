<?php

namespace App\Services\Ads;

use App\Models\AdConnection;
use App\Models\AdLead;
use App\Models\FacebookLead;
use App\Models\Lead;
use App\Rules\PhoneNumber;
use App\Services\Crm\LeadCreationService;
use App\Services\Integrations\FacebookLeadImporter;
use Illuminate\Support\Str;

/**
 * Leads from lead-form ads: stored as received (AdLead), then turned into a CRM lead of the connection's
 * agency / agent through LeadCreationService (duplicate merge, agent assignment, notifications), like
 * every other lead. A Meta lead already imported through Integrations › Facebook (its Page is connected
 * there) is not added again: the ad lead is linked to that CRM lead.
 */
class AdLeads
{
    /**
     * Each lead with the campaign, ad set and ad it came from. Leads keep the ids Meta sends; leads stored before the ad and ad set ids were
     * kept are matched to the ad by its name within the campaign ($adRows: the account's ads, Meta::rows 'ads').
     *
     * @return \Illuminate\Support\Collection<int, array{lead:AdLead, campaign_id:?string, campaign:?string, adset_id:?string, adset:?string, ad_id:?string, ad:?string}>
     */
    public static function attribute(iterable $leads, array $adRows = []): \Illuminate\Support\Collection
    {
        $byName = collect($adRows)->keyBy(fn ($a) => ($a['campaign_id'] ?? '').'|'.mb_strtolower(trim($a['name'] ?? '')));

        return collect($leads)->map(function (AdLead $l) use ($byName) {
            $i = $l->info ?? [];
            $ad = empty($i['ad_id']) ? ($byName[($i['campaign_id'] ?? '').'|'.mb_strtolower(trim($i['ad'] ?? ''))] ?? null) : null;

            return [
                'lead' => $l, 'campaign_id' => isset($i['campaign_id']) ? (string) $i['campaign_id'] : null, 'campaign' => $i['campaign'] ?? null,
                'adset_id' => (string) ($i['adset_id'] ?? $ad['adset_id'] ?? '') ?: null, 'adset' => $i['adset'] ?? $ad['ad_set'] ?? null,
                'ad_id' => (string) ($i['ad_id'] ?? $ad['id'] ?? '') ?: null, 'ad' => $i['ad'] ?? null,
            ];
        });
    }

    /** Name, email and phone from a lead's form answers, for lists. */
    public static function person(AdLead $l): array
    {
        $a = collect($l->answers ?? [])->mapWithKeys(fn ($x) => [strtolower((string) ($x['key'] ?? '')) => trim((string) ($x['value'] ?? ''))]);
        $pick = fn (array $keys) => collect($keys)->map(fn ($k) => $a[$k] ?? '')->first(fn ($v) => $v !== '');

        return [
            'name' => $pick(['full_name', 'name']) ?: trim(($a['first_name'] ?? '').' '.($a['last_name'] ?? '')) ?: null,
            'email' => $pick(['email', 'work_email', 'email_address']), 'phone' => $pick(['phone_number', 'work_phone_number', 'phone', 'mobile', 'work_phone']),
        ];
    }

    /** Stores a lead the first time it arrives (platforms resend) and imports it. */
    public static function receive(AdConnection $c, string $externalId, array $answers, array $info = [], ?string $at = null, bool $test = false): AdLead
    {
        $al = AdLead::withoutGlobalScopes()->firstOrCreate(
            ['portal_user_id' => $c->portal_user_id, 'provider' => $c->provider, 'external_id' => $externalId],
            ['ad_connection_id' => $c->id, 'answers' => $answers, 'info' => $info ?: null, 'is_test' => $test, 'submitted_at' => self::submittedAt($at),
                'error' => $test ? 'Test lead: not added to Leads.' : null],
        );
        $al->wasRecentlyCreated && self::import($al);

        return $al;
    }

    /**
     * When a lead was submitted, in the app's time zone (what the database keeps): "10:00+0400" is 06:00 UTC, a time without an offset is
     * taken as it is. A date that cannot be read or cannot be true (all zeros, the future) counts as now, so the lead itself is never lost.
     */
    private static function submittedAt(?string $at): \Illuminate\Support\Carbon
    {
        $date = $at ? rescue(fn () => \Illuminate\Support\Carbon::parse($at)->setTimezone(config('app.timezone')), null, false) : null;

        return $date && $date->year >= 1970 && $date->lt(now()->addDay()) ? $date : now();   // a day's grace: a local time without its offset
    }

    /**
     * A lead in an unpinned JSON shape (Microsoft's webhook): the id from the usual id keys, answers from a list of {name/question, value/answer}
     * objects when there is one, otherwise from the flat scalar fields. Keys are snake_cased so "PhoneNumber" maps like Meta's "phone_number".
     *
     * @return array{id:string, answers:array, info:array, at:?string, test:bool}|null
     */
    public static function parseLoose(array $p): ?array
    {
        $get = fn (array $keys) => collect($keys)->map(fn ($k) => data_get($p, $k))->first(fn ($v) => is_scalar($v) && (string) $v !== '');
        $skip = ['leadid', 'lead_id', 'id', 'campaignid', 'campaignname', 'adgroupid', 'adgroupname', 'formid', 'formname', 'leadformid', 'leadformname', 'accountid',
            'customerid', 'submittime', 'submitteddate', 'createdtime', 'created_time', 'timestamp', 'istest', 'is_test', 'key', 'webhookkey'];
        $answers = [];
        $list = collect($p)->first(fn ($v) => is_array($v) && array_is_list($v) && $v && is_array($v[0]));
        foreach ($list ?? [] as $x) {
            $name = collect(['Name', 'name', 'Question', 'question', 'FieldName', 'fieldName', 'Key', 'key', 'column_id', 'Type', 'type'])->map(fn ($k) => $x[$k] ?? null)->first(fn ($v) => is_string($v) && $v !== '');
            $value = collect(['Value', 'value', 'Answer', 'answer', 'string_value', 'Values', 'values'])->map(fn ($k) => $x[$k] ?? null)->first(fn ($v) => $v !== null && $v !== '');
            $name && $value !== null && $answers[] = ['key' => \Illuminate\Support\Str::snake(str_replace([' ', '-'], '', ucwords($name, ' -'))), 'label' => $name, 'value' => is_array($value) ? implode(', ', $value) : (string) $value];
        }
        if (! $answers) {
            foreach ($p as $k => $v) {
                is_scalar($v) && (string) $v !== '' && ! in_array(strtolower((string) $k), $skip, true)
                    && $answers[] = ['key' => \Illuminate\Support\Str::snake(str_replace([' ', '-'], '', ucwords((string) $k, ' -'))), 'label' => (string) $k, 'value' => mb_substr((string) $v, 0, 2000)];
            }
        }
        foreach ($answers as &$a) {   // "e_mail", "phone", "mobile" and the like
            $a['key'] = match (true) { in_array($a['key'], ['e_mail', 'email_address', 'user_email'], true) => 'email', in_array($a['key'], ['phone', 'mobile', 'mobile_number', 'phone_no', 'user_phone'], true) => 'phone_number',
                in_array($a['key'], ['name', 'user_name', 'fullname'], true) => 'full_name', in_array($a['key'], ['company', 'organization', 'organisation'], true) => 'company_name', default => $a['key'] };
        }
        unset($a);
        if (! $answers) {
            return null;
        }

        return [
            'id' => (string) ($get(['LeadId', 'leadId', 'lead_id', 'Id', 'id']) ?? 'h'.substr(hash('sha256', json_encode($p)), 0, 40)),   // no id: the same payload twice is still one lead
            'answers' => $answers, 'at' => $get(['SubmitTime', 'SubmittedDate', 'CreatedTime', 'created_time', 'Timestamp']),
            'info' => array_filter(['campaign' => $get(['CampaignName', 'campaignName']), 'campaign_id' => $get(['CampaignId', 'campaignId']),
                'ad_group' => $get(['AdGroupName', 'adGroupName']), 'ad_group_id' => $get(['AdGroupId', 'adGroupId']), 'form' => $get(['LeadFormName', 'FormName', 'formName'])]),
            'test' => filter_var($get(['IsTest', 'isTest', 'is_test']) ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** Form question keys (Meta field names, Google column ids lower-cased) that fill lead columns; every other answer goes in the message. */
    private const NAME_KEYS = ['full_name', 'name'];
    private const EMAIL_KEYS = ['email', 'work_email', 'email_address'];
    private const PHONE_KEYS = ['phone_number', 'work_phone_number', 'phone', 'mobile', 'work_phone'];

    /**
     * Turns a stored ad lead into a CRM lead of the connection's account. Failures are kept on the ad lead
     * (shown in the account's Settings) and retried by ads:sync-leads.
     */
    public static function import(AdLead $al): void
    {
        if ($al->lead_id || $al->is_test) {
            return;
        }
        $c = AdConnection::withoutGlobalScopes()->find($al->ad_connection_id);
        if (!$c) {
            $al->update(['error' => 'Its ad account is no longer connected.']);

            return;
        }
        // Meta: the same lead may already have come in through this account's Integrations › Facebook. Told by whose CRM lead it is
        // (a deleted one too), as the Page may have been disconnected since.
        if ($al->provider === 'meta' && ($known = FacebookLead::where('leadgen_id', $al->external_id)->whereNotNull('lead_id')
                ->whereHas('lead', fn ($q) => $q->withTrashed()->where('portal_user_id', $c->portal_user_id))->value('lead_id'))) {
            $al->update(['lead_id' => $known, 'error' => null]);

            return;
        }
        try {
            $a = collect($al->answers ?? [])->mapWithKeys(fn ($x) => [strtolower((string) ($x['key'] ?? '')) => trim((string) ($x['value'] ?? ''))])->filter(fn ($v) => $v !== '');
            $pick = fn (array $keys) => collect($keys)->map(fn ($k) => $a[$k] ?? null)->first(fn ($v) => $v !== null);
            $name = $pick(self::NAME_KEYS) ?: trim(($a['first_name'] ?? '') . ' ' . ($a['last_name'] ?? ''));
            $email = $pick(self::EMAIL_KEYS);
            $email = $email && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
            [$code, $phone] = PhoneNumber::split($pick(self::PHONE_KEYS));
            if ($name === '' && !$email && !$phone && empty($a['company_name'])) {
                $al->update(['error' => 'The form sent no name, phone, email or company.']);

                return;
            }
            $creator = app(LeadCreationService::class);
            // the same person already a lead whose ad lead came from this very ad: a duplicate, not a new enquiry
            $existing = $creator->findDuplicate($c->portal_user_id, $email, $phone ?: null);
            if ($existing && ($prior = self::sameAdLead($al, $existing))) {
                $al->update(['duplicate_of' => $prior->lead_id, 'error' => 'Duplicate: this person already came from the same ad.']);

                return;
            }
            $label = AdConnection::SHORT[$c->provider];
            $info = $al->info ?? [];
            $used = [...self::NAME_KEYS, 'first_name', 'last_name', ...self::EMAIL_KEYS, ...self::PHONE_KEYS, 'company_name', 'country'];
            $lines = $a->except($used)->map(fn ($v, $k) => Str::of($k)->replace('_', ' ')->ucfirst() . ': ' . $v)->values()->all();
            $origin = collect(['Ad account' => $c->name, 'Campaign' => $info['campaign'] ?? null, 'Ad set' => $info['adset'] ?? null, 'Ad group' => $info['ad_group'] ?? null,
                'Ad' => $info['ad'] ?? null, 'Form' => $info['form'] ?? null])->filter()->map(fn ($v, $k) => "$k: $v")->values()->all();
            // the platform leads the source name, so Leads (list, filter, reports) tells Google / Meta / Microsoft leads apart
            $sourceName = $label . ' · ' . ($info['campaign'] ?? $info['form'] ?? 'Lead form');
            $lead = $creator->create([
                'name' => $name !== '' ? Str::limit($name, 255, '') : "$label lead",
                'email' => $email,
                'phone' => $phone ?: null,
                'phone_country_code' => $phone ? $code : null,
                'company' => $a['company_name'] ?? null,
                'country' => $a['country'] ?? null,
                'message' => trim(implode("\n", [...$lines, '', "$label lead form", ...$origin])),
                'page_source' => $c->provider . '-ads',
                'source_id' => app(FacebookLeadImporter::class)->sourceId($c->portal_user_id, Str::limit((string) $sourceName, 120, '')),
                'extra_fields' => array_filter([
                    'ad_platform' => $label,
                    'ad_account' => $c->name,
                    'ad_campaign' => $info['campaign'] ?? null,
                    'ad_group' => $info['adset'] ?? $info['ad_group'] ?? null,
                    'ad_name' => $info['ad'] ?? null,
                    'ad_form' => $info['form'] ?? null,
                    'ad_lead_id' => $al->external_id,
                ]),
            ], ownerId: $c->portal_user_id, autoAssign: !$c->agent_id, notify: true, noteAuthor: "$label lead form");
            // the ad account's chosen agent gets its new leads (Settings › Lead settings)
            if ($c->agent_id && !$lead->wasMerged && !$lead->agent_id) {
                app(\App\Services\Agency\LeadAssignmentService::class)->assignManually($lead, $c->agent_id, \App\Services\Agency\AssignmentActor::system(), "$label ad account: {$c->name}");
            }
            $al->update(['lead_id' => $lead->id, 'error' => null]);
        } catch (\Throwable $e) {
            report($e);
            $al->update(['error' => mb_substr('Could not add it: ' . $e->getMessage(), 0, 250)]);
        }
    }

    /**
     * An earlier ad lead of the same person (their CRM lead) from the same ad. The same person from a
     * different ad is a new enquiry on their lead. Microsoft: the same ad group, or the same campaign
     * (and form, when both name one), since its leads rarely name the ad.
     */
    public static function sameAdLead(AdLead $al, Lead $lead): ?AdLead
    {
        return AdLead::withoutGlobalScopes()->where('portal_user_id', $al->portal_user_id)->where('provider', $al->provider)->where('id', '!=', $al->id)
            ->where('lead_id', $lead->id)->latest('id')->get()
            ->first(fn (AdLead $x) => self::sameAd($al->provider, $x->info ?? [], $al->info ?? []));
    }

    /**
     * Whether two leads came from the same ad: the ad id when both have it; otherwise Meta compares the ad's name in its campaign (leads stored
     * before ad ids were kept) and Google the ad group (its webhook may not name the ad), then campaign + form. Unknown is never the same.
     */
    public static function sameAd(string $provider, array $a, array $b): bool
    {
        $eq = fn (string $k) => ! empty($a[$k]) && ! empty($b[$k]) && (string) $a[$k] === (string) $b[$k];
        if (! empty($a['ad_id']) && ! empty($b['ad_id'])) {
            return $eq('ad_id');
        }
        if ($provider === 'meta') {
            return $eq('campaign_id') && ! empty($a['ad']) && ! empty($b['ad']) && mb_strtolower(trim($a['ad'])) === mb_strtolower(trim($b['ad']));
        }
        if ($provider === 'microsoft') {   // webhook leads carry ids, CSV rows often only names
            $same = fn (string $k) => ! empty($a[$k]) && ! empty($b[$k]) && mb_strtolower(trim((string) $a[$k])) === mb_strtolower(trim((string) $b[$k]));
            $form = empty($a['form']) || empty($b['form']) || $same('form');
            if (! empty($a['ad_group_id']) && ! empty($b['ad_group_id'])) {
                return $eq('ad_group_id');
            }
            if (! empty($a['campaign_id']) && ! empty($b['campaign_id'])) {
                return $eq('campaign_id') && $form;
            }

            return $same('campaign') && $form;
        }
        if (! empty($a['ad_group_id']) && ! empty($b['ad_group_id'])) {
            return $eq('ad_group_id');
        }

        return $eq('campaign_id') && $eq('form_id');
    }

    /**
     * An account's Meta ad accounts can share pages, so a page's lead is filed under the account that ran its campaign. Falls back to the
     * account whose pages were read when the campaign is unknown or belongs to none of them.
     */
    public static function metaOwner(iterable $connections, AdConnection $fallback, array $info): AdConnection
    {
        $cons = collect($connections);
        if ($cons->count() < 2 || empty($info['campaign_id'])) {
            return $fallback;
        }
        $act = rescue(fn () => Meta::campaignAccount($fallback, (string) $info['campaign_id']), null, false);

        return $cons->firstWhere('external_account_id', $act) ?? $fallback;
    }

    /**
     * Meta: reads the lead forms for leads since the last sync (with a little overlap, duplicates are ignored). $seenPages (page ids) lets
     * several ad accounts of one CRM account skip pages another account already read in this run. @return int leads stored
     */
    public static function syncMeta(AdConnection $c, array &$seenPages = []): int
    {
        $start = now();
        try {
            $rows = Meta::leads($c, ($c->leads_synced_at ?? $c->created_at ?? now())->copy()->subMinutes(15), $seenPages);   // first sync: since connecting (older leads: Import existing leads)
        } catch (\Throwable $e) {
            $e instanceof AdsException || report($e);
            $c->forceFill(['sync_error' => mb_substr(AdsException::reason($e), 0, 250)])->save();

            return 0;
        }
        $siblings = AdConnection::withoutGlobalScopes()->where('portal_user_id', $c->portal_user_id)->where('provider', 'meta')->where('status', 'active')->whereNotNull('external_account_id')->get();
        $new = 0;
        foreach ($rows as $l) {
            $new += (int) self::receive(self::metaOwner($siblings, $c, $l['info']), $l['id'], $l['answers'], $l['info'], $l['at'])->wasRecentlyCreated;
        }
        $c->forceFill(['leads_synced_at' => $start, 'sync_error' => null])->save();

        return $new;
    }
}
