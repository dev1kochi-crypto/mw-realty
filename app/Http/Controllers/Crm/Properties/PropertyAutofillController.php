<?php

namespace App\Http\Controllers\Crm\Properties;

use App\Services\Properties\PropertyAutofill;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use RuntimeException;

/**
 * @group CRM Properties
 */
class PropertyAutofillController extends Controller
{
    /**
     * Auto-fill from a document
     *
     * Reads a brochure, listing sheet, permit or a photo / scan of one with AI and returns the listing
     * form's fields it found — nothing is saved; the form shows them for review before applying.
     * `fields`: scalar and select fields (select values are the form's own option values);
     * `translations`: title, description, key_features, address, community, city, country in `language`;
     * `lists`: amenities / easy_access / property_attributes values. A scanned PDF (no text inside)
     * is refused with a message — send its pages as images instead.
     *
     * @bodyParam document file required PDF, JPG, PNG or WebP, max 10 MB.
     * @bodyParam language string The form's source language. Example: en
     *
     * @response 200 {"fields": {"listing_type": "sale", "property_type": "apartment", "bedrooms": "2", "price": "1450000"}, "translations": {"title": "Bright 2BR with Marina view"}, "lists": {"amenities": ["balcony", "pool"]}, "found": 7, "source": "pdf"}
     * @response 422 {"message": "This PDF is a scan (no text inside). Upload the pages as photos or screenshots (JPG / PNG) instead."}
     */
    public function __invoke(Request $request, PropertyAutofill $autofill)
    {
        $data = $request->validate([
            'document' => 'required|file|max:10240|mimes:pdf,jpg,jpeg,png,webp',
            'language' => 'nullable|string|max:10',
        ]);

        try {
            return response()->json($autofill->extract($request->file('document'), $data['language'] ?? 'en'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
