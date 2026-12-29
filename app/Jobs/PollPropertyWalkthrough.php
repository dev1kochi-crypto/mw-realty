<?php

namespace App\Jobs;

use App\Models\PropertyWalkthrough;
use App\Services\Walkthrough\WalkthroughService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Checks a walkthrough's clips every 20 s, downloading finished ones, until all are done or it fails. */
class PollPropertyWalkthrough implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 600;

    public function __construct(public int $runId)
    {
    }

    public function handle(WalkthroughService $service): void
    {
        $run = PropertyWalkthrough::with('property')->find($this->runId);
        if ($run && $service->poll($run)) {
            self::dispatch($this->runId)->delay(now()->addSeconds(20));
        }
    }

    public function failed(?\Throwable $e): void
    {
        app(WalkthroughService::class)->jobFailed($this->runId);
    }
}
