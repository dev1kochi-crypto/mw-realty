<?php

namespace App\Http\Controllers\CmsKit;

use App\Models\CrossBorderCountry;
use App\Services\CrossBorder\CrossBorderService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/**
 * Admin › General Settings › Cross-border Countries — the countries on the website's cross-border
 * comparison page (/cross-border-compare) and where each one's listings come from:
 *  - This database: listings here with that country (the home country = listings with no country);
 *  - Another website: a country site on its own domain running this same system, read through its
 *    feed with the feed key set there (CROSS_BORDER_FEED_KEY in that site's .env).
 */
class CrossBorderCountryController extends Controller
{
    public function index()
    {
        return view('cms-kit::cross-border.index', [
            'countries' => CrossBorderCountry::orderBy('order_index')->orderBy('name')->get(),
            'home' => strtoupper((string) config('cross_border.home_country')),
            'feedOn' => (string) config('cross_border.feed_key') !== '',
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['order_index'] = (int) CrossBorderCountry::max('order_index') + 1;
        CrossBorderCountry::create($data);

        return redirect()->route('cms.cross-border.index')->with('success', 'Country added.');
    }

    public function update(Request $request, $id)
    {
        $country = CrossBorderCountry::findOrFail($id);
        $data = $this->validated($request, $country);
        // An empty key field keeps the saved key.
        if (($data['api_key'] ?? '') === '') {
            unset($data['api_key']);
        }
        $country->update($data);

        return redirect()->route('cms.cross-border.index')->with('success', 'Country updated.');
    }

    public function toggleStatus($id)
    {
        $country = CrossBorderCountry::findOrFail($id);
        $country->update(['status' => !$country->status]);

        return back()->with('success', "{$country->name} " . ($country->status ? 'shown on' : 'hidden from') . ' the comparison page.');
    }

    /** Checks the country's listings can be read (remote: calls the other website's feed). */
    public function test($id, CrossBorderService $crossBorder)
    {
        $result = $crossBorder->test(CrossBorderCountry::findOrFail($id));

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function destroy($id)
    {
        $country = CrossBorderCountry::findOrFail($id);
        if ($country->isHome()) {
            return back()->with('error', "{$country->name} is this website's own country and cannot be deleted (you can hide it).");
        }
        $country->delete();

        return back()->with('success', 'Country deleted.');
    }

    private function validated(Request $request, ?CrossBorderCountry $country = null): array
    {
        $request->merge([
            'code' => strtoupper(trim((string) $request->input('code', $country?->code))),
            'currency' => strtoupper(trim((string) $request->input('currency'))),
            'base_url' => $request->filled('base_url') ? rtrim(trim((string) $request->input('base_url')), '/') : null,
        ]);
        $remote = $request->input('source') === CrossBorderCountry::REMOTE;

        return $request->validate([
            'code' => ['required', 'alpha', 'size:2', Rule::unique('cross_border_countries', 'code')->ignore($country?->id)],
            'name' => ['required', 'string', 'max:80'],
            'flag' => ['nullable', 'string', 'max:16'],
            'currency' => ['required', 'alpha', 'size:3'],
            'source' => ['required', Rule::in([CrossBorderCountry::LOCAL, CrossBorderCountry::REMOTE])],
            'base_url' => [$remote ? 'required' : 'nullable', 'url:https,http', 'max:255'],
            'api_key' => [$remote && !$country?->api_key ? 'required' : 'nullable', 'string', 'max:255'],
        ], [
            'base_url.required' => 'Enter the other website\'s address, e.g. https://in.example.com',
            'api_key.required' => 'Enter the feed key set on the other website (CROSS_BORDER_FEED_KEY).',
        ]);
    }
}
