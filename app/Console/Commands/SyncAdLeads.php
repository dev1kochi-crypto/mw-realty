<?php

namespace App\Console\Commands;

use App\Models\AdConnection;
use App\Models\AdLead;
use App\Services\Ads\AdLeads;
use Illuminate\Console\Command;

class SyncAdLeads extends Command
{
    protected $signature = 'ad-manager:sync-leads';

    protected $description = 'CRM › Ads: bring in new Meta lead-form leads and retry ad leads that could not be added yet (Google lead forms arrive by webhook)';

    public function handle(): void
    {
        $new = 0;
        AdConnection::withoutGlobalScopes()->where('provider', 'meta')->where('status', 'active')->whereNotNull('external_account_id')
            ->orderBy('portal_user_id')->get()->groupBy('portal_user_id')->each(function ($cons) use (&$new) {
                $seen = [];   // pages shared by one CRM account's ad accounts are read once
                foreach ($cons as $c) {
                    $new += AdLeads::syncMeta($c, $seen);
                }
            });

        // e.g. a temporary failure: try again for a month
        $retry = AdLead::withoutGlobalScopes()->whereNull('lead_id')->whereNull('duplicate_of')->where('is_test', false)->where('created_at', '>', now()->subDays(30))->get();
        $retry->each(fn (AdLead $al) => AdLeads::import($al));

        $this->info("$new new ad lead(s), {$retry->count()} retried.");
    }
}
