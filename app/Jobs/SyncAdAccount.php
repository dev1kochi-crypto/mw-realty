<?php

namespace App\Jobs;

use App\Models\AdConnection;
use App\Services\Ads\AccountData;
use App\Services\Ads\AdsException;
use App\Services\Ads\Period;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Keeps one connected ad account healthy and quick to open: renews its token (marking it "needs reconnecting" when the platform refuses),
 * refreshes its name and currency, and pre-loads the dashboard's default view (last 30 days) into the cache. Failures are kept on the
 * account (last_error) and shown on Ad accounts; nothing is thrown, so one broken account never holds up the others.
 */
class SyncAdAccount implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public int $connectionId) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(): void
    {
        $c = AdConnection::withoutGlobalScopes()->find($this->connectionId);   // no user in a job: load it deliberately (tenancy scope is off)
        if (! $c?->ready()) {
            return;
        }
        try {
            $details = $c->svc()::details($c);
            $c->fill(array_filter($details, fn ($v) => $v !== null && $v !== ''));
            $tz = \App\Services\Ads\Period::TIMEZONE;
            AccountData::$force = true;   // always from the platform: pages then show these figures at once
            AccountData::overview($c, Period::preset('30', $tz));
            AccountData::campaigns($c, Period::preset('30', $tz));
            $c->forceFill(['last_synced_at' => now(), 'last_error' => null])->save();
        } catch (\Throwable $e) {
            $e instanceof AdsException || report($e);
            $c->refresh()->forceFill(['last_error' => mb_substr(AdsException::reason($e), 0, 250)])->save();
        } finally {
            AccountData::$force = false;   // the worker runs other jobs in the same process
        }
    }
}
