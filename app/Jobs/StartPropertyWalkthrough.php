<?php

namespace App\Jobs;

use App\Models\PropertyWalkthrough;
use App\Services\Walkthrough\WalkthroughService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Starts a walkthrough's clips with xAI (see WalkthroughService::start). */
class StartPropertyWalkthrough implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 300;

    public function __construct(public int $runId)
    {
    }

    public function handle(WalkthroughService $service): void
    {
        $run = PropertyWalkthrough::with('property')->find($this->runId);
        if ($run) {
            $service->start($run);
        }
    }

    public function failed(?\Throwable $e): void
    {
        app(WalkthroughService::class)->jobFailed($this->runId);
    }
}
