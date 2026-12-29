<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPortalOwner;
use App\Services\Ads\GoogleAds;
use App\Services\Ads\Meta;
use App\Services\Ads\MicrosoftAds;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One connected ad account of an agency / agent (CRM › Ads, ported from LeadSnap) (Meta ad account, Google Ads customer or Microsoft Advertising account). An account can connect
 * several per platform; each row has its own OAuth tokens, status, lead settings and webhook secret. meta['accounts'] lists every account
 * the sign-in that connected it can reach (offered when adding more accounts). Tokens and page tokens are stored encrypted.
 */
class AdConnection extends Model
{
    use BelongsToPortalOwner;

    /** provider key => [label, service class] */
    public const PROVIDERS = [
        'meta' => ['Facebook (Meta)', Meta::class],
        'google' => ['Google Ads', GoogleAds::class],
        'microsoft' => ['Microsoft Advertising (Bing)', MicrosoftAds::class],
    ];

    protected $guarded = ['id', 'portal_user_id'];

    protected $hidden = ['access_token', 'refresh_token', 'meta', 'webhook_token'];

    /** provider key => short name for cards and lists */
    public const SHORT = ['google' => 'Google Ads', 'meta' => 'Meta Ads', 'microsoft' => 'Microsoft Ads'];

    protected $casts = ['access_token' => 'encrypted', 'refresh_token' => 'encrypted', 'meta' => 'encrypted:array', 'expires_at' => 'datetime',
        'leads_synced_at' => 'datetime', 'last_synced_at' => 'datetime'];

    public function label(): string
    {
        return self::PROVIDERS[$this->provider][0];
    }

    /** @return class-string<Meta|GoogleAds|MicrosoftAds> */
    public function svc(): string
    {
        return self::service($this->provider);
    }

    /** connected | needs_reconnect | choose (signed in, no ad account picked: connections made before several accounts were allowed) */
    public function state(): string
    {
        return $this->status !== 'active' ? 'needs_reconnect' : ($this->external_account_id ? 'connected' : 'choose');
    }

    public function stateLabel(): string
    {
        return ['connected' => 'Connected', 'needs_reconnect' => 'Needs reconnecting', 'choose' => 'Choose an ad account'][$this->state()];
    }

    /**
     * Platform reads are cached per account for $ttl seconds. Every change made through the CRM bumps the account's version (flush()), so
     * the next read goes back to the platform instead of showing stale numbers.
     */
    public function remember(string $key, \Closure $fn, int $ttl = 900): mixed
    {
        return \Illuminate\Support\Facades\Cache::remember($this->cacheSlot($key), $ttl, $fn);
    }

    /** The cache key of one platform read at the account's current version (flush() moves every read to a new one). */
    public function cacheSlot(string $key): string
    {
        return "ads:{$this->id}:".\Illuminate\Support\Facades\Cache::get("ads:{$this->id}:v", 0).":$key";
    }

    public function flush(): void
    {
        \Illuminate\Support\Facades\Cache::forever("ads:{$this->id}:v", \Illuminate\Support\Facades\Cache::get("ads:{$this->id}:v", 0) + 1);
    }

    /** Marks a successful read: shown as "last synced" on Ad accounts. Throttled to one write a minute. */
    public function touchSynced(): void
    {
        if (! $this->last_synced_at || $this->last_synced_at->lt(now()->subMinute())) {
            $this->forceFill(['last_synced_at' => now()])->saveQuietly();
        }
    }

    /** POST calls that only read (searches and reports), so repeating them is harmless. */
    private const READ_POSTS = '~(:search|:suggest|:generateKeywordIdeas|/Query\w*|/Retrieve|/GenerateReport/(Submit|Poll))$~';

    /**
     * An HTTP client for platform calls, retried twice with back-off: any call when the platform is busy (429, nothing was done), but only
     * reads when it is briefly down (5xx). A create or copy may have gone through before the 5xx, and repeating it would make a second one.
     * Callers still ->throw().
     */
    public static function http(?string $token = null): \Illuminate\Http\Client\PendingRequest
    {
        $h = \Illuminate\Support\Facades\Http::acceptJson()->timeout(40)
            ->retry(3, fn (int $attempt) => $attempt * 1000, function ($e, $request, ?string $method = null) {
                if (! $e instanceof \Illuminate\Http\Client\RequestException) {
                    return false;
                }
                $read = strtoupper((string) $method) === 'GET' || preg_match(self::READ_POSTS, (string) $e->response->effectiveUri()?->getPath());

                return $e->response->status() === 429 || ($read && in_array($e->response->status(), [500, 502, 503, 504], true));
            }, throw: false);

        return $token ? $h->withToken($token) : $h;
    }

    /** A working access token: Google and Microsoft ones last an hour and are renewed here; Meta has none to renew, so its expiry means signing in again. */
    public function token(): string
    {
        $again = $this->label().' account '.($this->name ?: $this->external_account_id).' needs to be connected again: open Ads › Ad accounts and click Reconnect.';
        if ($this->status !== 'active') {
            throw new \App\Services\Ads\AdsException($again);
        }
        if ($this->expires_at && now()->addMinute()->gte($this->expires_at)) {
            try {
                $t = $this->refresh_token ? self::service($this->provider)::refresh($this->refresh_token, $this) : null;   // the connection: Microsoft may renew at Google
            } catch (\Illuminate\Http\Client\RequestException $e) {
                in_array($e->response->status(), [400, 401], true) || throw $e;   // invalid_grant: revoked or expired. Anything else may be a hiccup.
                $t = null;
            }
            if (! $t) {
                $this->forceFill(['status' => 'needs_reconnect'])->save();
                throw new \App\Services\Ads\AdsException($again);
            }
            $this->forceFill(['access_token' => $t['access_token'], 'refresh_token' => ($t['refresh_token'] ?? null) ?: $this->refresh_token,   // Microsoft rotates it
                'expires_at' => now()->addSeconds((int) ($t['expires_in'] ?? 3600))])->save();
        }

        return $this->access_token;
    }

    /** Only connections with a chosen ad account can run campaigns. */
    public function ready(): bool
    {
        return $this->status === 'active' && $this->external_account_id;
    }

    public function scopeUsable($q)
    {
        return $q->where('status', 'active')->whereNotNull('external_account_id');
    }

    /** "Talk2Tech (860-795-2701)" style name for menus. */
    public function display(): string
    {
        return ($this->name ?: 'Account').' ('.$this->external_account_id.')';
    }

    protected static function booted(): void
    {
        static::creating(fn ($c) => $c->webhook_token ??= Str::random(48));
    }

    /** @return class-string<Meta|GoogleAds|MicrosoftAds> */
    public static function service(string $provider): string
    {
        abort_unless(isset(self::PROVIDERS[$provider]), 404);

        return self::PROVIDERS[$provider][1];
    }

    /** @return array<int, array{id:string, name:string, currency:?string}> */
    public function accounts(): array
    {
        return $this->meta['accounts'] ?? [];
    }

    public function adLeads()
    {
        return $this->hasMany(AdLead::class);
    }

    /** The agency agent who gets this account's ad leads (null: the agency's assignment rules). */
    public function agent()
    {
        return $this->belongsTo(PortalUser::class, 'agent_id');
    }
}
