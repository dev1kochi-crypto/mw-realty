<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One cinematic walkthrough generation run for a listing — see config/walkthrough.php. */
class PropertyWalkthrough extends Model
{
    public const QUEUED = 'queued';
    public const GENERATING = 'generating';
    public const READY = 'ready';
    public const FAILED = 'failed';
    public const REPLACED = 'replaced';

    protected $fillable = ['property_id', 'portal_user_id', 'requested_by', 'credit_transaction_id', 'credits', 'refunded_at', 'status', 'photos', 'segments', 'video_url', 'cost_ticks', 'error', 'completed_at'];

    protected $casts = [
        'photos' => 'array',
        'segments' => 'array',
        'completed_at' => 'datetime',
        'refunded_at' => 'datetime',
        'credits' => 'integer',
    ];

    public function property()
    {
        return $this->belongsTo(Property::class);
    }

    public function isRunning(): bool
    {
        return in_array($this->status, [self::QUEUED, self::GENERATING], true);
    }

    /** Clip URLs in play order (ready runs only). */
    public function clipUrls(): array
    {
        // One joined film (Cloudinary) when there is one; otherwise the clips, played back to back.
        if ($this->video_url) {
            return [$this->video_url];
        }

        return collect($this->segments ?? [])
            ->sortBy('index')
            ->pluck('path')
            ->filter()
            ->map(fn ($path) => media_url($path))
            ->values()
            ->all();
    }

    public function costUsd(): float
    {
        return round($this->cost_ticks / 1e10, 2);
    }

    /** The shape the CRM and the property page read. */
    public function toPublic(bool $withCost = false): array
    {
        $segments = collect($this->segments ?? []);

        return array_filter([
            'id' => $this->id,
            'status' => $this->status,
            'clips' => $this->status === self::READY ? $this->clipUrls() : [],
            'poster' => $this->status === self::READY ? ($this->property?->galleryImages()[0]['url'] ?? null) : null,
            'progress' => ['done' => $segments->where('status', 'done')->count(), 'total' => $segments->count() ?: max(0, count($this->photos ?? []) - 1)],
            'seconds' => $segments->count() * config('walkthrough.segment_seconds'),
            'error' => $this->error,
            'cost_usd' => $withCost ? $this->costUsd() : null,
            'credits' => $withCost && $this->credits ? $this->credits : null, // 0 / absent = included in the plan
            'refunded' => $withCost && $this->refunded_at ? true : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ], fn ($v) => $v !== null);
    }
}
