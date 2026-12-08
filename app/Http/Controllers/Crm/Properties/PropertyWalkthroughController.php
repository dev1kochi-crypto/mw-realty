<?php

namespace App\Http\Controllers\Crm\Properties;

use App\Http\Controllers\Crm\Concerns\ScopesListings;
use App\Services\Walkthrough\WalkthroughService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * @group CRM Properties — Cinematic walkthrough
 *
 * An AI-made film that moves through the listing from photo to photo (xAI Grok Imagine video): each
 * pair of consecutive gallery photos becomes one clip, and the property page plays them back to back.
 * Uses every gallery photo in display order. Making one takes a few minutes —
 * poll `GET` until `status` is `ready` or `failed`. Generations are limited per account per month.
 */
class PropertyWalkthroughController extends Controller
{
    use ScopesListings;

    /**
     * Walkthrough status
     *
     * `walkthrough` is null when none was made. `can_create` / `blocker` say whether a new one can start.
     *
     * @response 200 {"enabled": true, "walkthrough": {"id": 3, "status": "generating", "progress": {"done": 2, "total": 5}}, "can_create": false, "blocker": "A walkthrough is already being made for this listing.", "usage": {"used": 1, "limit": 5}, "photos": 6, "estimate": {"photos": 6, "clips": 5, "seconds": 25, "usd": 2}}
     */
    public function show($id, WalkthroughService $service)
    {
        $property = $this->findAccessible($id);

        return response()->json($this->state($property, $service));
    }

    /**
     * Create a walkthrough
     *
     * Starts a new film (replacing the current one once it is ready).
     *
     * @response 422 {"message": "Add at least 2 photos to make a walkthrough."}
     */
    public function store(Request $request, $id, WalkthroughService $service)
    {
        $property = $this->findAccessible($id);
        if ($blocker = $service->blocker($property)) {
            return response()->json(['message' => $blocker], 422);
        }
        $service->create($property, $request->user()?->id);

        return response()->json($this->state($property->fresh(), $service));
    }

    /**
     * Remove the walkthrough
     *
     * Deletes the film from the listing (it no longer shows on the property page).
     */
    public function destroy($id, WalkthroughService $service)
    {
        $property = $this->findAccessible($id);
        $service->remove($property);

        return response()->json($this->state($property->fresh(), $service));
    }

    private function state($property, WalkthroughService $service): array
    {
        $latest = $service->latest($property);
        $block = $service->block($property);

        return [
            'enabled' => $service->enabled(),
            'walkthrough' => $latest?->setRelation('property', $property)->toPublic(withCost: true),
            'can_create' => $block === null,
            'blocker' => $block['message'] ?? null,
            'blocker_code' => $block['code'] ?? null, // off | photos | running | limit
            // For the form's own estimate while new photos are still unsaved.
            'segment_seconds' => (int) config('walkthrough.segment_seconds'),
            'usd_per_second' => (float) config('walkthrough.usd_per_second'),
            'max_photos' => (int) config('walkthrough.max_photos'), // 0 = all
            'usage' => $service->usage($property),
            'photos' => count($property->galleryNumbers()),
            'estimate' => $service->estimate($property), // {photos, clips, seconds, usd} for a new run
        ];
    }
}
