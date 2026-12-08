<?php

namespace App\Http\Controllers\Crm;

use App\Services\Crm\CrmAssistant;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;

/**
 * @group CRM Auth
 */
class AssistantController extends Controller
{
    /**
     * AI assistant
     *
     * The CRM's assistant: answers "how do I…" from the Help Desk guides and can open a screen for the
     * user (`navigate`: an in-app `route` name, or a `/portal` `url` for screens not in the app yet;
     * `help` = also open that screen's help tour). Only screens on the account's menu are offered.
     *
     * @bodyParam message string required Example: How do I add a property?
     * @bodyParam history object[] Earlier turns, oldest first: {role: user|model, text}. No-example
     * @bodyParam page object The current screen: {name, title, help}. No-example
     * @bodyParam routes object[] The app's screens without URL parameters: {name, title, nav, help}. No-example
     *
     * @response 200 {"reply": "Opening Add Property — fill in the Core tab first.", "navigate": {"route": "properties.create", "title": "Add Property"}}
     */
    public function __invoke(Request $request, CrmAssistant $assistant)
    {
        $data = $request->validate([
            'message' => 'required|string|max:1000',
            'history' => 'nullable|array|max:16',
            'history.*.role' => 'required|in:user,model',
            'history.*.text' => 'required|string|max:2000',
            'page' => 'nullable|array',
            'page.name' => 'nullable|string|max:80',
            'page.title' => 'nullable|string|max:120',
            'page.help' => 'nullable|string|max:40',
            'routes' => 'nullable|array|max:150',
            'routes.*.name' => 'required|string|max:80',
            'routes.*.title' => 'nullable|string|max:120',
            'routes.*.nav' => 'nullable|string|max:60',
            'routes.*.help' => 'nullable|string|max:40',
        ]);
        $user = Auth::guard('portal')->user() ?? Auth::guard('cms')->user();

        return response()->json($assistant->reply(
            $data['message'],
            array_values($data['history'] ?? []),
            $data['page'] ?? [],
            $data['routes'] ?? [],
            $user?->name,
        ));
    }
}
