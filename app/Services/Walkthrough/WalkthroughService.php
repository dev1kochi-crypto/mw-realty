<?php

namespace App\Services\Walkthrough;

use App\Jobs\PollPropertyWalkthrough;
use App\Models\CreditSetting;
use App\Models\CreditTransaction;
use App\Models\PortalUser;
use App\Models\Property;
use App\Models\PropertyWalkthrough;
use App\Services\CloudinaryMedia;
use App\Services\CreditService;
use App\Services\ManagedFiles;
use App\Services\PropertyGallery;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Builds a listing's cinematic walkthrough: every gallery photo in display order (or the first `max_photos`),
 * one Grok clip per consecutive pair (first frame = photo N, last frame = photo N+1). Clips go to
 * Cloudinary (MW/walkthroughs/{reference_no}/) and, once all are made, are joined into ONE video
 * (video_url) and the separate clips deleted. Without Cloudinary they stay on the public disk and
 * the property page plays them back to back.
 */
class WalkthroughService
{
    public function __construct(private readonly GrokVideo $video, private readonly PropertyGallery $gallery)
    {
    }

    public function enabled(): bool
    {
        return $this->video->enabled();
    }

    public function latest(Property $property): ?PropertyWalkthrough
    {
        return $property->walkthroughs()->where('status', '!=', PropertyWalkthrough::REPLACED)->first();
    }

    public function latestReady(Property $property): ?PropertyWalkthrough
    {
        return $property->walkthroughs()->where('status', PropertyWalkthrough::READY)->first();
    }

    /** The account whose plan and credits pay for this listing's walkthroughs (null = admin listing or made by Super Admin: free). */
    public function account(Property $property, bool $admin = false): ?PortalUser
    {
        return !$admin && $property->portal_user_id ? PortalUser::find($property->portal_user_id)?->listingOwner() : null;
    }

    /**
     * Plan-included runs this month and the plan's monthly allowance. `included` = the plan has the
     * walkthrough feature. Admin listings: everything null (no limit). Credit-paid runs don't count.
     * `$lock`: create() counts with a locking read, so a run another request has just made is seen.
     */
    public function usage(Property $property, bool $admin = false, bool $lock = false): array
    {
        $account = $this->account($property, $admin);
        if (!$account) {
            return ['included' => true, 'used' => null, 'limit' => null];
        }
        $plan = $account->effectivePlan();
        $included = (bool) ($plan?->status && $plan->allows('walkthrough'));
        $used = PropertyWalkthrough::where('portal_user_id', $account->id)
            ->whereNull('credit_transaction_id')
            ->where('created_at', '>=', now()->startOfMonth())
            ->where('status', '!=', PropertyWalkthrough::FAILED)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->count();

        return ['included' => $included, 'used' => $used, 'limit' => $included ? (int) $plan->walkthroughs_per_month : 0];
    }

    /** Credits for a film of $usd xAI cost (rounded up, at least 1). */
    public function creditsFor(float $usd): int
    {
        return $usd > 0 ? max(1, (int) ceil(round($usd * $this->creditsPerUsd(), 4))) : 0;
    }

    /** Credits per USD of AI cost — the CRM uses it for its own estimate while photos are unsaved. */
    public function creditsPerUsd(): float
    {
        $price = (float) CreditSetting::current()->price_per_credit;

        return $price > 0 ? (float) config('walkthrough.aed_per_usd') * (float) config('walkthrough.credit_markup') / $price : 0.0;
    }

    /**
     * How a new run would be paid: `plan` (included this month), `credits` (allowance used up) or
     * `free` (admin listing); `credits` = its cost in credits; `balance` = the wallet; `usable` = this
     * account can spend credits; `can_buy` = it can top up.
     */
    public function payment(Property $property, bool $admin = false, bool $lock = false): array
    {
        $account = $this->account($property, $admin);
        if (!$account) {
            return ['mode' => 'free', 'credits' => 0, 'balance' => null, 'usable' => false, 'can_buy' => false];
        }
        $usage = $this->usage($property, $admin, $lock);
        $usable = CreditService::usableBy($account);

        return [
            'mode' => $usage['used'] < $usage['limit'] ? 'plan' : 'credits',
            'credits' => $this->creditsFor($this->estimate($property)['usd']),
            'balance' => $usable ? app(CreditService::class)->balance($account) : null,
            'usable' => $usable,
            'can_buy' => CreditService::canBuy($account),
        ];
    }

    /** Why a new run can't start, or null. */
    public function blocker(Property $property, bool $admin = false): ?string
    {
        return $this->block($property, $admin)['message'] ?? null;
    }

    /**
     * {code: off | plan | running | photos | credits, message} or null. "plan" = the owner's plan doesn't
     * include walkthroughs; "credits" = the monthly allowance is used and the wallet can't pay.
     * "photos" clears once the form's new photos are saved.
     */
    public function block(Property $property, bool $admin = false, bool $lock = false): ?array
    {
        if (!$this->enabled()) {
            return ['code' => 'off', 'message' => 'Walkthroughs are switched off.'];
        }
        $usage = $this->usage($property, $admin, $lock);
        if (!$usage['included']) {
            return ['code' => 'plan', 'message' => 'Cinematic walkthroughs are not included in your plan. Upgrade your plan to use them.'];
        }
        if ($this->latest($property)?->isRunning()) {
            return ['code' => 'running', 'message' => 'A walkthrough is already being made for this listing.'];
        }
        if (count($property->galleryNumbers()) < 2) {
            return ['code' => 'photos', 'message' => 'Add at least 2 photos to make a walkthrough.'];
        }
        $pay = $this->payment($property, $admin, $lock);
        if ($pay['mode'] === 'credits') {
            $used = $usage['limit'] > 0 ? "You've used all {$usage['limit']} walkthroughs included in your plan this month. " : '';
            if (!$pay['usable']) {
                return ['code' => 'credits', 'message' => $used . 'More walkthroughs are paid with credits' . ($this->isAgentOfAgency($property) ? ' — ask your agency.' : ', which are not available on your account.')];
            }
            if ($pay['balance'] < $pay['credits']) {
                return ['code' => 'credits', 'message' => $used . "This walkthrough needs {$pay['credits']} credits but you have " . number_format($pay['balance']) . '.' . ($pay['can_buy'] ? ' Top up to continue.' : '')];
            }
        }

        return null;
    }

    private function isAgentOfAgency(Property $property): bool
    {
        $owner = $property->portal_user_id ? PortalUser::find($property->portal_user_id) : null;

        return (bool) $owner && $owner->listingOwner()->id !== $owner->id;
    }

    /** The gallery photos a walkthrough uses, in display order (all of them unless max_photos is set). */
    public function photosFor(Property $property): array
    {
        $max = (int) config('walkthrough.max_photos');

        return $max > 0 ? array_slice($property->galleryNumbers(), 0, max(2, $max)) : $property->galleryNumbers();
    }

    /** Clips, film length and approximate xAI cost for this listing's photos. */
    public function estimate(Property $property): array
    {
        $clips = max(0, count($this->photosFor($property)) - 1);
        $seconds = $clips * (int) config('walkthrough.segment_seconds');

        return ['photos' => $clips ? $clips + 1 : 0, 'clips' => $clips, 'seconds' => $seconds, 'usd' => round($seconds * (float) config('walkthrough.usd_per_second'), 2)];
    }

    /**
     * Queues a new run. Inside the plan's monthly allowance it's included; past it the cost in credits
     * is spent from the account's wallet now (refunded if the film fails — see refund()).
     */
    public function create(Property $property, ?PortalUser $requestedBy, bool $admin = false): PropertyWalkthrough
    {
        $photos = $this->photosFor($property);
        $account = $this->account($property, $admin);

        $run = DB::transaction(function () use ($property, $photos, $account, $requestedBy, $admin) {
            // One start at a time per listing, checked again here: a double click must not make (and charge for) two films.
            // And one decision at a time per account, so two requests can't both take the last included run.
            $this->lockOwner($property->id, $account?->id);
            $spend = null;
            $credits = 0;
            // A locking read sees a run another request has just committed, even inside an outer transaction.
            $running = PropertyWalkthrough::where('property_id', $property->id)
                ->whereIn('status', [PropertyWalkthrough::QUEUED, PropertyWalkthrough::GENERATING])->lockForUpdate()->exists();
            if ($blocker = $running ? 'A walkthrough is already being made for this listing.' : ($this->block($property, $admin, lock: true)['message'] ?? null)) {
                throw ValidationException::withMessages(['walkthrough' => $blocker]);
            }
            if ($account) {
                $pay = $this->payment($property, lock: true);
                if ($pay['mode'] === 'credits') {
                    $credits = $pay['credits'];
                    $estimate = $this->estimate($property);
                    $spend = app(CreditService::class)->spend($requestedBy ?? $account, $credits, 'walkthrough',
                        "Cinematic walkthrough ({$estimate['photos']} photos, {$estimate['seconds']}s)", $property);
                }
            }

            return PropertyWalkthrough::create([
                'property_id' => $property->id,
                'portal_user_id' => $account?->id,
                'requested_by' => $requestedBy?->id,
                'credit_transaction_id' => $spend?->id,
                'credits' => $credits,
                'status' => PropertyWalkthrough::QUEUED,
                'photos' => $photos,
                'segments' => [],
            ]);
        }, 3); // A deadlock is tried again only when no transaction is open yet. A CRM request already has one
        // (AtomicAdminChanges): there the whole request is rolled back, nothing is charged, and the user can start again.
        \App\Jobs\StartPropertyWalkthrough::dispatch($run->id);

        return $run;
    }

    /** Locks the listing, then the account: always in this order (and before the run), so a start and a refund can't block each other. */
    private function lockOwner(?int $propertyId, ?int $accountId): void
    {
        Property::whereKey($propertyId)->lockForUpdate()->first();
        if ($accountId) {
            PortalUser::whereKey($accountId)->lockForUpdate()->first();
        }
    }

    /** Saves the run's next step, unless another worker or "Remove" changed its status first: then false, and nothing is saved. */
    private function advance(PropertyWalkthrough $run, string $from, array $changes): bool
    {
        return DB::transaction(function () use ($run, $from, $changes) {
            $current = PropertyWalkthrough::whereKey($run->id)->lockForUpdate()->first();
            if ($current?->status !== $from) {
                return false;
            }
            $current->update($changes);
            $run->setRawAttributes($current->getAttributes(), true);

            return true;
        });
    }

    /** Marks the run failed and gives its credits back, together. False when it was no longer in $from. */
    private function fail(PropertyWalkthrough $run, string $from, array $changes): bool
    {
        return DB::transaction(function () use ($run, $from, $changes) {
            $this->lockOwner($run->property_id, $run->portal_user_id);
            if (!$this->advance($run, $from, ['status' => PropertyWalkthrough::FAILED] + $changes)) {
                return false;
            }
            $this->refund($run);

            return true;
        }, 3);
    }

    /** Gives a failed credit-paid run its credits back (once). Runs inside fail(), which holds the run's lock. */
    private function refund(PropertyWalkthrough $run): void
    {
        if (!$run->credit_transaction_id || $run->refunded_at) {
            return;
        }
        $spend = CreditTransaction::find($run->credit_transaction_id);
        if ($spend) {
            app(CreditService::class)->refund($spend, 'Cinematic walkthrough could not be made — credits returned');
        }
        $run->forceFill(['refunded_at' => now()])->save();
    }

    /** Starts every clip with xAI, then hands over to the poller. */
    public function start(PropertyWalkthrough $run): void
    {
        $property = $run->property;
        if (!$property || $run->status !== PropertyWalkthrough::QUEUED) {
            return;
        }
        $photos = $run->photos;
        $segments = [];
        try {
            $prompt = $this->prompt($property);
            for ($i = 0; $i < count($photos) - 1; $i++) {
                $segments[] = [
                    'index' => $i,
                    'from' => $photos[$i],
                    'to' => $photos[$i + 1],
                    'request_id' => $this->video->start($this->frame($property, $photos[$i]), $this->frame($property, $photos[$i + 1]), $prompt),
                    'status' => 'pending',
                ];
            }
        } catch (Throwable $e) {
            Log::warning('Walkthrough start failed', ['run' => $run->id, 'error' => $e->getMessage()]);
            $this->fail($run, PropertyWalkthrough::QUEUED, ['segments' => $segments, 'error' => mb_strimwidth($e->getMessage(), 0, 480, '…')]);

            return;
        }
        if ($this->advance($run, PropertyWalkthrough::QUEUED, ['status' => PropertyWalkthrough::GENERATING, 'segments' => $segments])) {
            PollPropertyWalkthrough::dispatch($run->id)->delay(now()->addSeconds(30));
        }
    }

    /**
     * One poll round. Returns true while clips are still being made (the job re-queues itself).
     * One round at a time per run: another poll job for it only looks again later, so no clip is
     * downloaded or joined twice. The lock outlasts the job's timeout, as a killed worker can't release it.
     */
    public function poll(PropertyWalkthrough $run): bool
    {
        $lock = Cache::lock("walkthrough-poll:{$run->id}", 660);
        if (!$lock->get()) {
            return true;
        }
        try {
            return $this->pollClips($run->refresh());
        } finally {
            $lock->release();
        }
    }

    private function pollClips(PropertyWalkthrough $run): bool
    {
        if ($run->status !== PropertyWalkthrough::GENERATING) {
            return false;
        }
        $segments = $run->segments ?? [];
        $cost = $run->cost_ticks;
        $failed = null;

        foreach ($segments as &$segment) {
            if ($segment['status'] !== 'pending') {
                continue;
            }
            try {
                $result = $this->video->check($segment['request_id']);
            } catch (Throwable $e) {
                // xAI didn't answer: stays pending for the next round (the timeout below still applies).
                Log::warning('Walkthrough clip check failed', ['run' => $run->id, 'error' => $e->getMessage()]);
                continue;
            }
            if ($result['status'] === 'done' && $result['url']) {
                try {
                    $segment['path'] = $this->storeClip($run, $segment['index'], $this->video->download($result['url']));
                    $segment['status'] = 'done';
                    $cost += $result['cost_ticks'];
                } catch (Throwable $e) {
                    // Stays pending: the video URL is usually still valid on the next round.
                    Log::warning('Walkthrough clip download failed', ['run' => $run->id, 'error' => $e->getMessage()]);
                }
            } elseif ($result['status'] === 'failed') {
                $segment['status'] = 'failed';
                $segment['error'] = $result['error'];
                $failed = 'A clip could not be made: ' . ($result['error'] ?: 'unknown error');
            }
        }
        unset($segment);

        $allDone = collect($segments)->every(fn ($s) => $s['status'] === 'done');
        $timedOut = $this->timedOut($run);

        if ($allDone) {
            if ($this->advance($run, PropertyWalkthrough::GENERATING, ['segments' => $segments, 'cost_ticks' => $cost, 'status' => PropertyWalkthrough::READY, 'completed_at' => now(), 'error' => null])) {
                $this->joinClips($run);
                $this->retireOlder($run);
            } else {
                $this->discardClips($run, $segments);
            }

            return false;
        }
        if ($failed || $timedOut) {
            $this->fail($run, PropertyWalkthrough::GENERATING, ['segments' => $segments, 'cost_ticks' => $cost, 'error' => $failed ?: 'Timed out waiting for the clips.']);
            $this->discardClips($run, $segments);

            return false;
        }
        if (!$this->advance($run, PropertyWalkthrough::GENERATING, ['segments' => $segments, 'cost_ticks' => $cost])) {
            $this->discardClips($run, $segments);

            return false;
        }

        return true;
    }

    /** Deletes a round's clips when the run has failed or was removed (kept when it is ready or still being made). */
    private function discardClips(PropertyWalkthrough $run, array $segments): void
    {
        if (!in_array($run->fresh()?->status, [PropertyWalkthrough::READY, PropertyWalkthrough::GENERATING], true)) {
            $run->segments = $segments;
            $this->deleteFiles($run);
        }
    }

    /**
     * A start or poll job died (crash, worker timeout). While the clips can still finish, polling goes on;
     * otherwise the run fails and its credits go back, so the listing isn't stuck on "being made".
     */
    public function jobFailed(int $runId): void
    {
        $run = PropertyWalkthrough::find($runId);
        if (!$run || !$run->isRunning()) {
            return;
        }
        if ($run->status === PropertyWalkthrough::GENERATING && !$this->timedOut($run)) {
            PollPropertyWalkthrough::dispatch($run->id)->delay(now()->addMinute());

            return;
        }
        if ($this->fail($run, $run->status, ['error' => 'The film could not be made. Please try again.'])) {
            rescue(fn () => $this->deleteFiles($run));
        }
    }

    private function timedOut(PropertyWalkthrough $run): bool
    {
        return $run->created_at->lt(now()->subMinutes((int) config('walkthrough.timeout_minutes')));
    }

    /** Removes a listing's walkthrough (all runs and clips). */
    public function remove(Property $property): void
    {
        foreach ($property->walkthroughs()->get() as $run) {
            $this->deleteFiles($run);
            $run->update(['status' => PropertyWalkthrough::REPLACED, 'segments' => [], 'video_url' => null]);
        }
    }

    /**
     * For a listing that is being deleted: its films' files go too, once the delete is saved (ManagedFiles).
     * The locks wait for a poll round that is saving clips; one that saves later finds no run and deletes its own.
     */
    public function deleteFilesWithListing(Property $property): void
    {
        $this->lockOwner($property->id, null);
        $files = app(ManagedFiles::class);
        foreach ($property->walkthroughs()->lockForUpdate()->get() as $run) {
            $this->filesOf($run)->each(fn ($path) => $files->delete($path));
        }
    }

    private function retireOlder(PropertyWalkthrough $run): void
    {
        PropertyWalkthrough::where('property_id', $run->property_id)->where('id', '<', $run->id)
            ->where('status', '!=', PropertyWalkthrough::REPLACED)->get()
            ->each(function (PropertyWalkthrough $old) {
                $this->deleteFiles($old);
                $old->update(['status' => PropertyWalkthrough::REPLACED, 'video_url' => null]);
            });
    }

    /** Saves one clip: Cloudinary (returns its URL) when configured, else the public disk (returns the path). */
    public function storeClip(PropertyWalkthrough $run, int $index, string $bytesOrSource, bool $isSource = false): string
    {
        $path = $this->clipPath($run, $index + 1);
        if (CloudinaryMedia::enabled()) {
            $cloudinary = app(CloudinaryMedia::class);

            return $isSource ? $cloudinary->uploadFile($bytesOrSource, $path) : $cloudinary->uploadContents($bytesOrSource, $path);
        }
        Storage::disk('public')->put($path, $isSource ? file_get_contents($bytesOrSource) : $bytesOrSource);

        return $path;
    }

    /**
     * Joins a ready run's Cloudinary clips into one video (Cloudinary fl_splice, made once and saved
     * as its own asset), stores it in video_url and deletes the separate clips. Leaves the clips in
     * place (played back to back) if anything fails. Returns true when the run has one video.
     */
    public function joinClips(PropertyWalkthrough $run): bool
    {
        if ($run->video_url) {
            return true;
        }
        $urls = collect($run->segments ?? [])->sortBy('index')->pluck('path')->filter()->values();
        if ($urls->isEmpty() || !CloudinaryMedia::enabled() || $urls->contains(fn ($u) => !CloudinaryMedia::isCloudinaryUrl($u))) {
            return false;
        }
        $cloudinary = app(CloudinaryMedia::class);

        try {
            if ($urls->count() === 1) {
                $video = $urls[0];
            } else {
                $ids = $urls->map(fn ($u) => $cloudinary->parseUrl($u)['public_id'] ?? null);
                if ($ids->contains(null)) {
                    return false;
                }
                // Clips can differ in shape (portrait / landscape) and splicing needs one size: each is
                // cropped to 16:9 first, as the player's object-fit: cover showed them anyway.
                $size = 'w_1280,h_720,c_fill';
                $layers = $ids->slice(1)->map(fn ($id) => 'l_video:' . str_replace('/', ':', $id) . ",fl_splice,{$size}/fl_layer_apply")->implode('/');
                $spliced = 'https://res.cloudinary.com/' . config('services.cloudinary.cloud_name') . "/video/upload/{$size}/{$layers}/{$ids[0]}.mp4";
                $video = $cloudinary->uploadFile($spliced, $this->clipPath($run));
            }
        } catch (Throwable $e) {
            Log::warning('Walkthrough clips could not be joined', ['run' => $run->id, 'error' => $e->getMessage()]);

            return false;
        }

        $segments = collect($run->segments ?? [])
            ->map(fn ($segment) => ($segment['path'] ?? null) === $video ? $segment : ['path' => null] + $segment)->all();
        if (!$this->advance($run, PropertyWalkthrough::READY, ['video_url' => $video, 'segments' => $segments])) {
            // The listing was deleted, or the film removed, while the clips were being joined.
            $urls->push($video)->unique()->each(fn ($url) => $cloudinary->delete($url));

            return false;
        }
        $urls->reject(fn ($url) => $url === $video)->each(fn ($url) => $cloudinary->delete($url));

        return true;
    }

    /** walkthroughs/{ref}/{run}.mp4 for the joined film, walkthroughs/{ref}/{run}-{n}.mp4 for clip n. */
    private function clipPath(PropertyWalkthrough $run, ?int $number = null): string
    {
        return 'walkthroughs/' . $run->property->reference_no . '/' . $run->id . ($number ? '-' . $number : '') . '.mp4';
    }

    /** Every stored file of a run: its clips and the joined film. */
    private function filesOf(PropertyWalkthrough $run): Collection
    {
        return collect($run->segments ?? [])->pluck('path')->push($run->video_url)->filter()->unique()->values();
    }

    private function deleteFiles(PropertyWalkthrough $run): void
    {
        [$remote, $local] = $this->filesOf($run)->partition(fn ($p) => CloudinaryMedia::isCloudinaryUrl($p));
        $remote->each(fn ($url) => app(CloudinaryMedia::class)->delete($url));
        if ($local->isNotEmpty()) {
            Storage::disk('public')->delete($local->values()->all());
        }
    }

    /** A photo as a frame: Cloudinary photos by URL, local ones as a data: URL (not reachable from xAI). */
    private function frame(Property $property, int $number): string
    {
        $file = $property->reference_no . '-' . $number . '.jpeg';
        if (CloudinaryMedia::isCloudinaryUrl((string) $property->image_path)) {
            return rtrim($property->image_path, '/') . '/' . $file;
        }
        $path = $this->gallery->relativeFolder((string) $property->image_path) . '/' . $file;
        $bytes = Storage::disk('public')->get($path);
        if ($bytes === null) {
            throw new \RuntimeException("Photo {$number} is missing.");
        }

        return 'data:image/jpeg;base64,' . base64_encode($bytes);
    }

    private function prompt(Property $property): string
    {
        $type = trim((string) $property->filterLabel('property_type', 'en'));

        return trim(config('walkthrough.prompt') . ($type !== '' ? " The property is a {$type}." : ''));
    }
}
