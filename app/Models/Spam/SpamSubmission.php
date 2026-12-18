<?php

namespace App\Models\Spam;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Facades\Storage;

/**
 * A website form submission held back by the spam checks — see App\Services\Spam\SpamGuard.
 * Never emailed, never sent to an agent. "Not spam" replays it as a normal submission;
 * anything older than KEEP_DAYS is deleted by the daily `model:prune` run.
 */
class SpamSubmission extends Model
{
    use Prunable;

    public const REVIEW = 'review';
    public const SPAM = 'spam';
    public const KEEP_DAYS = 90;
    /** Private-disk folder for held uploads (careers CVs). */
    public const FILES_DIR = 'spam-uploads';

    protected $guarded = [];

    protected $casts = [
        'reasons' => 'array',
        'payload' => 'array',
        'files' => 'array',
        'meta' => 'array',
    ];

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    protected function pruning(): void
    {
        $this->deleteFiles();
    }

    /** Deletes the entry and any upload it held. */
    public function remove(): void
    {
        $this->deleteFiles();
        $this->delete();
    }

    /**
     * Block sender: their email / phone counts as spam from now on (and stops being trusted);
     * this entry moves to the Spam tab. False when it has no email or phone to block.
     */
    public function blockSender(): bool
    {
        $added = SpamRule::add(SpamRule::BLOCKED_SENDER, $this->email);
        $added = SpamRule::add(SpamRule::BLOCKED_SENDER, $this->phone) || $added;
        $keys = array_filter([SpamRule::senderKey($this->email), SpamRule::senderKey($this->phone)]);
        if ($keys) {
            SpamRule::where('type', SpamRule::TRUSTED_SENDER)->whereIn('value', $keys)->get()->each->delete();
        }
        $this->update(['status' => self::SPAM]);

        return $added;
    }

    /** Everything held — part of the Website Leads menu badge. */
    public static function heldCount(): int
    {
        return static::count();
    }

    public function deleteFiles(): void
    {
        foreach ((array) $this->files as $file) {
            if (!empty($file['path'])) {
                Storage::disk('local')->delete($file['path']);
            }
        }
    }
}
