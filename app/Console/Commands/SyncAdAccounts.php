<?php

namespace App\Console\Commands;

use App\Jobs\SyncAdAccount;
use App\Models\AdConnection;
use Illuminate\Console\Command;

class SyncAdAccounts extends Command
{
    protected $signature = 'ad-manager:sync';

    protected $description = 'CRM › Ads: queue a health check and cache refresh for every connected ad account (token, name, currency, last 30 days)';

    public function handle(): void
    {
        $ids = AdConnection::withoutGlobalScopes()->where('status', 'active')->whereNotNull('external_account_id')->pluck('id');
        $ids->each(fn ($id) => SyncAdAccount::dispatch($id));
        $this->info($ids->count().' ad account(s) queued.');
    }
}
