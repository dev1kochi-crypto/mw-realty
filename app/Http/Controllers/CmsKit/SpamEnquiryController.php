<?php

namespace App\Http\Controllers\CmsKit;

use App\Models\Spam\SpamRule;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Spam settings: the admin-editable lists the spam checks use (App\Services\Spam\SpamGuard). The held
 * forms themselves are reviewed in the CRM — Website Leads › Needs review / Spam
 * (Crm\WebsiteLeads\SpamEnquiryController), which links here.
 */
class SpamEnquiryController extends Controller
{
    public function settings()
    {
        $lists = SpamRule::lists();

        return view('cms-kit::spam-enquiries.settings', [
            'lists' => array_map(fn ($values) => implode("\n", $values), $lists),
        ]);
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate(array_fill_keys(SpamRule::TYPES, 'nullable|string|max:50000'));
        foreach (SpamRule::TYPES as $type) {
            SpamRule::replaceList($type, preg_split('/\r\n|\r|\n/', (string) ($data[$type] ?? '')));
        }

        return redirect()->route('cms.spam-enquiries.settings')->with('success', 'Spam settings saved.');
    }
}
