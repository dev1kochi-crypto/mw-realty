<?php

namespace App\Services\Walkthrough;

use App\Jobs\PollPropertyWalkthrough;
use App\Models\Property;
use App\Models\PropertyWalkthrough;
use App\Services\CloudinaryMedia;
use App\Services\PropertyGallery;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Builds a listing's cinematic walkthrough: every gallery photo in display order (or the first `max_photos`),
 * one Grok clip per consecutive pair (first frame = photo N, last frame = photo N+1), clips copied
 * to storage/app/public/walkthroughs/{reference_no}/. The property page plays them back to back.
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

    /** Runs this month for the listing owner, and the limit (null = unlimited / admin listing). */
    public function usage(Property $property): array
    {
        $limit = (int) config('walkthrough.monthly_limit');
        if (!$property->portal_user_id || $limit <= 0) {
            return ['used' => null, 'limit' => null];
        }
        $used = PropertyWalkthrough::where('portal_user_id', $property->portal_user_id)
            ->where('created_at', '>=', now()->startOfMonth())
            ->whereNotIn('status', [PropertyWalkthrough::FAILED])
            ->count();

        return ['used' => $used, 'limit' => $limit];
    }

    /** Why a new run can't start, or null. */
    public function blocker(Property $property): ?string
    {
        return $this->block($property)['message'] ?? null;
    }

    /** {code: off | photos | running | limit, message} or null. "photos" clears once the form's new photos are saved. */
    public function block(Property $property): ?array
    {
        if (!$this->enabled()) {
            return ['code' => 'off', 'message' => 'Walkthroughs are switched off.'];
        }
        if ($this->latest($property)?->isRunning()) {
            return ['code' => 'running', 'message' => 'A walkthrough is already being made for this listing.'];
        }
        $usage = $this->usage($property);
        if ($usage['limit'] !== null && $usage['used'] >= $usage['limit']) {
            return ['code' => 'limit', 'message' => "You've used all {$usage['limit']} walkthroughs for this month."];
        }
        if (count($property->galleryNumbers()) < 2) {
            return ['code' => 'photos', 'message' => 'Add at least 2 photos to make a walkthrough.'];
        }

        return null;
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

    public function create(Property $property, ?int $requestedBy): PropertyWalkthrough
    {
        $photos = $this->photosFor($property);
        $run = PropertyWalkthrough::create([
            'property_id' => $property->id,
            'portal_user_id' => $property->portal_user_id,
            'requested_by' => $requestedBy,
            'status' => PropertyWalkthrough::QUEUED,
            'photos' => $photos,
            'segments' => [],
        ]);
        \App\Jobs\StartPropertyWalkthrough::dispatch($run->id);

        return $run;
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
            $run->update(['status' => PropertyWalkthrough::FAILED, 'segments' => $segments, 'error' => mb_strimwidth($e->getMessage(), 0, 480, '…')]);

            return;
        }
        $run->update(['status' => PropertyWalkthrough::GENERATING, 'segments' => $segments]);
        PollPropertyWalkthrough::dispatch($run->id)->delay(now()->addSeconds(30));
    }

    /** One poll round. Returns true while clips are still being made (the job re-queues itself). */
    public function poll(PropertyWalkthrough $run): bool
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
            $result = $this->video->check($segment['request_id']);
            if ($result['status'] === 'done' && $result['url']) {
                try {
                    $path = 'walkthroughs/' . $run->property->reference_no . '/' . $run->id . '-' . ($segment['index'] + 1) . '.mp4';
                    Storage::disk('public')->put($path, $this->video->download($result['url']));
                    $segment['status'] = 'done';
                    $segment['path'] = $path;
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
        $timedOut = $run->created_at->lt(now()->subMinutes((int) config('walkthrough.timeout_minutes')));

        if ($allDone) {
            $run->update(['segments' => $segments, 'cost_ticks' => $cost, 'status' => PropertyWalkthrough::READY, 'completed_at' => now(), 'error' => null]);
            $this->retireOlder($run);

            return false;
        }
        if ($failed || $timedOut) {
            $run->update(['segments' => $segments, 'cost_ticks' => $cost, 'status' => PropertyWalkthrough::FAILED, 'error' => $failed ?: 'Timed out waiting for the clips.']);
            $this->deleteFiles($run);

            return false;
        }
        $run->update(['segments' => $segments, 'cost_ticks' => $cost]);

        return true;
    }

    /** Removes a listing's walkthrough (all runs and clips). */
    public function remove(Property $property): void
    {
        foreach ($property->walkthroughs()->get() as $run) {
            $this->deleteFiles($run);
            $run->update(['status' => PropertyWalkthrough::REPLACED, 'segments' => []]);
        }
    }

    private function retireOlder(PropertyWalkthrough $run): void
    {
        PropertyWalkthrough::where('property_id', $run->property_id)->where('id', '<', $run->id)
            ->where('status', '!=', PropertyWalkthrough::REPLACED)->get()
            ->each(function (PropertyWalkthrough $old) {
                $this->deleteFiles($old);
                $old->update(['status' => PropertyWalkthrough::REPLACED]);
            });
    }

    private function deleteFiles(PropertyWalkthrough $run): void
    {
        $paths = collect($run->segments ?? [])->pluck('path')->filter()->all();
        if ($paths) {
            Storage::disk('public')->delete($paths);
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
