<?php

namespace App\Http\Controllers\Crm\Ads\Concerns;

use App\Models\AdCampaignDraft;
use App\Models\AdConnection;
use App\Models\AdLead;
use App\Services\Ads\AdLeads;
use App\Services\Ads\AdsException;
use App\Services\Ads\Period;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

/**
 * Shared by the CRM › Ads controllers (ported from LeadSnap): platform calls that turn a refusal into a
 * message, JSON for connections / periods / pages of rows, the "audit" line LeadSnap kept in its
 * audit log (here the log), and success / failure answers the screens show as toasts.
 */
trait AdsResponses
{
    /** Runs a platform call; a refusal becomes a message instead of an error. */
    public static function attempt(callable $fn, ?string &$error): mixed
    {
        try {
            return $fn();
        } catch (AdsException|RequestException $e) {
            $e instanceof RequestException && report($e);
            $error = AdsException::reason($e);

            return null;
        } catch (ConnectionException $e) {
            report($e);
            $error = 'the platform could not be reached. Try again in a minute.';

            return null;
        }
    }

    protected function period(\Illuminate\Http\Request $r): Period
    {
        return Period::fromRequest($r, Period::TIMEZONE);
    }

    protected function audit(?AdConnection $c, string $action, array $data = []): void
    {
        Log::info("crm.ads.$action", ['ad_connection' => $c?->id, 'by' => $this->actorName(), 'data' => $data]);
    }

    /** LeadSnap's back() / redirect() with flash messages, answered as JSON (AdsResult). */
    protected function back(): AdsResult
    {
        return new AdsResult();
    }

    protected function ok(string $message, array $extra = [])
    {
        return response()->json(['success' => true, 'message' => $message] + $extra);
    }

    protected function fail(string $message, int $status = 422, array $extra = [])
    {
        return response()->json(['success' => false, 'message' => $message] + $extra, $status);
    }

    /** An ad account for the screens (no tokens). */
    public static function connectionJson(AdConnection $c): array
    {
        return [
            'id' => $c->id, 'provider' => $c->provider, 'label' => $c->label(), 'short' => AdConnection::SHORT[$c->provider] ?? $c->provider,
            'external_account_id' => $c->external_account_id, 'name' => $c->name, 'display' => $c->display(), 'currency' => $c->currency,
            'state' => $c->state(), 'state_label' => $c->stateLabel(), 'ready' => (bool) $c->ready(), 'status' => $c->status,
            'agent_id' => $c->agent_id, 'agent' => $c->agent?->displayName(), 'connected_by' => $c->connected_by,
            'owner' => $c->relationLoaded('owner') && $c->owner ? $c->owner->displayName() : null,
            'pages' => array_map(fn ($p) => ['id' => (string) $p['id'], 'name' => $p['name'] ?? $p['id']], $c->meta['pages'] ?? []),
            'accounts_count' => count($c->accounts()),
            'manage_url' => $c->ready() && method_exists($c->svc(), 'manageUrl') ? rescue(fn () => $c->svc()::manageUrl($c), null, false) : null,
            'webhook_url' => in_array($c->provider, ['google', 'microsoft'], true) ? url("/api/webhooks/ad-manager/{$c->provider}/{$c->webhook_token}") : null,
            'expires_at' => $c->expires_at?->toIso8601String(), 'leads_synced_at' => $c->leads_synced_at?->toIso8601String(), 'sync_error' => $c->sync_error,
            'last_synced_at' => $c->last_synced_at?->toIso8601String(), 'last_error' => $c->last_error,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }

    public static function periodJson(Period $p): array
    {
        return ['key' => $p->key, 'label' => $p->label(), 'from' => $p->from->toDateString(), 'to' => $p->to->toDateString(), 'days' => $p->days(), 'query' => $p->query()];
    }

    /** An ad lead as the lists show it: who, where from, and whether it is a CRM lead yet. */
    public static function adLeadJson(AdLead $l): array
    {
        return [
            'id' => $l->id, 'external_id' => $l->external_id, 'provider' => $l->provider, 'person' => AdLeads::person($l), 'answers' => $l->answers ?? [],
            'info' => $l->info ?? [], 'is_test' => $l->is_test, 'lead_id' => $l->lead_id, 'duplicate_of' => $l->duplicate_of, 'error' => $l->error,
            'submitted_at' => $l->submitted_at?->toIso8601String(),
        ];
    }

    /** View data → JSON: connections, periods, pages of rows, models and collections become plain arrays. */
    protected function serialize(mixed $v): mixed
    {
        return match (true) {
            $v instanceof AdConnection => self::connectionJson($v),
            $v instanceof Period => self::periodJson($v),
            $v instanceof AdLead => self::adLeadJson($v),
            $v instanceof AdCampaignDraft => ['id' => $v->id, 'name' => $v->name, 'ad_connection_id' => $v->ad_connection_id, 'data' => $v->data,
                'created_by' => $v->created_by, 'updated_at' => $v->updated_at?->toIso8601String()],
            $v instanceof LengthAwarePaginator => ['data' => $this->serialize($v->items()), 'total' => $v->total(), 'per_page' => $v->perPage(),
                'current_page' => $v->currentPage(), 'last_page' => $v->lastPage()],
            $v instanceof \Illuminate\Support\Collection => $this->serialize($v->all()),
            $v instanceof \Illuminate\Database\Eloquent\Model => $v->toArray(),
            $v instanceof \DateTimeInterface => $v->format(DATE_ATOM),
            is_array($v) => array_map(fn ($x) => $this->serialize($x), $v),
            default => $v,
        };
    }
}
