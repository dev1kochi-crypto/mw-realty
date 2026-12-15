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
     * Reads a brochure, listing sheet, permit or a photo / scan of one — or a pasted property description
     * (`text`) — with AI and returns the listing
     * form's fields it found — nothing is saved; the form shows them for review before applying.
     * `fields`: scalar and select fields (select values are the form's own option values);
     * `translations`: title, description, key_features, address, community, city, country in `language`;
     * `lists`: amenities / easy_access / property_attributes values. A scanned PDF (no text inside)
     * is refused with a message — send its pages as images instead.
     *
     * @bodyParam document file PDF, JPG, PNG or WebP, max 10 MB. Required unless `text` is sent.
     * @bodyParam text string A property description to read instead of a file (max 24,000 characters). Example: Spacious 2 bedroom apartment in Dubai Marina, 1,250 sq.ft, sea view, AED 1.45M.
     * @bodyParam language string The form's source language. Example: en
     *
     * @response 200 {"fields": {"listing_type": "sale", "property_type": "apartment", "bedrooms": "2", "price": "1450000"}, "translations": {"title": "Bright 2BR with Marina view"}, "lists": {"amenities": ["balcony", "pool"]}, "found": 7, "source": "pdf"}
     * @response 422 {"message": "This PDF is a scan (no text inside). Upload the pages as photos or screenshots (JPG / PNG) instead."}
     */
    public function __invoke(Request $request, PropertyAutofill $autofill)
    {
        $data = $request->validate([
            'document' => 'required_without:text|nullable|file|max:10240|mimes:pdf,jpg,jpeg,png,webp',
            'text' => 'required_without:document|nullable|string|max:24000',
            'language' => 'nullable|string|max:10',
        ], [
            'document.required_without' => 'Upload a document or paste a description.',
            'text.required_without' => 'Upload a document or paste a description.',
        ]);
        $language = $data['language'] ?? 'en';

        try {
            return response()->json($request->hasFile('document')
                ? $autofill->extract($request->file('document'), $language)
                : $autofill->extractText((string) $data['text'], $language));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
