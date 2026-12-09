<?php

namespace App\Console\Commands;

use App\Models\PropertyWalkthrough;
use App\Services\CloudinaryMedia;
use App\Services\Walkthrough\WalkthroughService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * One-off: moves ready walkthroughs whose clips are still on the public disk to Cloudinary, joins
 * each into one video (video_url) and deletes the separate clips. With --cleanup it also deletes
 * leftover files in storage/app/public/walkthroughs that no ready walkthrough uses.
 *
 * A clip missing on this machine is read from --from (e.g. the demo server's URL). Prints the SQL
 * to apply the same change to another copy of the database.
 */
class MoveWalkthroughsToCloudinary extends Command
{
    protected $signature = 'walkthroughs:to-cloudinary
        {--from= : Site URL to read clips from when the file is not on this machine (e.g. https://mw.realty.mightywarnersdemo.com)}
        {--cleanup : Also delete unused files in storage/app/public/walkthroughs}';

    protected $description = 'Move walkthrough clips to Cloudinary as one joined video per walkthrough';

    public function handle(WalkthroughService $service): int
    {
        if (!CloudinaryMedia::enabled()) {
            $this->error('Cloudinary is not configured.');

            return self::FAILURE;
        }
        $from = rtrim((string) $this->option('from'), '/');
        $disk = Storage::disk('public');
        $sql = [];

        $runs = PropertyWalkthrough::with('property')->where('status', PropertyWalkthrough::READY)->whereNull('video_url')->get();
        foreach ($runs as $run) {
            $this->line("Walkthrough #{$run->id} ({$run->property?->reference_no})");
            $segments = $run->segments ?? [];
            $moved = [];

            foreach ($segments as &$segment) {
                $path = $segment['path'] ?? null;
                if (!$path || CloudinaryMedia::isCloudinaryUrl($path)) {
                    continue;
                }
                $source = $disk->exists($path) ? $disk->path($path) : ($from ? $from . '/storage/' . ltrim($path, '/') : null);
                if (!$source) {
                    $this->warn("  clip {$path} is not on this machine — pass --from=<site URL>");
                    continue 2;
                }
                $segment['path'] = $service->storeClip($run, (int) $segment['index'], $source, true);
                $moved[] = $path;
                $this->line("  uploaded {$path}");
            }
            unset($segment);

            $run->update(['segments' => $segments]);
            if (!$service->joinClips($run->fresh('property'))) {
                $this->warn('  clips are on Cloudinary but could not be joined — they play one after another');
            }
            $run->refresh();
            $disk->delete(array_values(array_filter($moved, fn ($p) => $disk->exists($p))));
            $this->info('  video: ' . ($run->video_url ?? 'clips only'));

            $sql[] = sprintf(
                "UPDATE property_walkthroughs SET video_url = %s, segments = %s, updated_at = NOW() WHERE id = %d;",
                $run->video_url ? $this->quote($run->video_url) : 'NULL',
                $this->quote(json_encode($run->segments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
                $run->id,
            );
        }

        if ($this->option('cleanup')) {
            $used = PropertyWalkthrough::where('status', PropertyWalkthrough::READY)->get()
                ->flatMap(fn ($r) => collect($r->segments ?? [])->pluck('path'))->filter()->all();
            $unused = array_diff($disk->allFiles('walkthroughs'), $used);
            $disk->delete(array_values($unused));
            $this->line('Deleted ' . count($unused) . ' unused file(s) in storage/app/public/walkthroughs.');
        }

        if ($sql) {
            $this->newLine();
            $this->line('-- SQL for another copy of the database (run php artisan migrate there first, or the ALTER below):');
            $this->line("-- ALTER TABLE property_walkthroughs ADD COLUMN video_url VARCHAR(500) NULL AFTER segments;");
            foreach ($sql as $line) {
                $this->line($line);
            }
        } else {
            $this->info('Nothing to move.');
        }

        return self::SUCCESS;
    }

    private function quote(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }
}
