<?php

namespace App\Http\Controllers\Crm\Properties;

use App\Http\Controllers\Crm\Concerns\ScopesListings;
use App\Services\PropertyGallery;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * @group CRM Properties — Gallery
 *
 * A listing's saved photos — `{reference_no}-{n}.jpeg`, shown in `image_sequence` order. New photos
 * are uploaded with the listing form (images[]).
 */
class PropertyGalleryController extends Controller
{
    use ScopesListings;

    /**
     * Preview a photo as it will be saved
     *
     * The listing form's photo editor (crop / compress) sends the edited photo here and shows the result:
     * the same JPEG conversion and watermark the gallery applies on upload (the listing owner's active
     * watermark, else MW Realty's default). Nothing is stored.
     *
     * @bodyParam image file required The photo (JPEG, PNG or WebP), max 8 MB.
     * @bodyParam property_id integer When editing a saved listing — its owner's watermark is used. No-example
     *
     * @response 200 scenario="The watermarked JPEG" (binary image/jpeg)
     */
    public function preview(Request $request, \App\Services\Watermark $watermark)
    {
        $data = $request->validate([
            'image' => 'required|file|max:8192|mimetypes:image/jpeg,image/png,image/webp',
            'property_id' => 'nullable|integer',
        ]);
        $owner = !empty($data['property_id']) ? $this->findAccessible($data['property_id'])->owner : ($this->effectiveOwner() ?? $this->owner());

        return response(PropertyGallery::jpeg($request->file('image')->getRealPath(), $watermark->activeSettings($owner)), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Delete a photo
     *
     * `number` is the gallery position suffix from the filename ({reference_no}-{number}.jpeg).
     */
    public function destroy($id, $number, PropertyGallery $gallery)
    {
        $property = $this->findAccessible($id);
        $number = (int) $number;
        $numbers = $property->galleryNumbers();

        if (in_array($number, $numbers, true) && $property->image_path) {
            $gallery->delete($property->image_path, $property->reference_no . '-' . $number . '.jpeg');
        }
        $property->update(['image_sequence' => implode(',', array_values(array_diff($numbers, [$number])))]);

        return response()->json(['success' => true]);
    }

    /**
     * Delete every photo
     *
     * Removes the whole per-listing image folder in one go.
     */
    public function destroyAll($id, PropertyGallery $gallery)
    {
        $property = $this->findAccessible($id);
        if ($property->image_path) {
            $gallery->deleteAll($property->image_path);
        }
        $property->update(['image_sequence' => null]);

        return response()->json(['success' => true]);
    }

    /**
     * Reorder photos
     *
     * Filenames never change — this rewrites the display order (the first photo is the featured one).
     *
     * @bodyParam order integer[] required Photo numbers in the new order. Example: [3, 1, 2]
     */
    public function reorder(Request $request, $id)
    {
        $property = $this->findAccessible($id);
        $request->validate(['order' => 'required|array', 'order.*' => 'integer']);

        $submitted = array_map('intval', $request->input('order'));
        $valid = array_values(array_intersect($submitted, $property->galleryNumbers()));
        $property->update(['image_sequence' => implode(',', $valid)]);

        return response()->json(['success' => true]);
    }
}
