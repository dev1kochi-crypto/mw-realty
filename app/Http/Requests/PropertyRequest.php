<?php

namespace App\Http\Requests;

use App\Models\CmsKit\Language;
use App\Models\Filter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PropertyRequest extends FormRequest
{
    /** Brochure / floor-plan file types: PDF, images and office documents. */
    public const BROCHURE_EXTENSIONS = 'pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,ppt,pptx';

    public function authorize(): bool { return true; } // The controller scopes ownership before persistence.

    public function rules(): array
    {
        $rules = [
            'translations' => 'required|array|min:1|max:30',
            'translations.*' => 'required|array:title,key_features,description,address,community,city,country',
            'translations.*.title' => 'required|string|max:255',
            'translations.*.key_features' => 'nullable|string|max:5000',
            'translations.*.description' => 'nullable|string|max:100000',
            'translations.*.address' => 'required|string|max:1000',
            'translations.*.community' => 'nullable|string|max:255',
            'translations.*.city' => 'required|string|max:255',
            'translations.*.country' => 'required|string|max:255',
            // Unique by construction: the controller adds the reference no (Property::makeSlug).
            'slug' => ['required', 'alpha_dash', 'max:200'],
            // Displayed read-only as a preview; the controller accepts only an unused RERA-prefixed value.
            'reference_no' => 'nullable|string|max:255',
            'rera_id' => 'nullable|string|max:255',
            // DLD compliance (Compliance tab). Optional to save a draft; ListingComplianceService decides
            // whether the listing is complete enough to be reviewed. One DLD permit = one listing.
            'permit_number' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9\-\/]+$/', Rule::unique('properties', 'permit_number')->ignore($this->route('id'))],
            'permit_expires_at' => 'nullable|date_format:Y-m-d',
            'permit_qr' => 'nullable|image|max:2048',
            'permit_verification_url' => 'nullable|url:https,http|max:2048',
            'postal_code' => 'nullable|string|max:50',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'bedrooms' => 'nullable|integer|min:0|max:1000',
            'bathrooms' => 'nullable|integer|min:0|max:1000',
            'sqft' => 'nullable|integer|min:0|max:4294967295',
            'price' => 'required|numeric|min:0|max:9999999999999.99',
            'currency' => 'sometimes|required|string|size:3|alpha',
            'image' => 'nullable|image|max:4096',
            'image_alt' => 'nullable|string|max:255',
            'brochure' => 'nullable|file|extensions:' . self::BROCHURE_EXTENSIONS . '|max:20480',
            'images' => 'nullable|array|max:30',
            'images.*' => 'required|image|max:4096',
            // Amenities / Easy Access / Attributes: option codes from Master › Property Options (see the loop below).
            'amenities' => 'nullable|array|max:200',
            'easy_access' => 'nullable|array|max:200',
            'property_attributes' => 'nullable|array|max:200',
            'rental_period' => 'nullable|string|max:50',
            // Permit flow (App\Support\PermitRules / App\Services\Permits\PermitVerifier).
            'permit_type' => ['nullable', Rule::in(\App\Support\PermitRules::DUBAI_TYPES)],
            'permit_city' => ['nullable', Rule::in(array_keys(\App\Support\PermitRules::NORTHERN_CITIES))],
            'permit_token' => 'nullable|string|max:64',
            'availability' => 'nullable|in:immediately,from_date',
            'available_dates' => 'nullable|array|max:60|required_if:availability,from_date',
            'available_dates.*' => 'date_format:Y-m-d',
            'developer' => 'nullable|string|max:255',
            'unit_number' => 'nullable|string|max:100',
            'owner_name' => 'nullable|string|max:255',
            'upgraded' => 'nullable|boolean',
            'video_tour_url' => 'nullable|url|max:2048',
            'cheques' => 'nullable|integer|min:1|max:12',
            'payment_plan' => 'nullable|json|max:5000',
            'handover_date' => 'nullable|string|max:40',
            'year_built' => 'nullable|integer|min:1800|max:2200',
            'floor' => 'nullable|string|max:255',
            'parking' => 'nullable|integer|min:0|max:10000',
            'garage' => 'nullable|integer|min:0|max:1000',
            'direct_from_owner' => 'nullable|string|max:255',
            'security_deposit' => 'nullable|numeric|min:0|max:9999999999999.99',
            'virtual_tour_url' => 'nullable|url|max:2048',
            'view' => 'nullable|string|max:255',
            'floor_plans' => 'nullable|array|max:50',
            'floor_plans.*.label' => 'nullable|string|max:255',
            'floor_plans.*.size_from' => 'nullable|integer|min:0',
            'floor_plans.*.size_to' => 'nullable|integer|min:0',
            'floor_plans.*.image' => 'nullable|image|max:4096',
            'floor_plans.*.existing_image' => 'nullable|string',
            'floor_plan_file' => 'nullable|file|max:10240',
            'nearby_places' => 'nullable|array|max:100',
            'nearby_places.*' => 'integer|exists:nearby_places,id',
            'published_at' => 'nullable|date',
            'order_index' => 'nullable|integer|min:0',
            'metadata' => 'nullable|array',
            'metadata.meta_title' => 'nullable|string|max:255',
            'metadata.meta_description' => 'nullable|string|max:500',
            'metadata.meta_keywords' => 'nullable|string|max:500',
            'metadata.canonical_url' => 'nullable|url|max:2048',
            'metadata.og_title' => 'nullable|string|max:255',
            'metadata.og_description' => 'nullable|string|max:500',
            'metadata.other_meta_tags' => 'nullable|string',
            'metadata_og_image' => 'nullable|image|max:4096',
        ];
        foreach (Language::active()->pluck('code') as $locale) $rules["translations.{$locale}.title"] = 'required|string|max:255';
        $requiredSelectKeys = ['property_type', 'listing_type', 'category', 'location'];
        foreach (Filter::SELECT_KEYS as $key) {
            $filterId = Filter::where('key', $key)->where('status', true)->value('id');
            $presence = in_array($key, $requiredSelectKeys, true) ? 'required' : 'nullable';
            $rules[$key] = [$presence, 'string', 'max:255', Rule::exists('filter_values', 'value')->where('filter_id', $filterId ?? 0)->where('status', true)];
        }
        // Form-only dropdowns and checkbox lists: any option of the list (an option switched off later
        // stays valid on listings that already have it).
        foreach ([Filter::EMIRATE_KEY => 'emirate', Filter::RENTAL_PERIOD_KEY => 'rental_period'] + Filter::ICON_LISTS as $key => $field) {
            $filterId = Filter::where('key', $key)->value('id');
            $exists = Rule::exists('filter_values', 'value')->where('filter_id', $filterId ?? 0);
            // Emirate decides which permit the listing needs (PermitRules), so it can't be left empty.
            $presence = $key === Filter::EMIRATE_KEY ? 'required' : 'nullable';
            $rules[isset(Filter::ICON_LISTS[$key]) ? "{$field}.*" : $field] = [$presence, 'string', 'max:100', $exists];
        }
        return $rules;
    }

    /**
     * The emirate must agree with the address: a listing in "Al Reem Island, Abu Dhabi" saved as
     * Dubai gets Dubai's permit rules, buying fees and ownership notes (e.g. on /compare).
     */
    public function withValidator($validator): void
    {
        // Sale listings only: a rent listing saves no plan. A bad plan is refused, never corrected silently.
        $validator->after(function ($validator) {
            if ($this->input('listing_type') === 'rent' || $validator->errors()->has('payment_plan')) {
                return;
            }
            foreach (\App\Support\PaymentPlan::errors($this->input('payment_plan')) as $message) {
                $validator->errors()->add('payment_plan', $message);
            }
        });
        $validator->after(function ($validator) {
            $chosen = $this->input('emirate');
            if (!$chosen || $validator->errors()->has('emirate')) {
                return;
            }
            $translations = (array) $this->input('translations', []);
            $address = (array) ($translations['en'] ?? reset($translations) ?: []);
            // Editing: only when the emirate or city changes — an approved listing's emirate is
            // locked (permit), so an old mismatch must not stop every other edit.
            $existing = $this->route('id') ? \App\Models\Property::find($this->route('id')) : null;
            if ($existing && $existing->emirate === $chosen && $existing->getTranslation('city', 'en') === ($address['city'] ?? null)) {
                return;
            }
            $found = self::emirateFromAddress($address['city'] ?? null, $address['community'] ?? null, $address['address'] ?? null, $this->input('location'));
            if ($found && $found !== $chosen) {
                $label = fn ($code) => \App\Models\FilterValue::whereHas('filter', fn ($q) => $q->where('key', Filter::EMIRATE_KEY))
                    ->where('value', $code)->first()?->translations['en']['label'] ?? str_replace('_', ' ', ucfirst($code));
                $validator->errors()->add('emirate', "The address is in {$label($found)} — choose {$label($found)} as the emirate (it decides the permit, buying fees and ownership rules).");
            }
        });
    }

    /**
     * The emirate an address clearly names, or null when it doesn't say. The city decides first;
     * community / address / location only when the city names none. Al Ain is filed under
     * Northern Emirates with an ADREC permit here (PermitRules::NORTHERN_CITIES), so it never conflicts with that.
     */
    public static function emirateFromAddress(?string $city, ?string $community, ?string $address, ?string $location): ?string
    {
        $matcher = app(\App\Services\Properties\ListingOptionMatcher::class);
        $names = [$community, $address, $location ? str_replace(['-', '_'], ' ', $location) : null];
        $found = $matcher->emirateFromNames([$city]) ?? $matcher->emirateFromNames($names);
        $all = mb_strtolower(implode(' ', array_filter([$city, ...$names])));

        return $found === \App\Support\PermitRules::ABU_DHABI && str_contains($all, 'al ain') ? null : $found;
    }

    public function messages(): array
    {
        return [
            'permit_number.unique' => 'This DLD permit number is already used by another listing. Each advertising permit covers one listing.',
            'permit_number.regex' => 'The permit number may only contain letters, numbers, dashes and slashes.',
            'available_dates.required_if' => 'Pick at least one available date, or choose "Immediately".',
            'emirate.required' => 'Choose the emirate — it decides which advertising permit the listing needs.',
        ];
    }
}
