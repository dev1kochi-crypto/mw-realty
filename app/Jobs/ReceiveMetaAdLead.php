<?php

namespace App\Jobs;

use App\Models\AdConnection;
use App\Services\Ads\AdLeads;
use App\Services\Ads\Meta;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * A Page lead (Facebook "leadgen" webhook) for CRM › Ads: read with the page token of every connected Meta ad
 * account whose sign-in manages that Page, and filed under the ad account that ran the campaign (LeadSnap's
 * metaWebhook). Dispatched a little after ImportFacebookLead, so a lead whose Page is also connected in
 * Integrations › Facebook is linked to that CRM lead instead of being added twice. Polling (ads:sync-leads)
 * catches anything missed.
 */
class ReceiveMetaAdLead implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public string $pageId, public string $leadgenId)
    {
    }

    public function handle(): void
    {
        AdConnection::withoutGlobalScopes()->where('provider', 'meta')->where('status', 'active')->whereNotNull('external_account_id')->get()
            ->groupBy('portal_user_id')->each(function ($cons) {
                foreach ($cons as $c) {
                    $page = collect($c->meta['pages'] ?? [])->first(fn ($p) => (string) $p['id'] === $this->pageId);
                    if (!$page) {
                        continue;
                    }
                    try {
                        $l = Meta::lead($page, $this->leadgenId);
                        AdLeads::receive(AdLeads::metaOwner($cons, $c, $l['info']), $l['id'], $l['answers'], $l['info'], $l['at']);

                        return; // one lead per CRM account
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });
    }
}
