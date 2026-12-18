<?php

namespace App\Http\Controllers\Crm\WebsiteLeads;

use App\Http\Controllers\Crm\Concerns\ScopesPortalOwner;
use App\Models\Spam\SpamSubmission;
use App\Models\Visitors\VisitorLead;
use App\Services\Spam\SpamGuard;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Arr;

/**
 * @group CRM Website Leads
 *
 * Super Admin only: website forms the spam checks held back (App\Services\Spam\SpamGuard), shown as
 * the "Spam" tab of Website Leads. Not spam → it becomes the normal enquiry /
 * lead (same routing and emails) and the sender is trusted from then on. Same data as
 * CMS › Enquiries › Spam Enquiries.
 */
class SpamEnquiryController extends Controller
{
    use ScopesPortalOwner;

    /** One tab beside the Website Leads tabs — everything held, whether it looks like a bot or maybe a person. */
    public const TABS = ['spam' => 'Spam'];

    private function authorizeAdmin(): void
    {
        abort_unless($this->isAdmin(), 403);
    }

    /**
     * List held submissions
     *
     * Everything held, 20 per page, newest first, with the tab counts (Spam and the Website Leads tabs).
     * `likely_bot` = strong bot signs; otherwise it may be a real person worth a look.
     *
     * @queryParam q string Name, email, phone or IP. Example: sara
     * @queryParam page integer Example: 1
     */
    public function index(Request $request)
    {
        $this->authorizeAdmin();
        $search = mb_substr(trim((string) $request->input('q', '')), 0, 100);

        $items = SpamSubmission::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")
                ->orWhere('ip', $search)))
            ->latest()->latest('id')
            ->paginate(20);

        return response()->json([
            'data' => collect($items->items())->map(fn (SpamSubmission $item) => [
                'id' => $item->id,
                'form' => SpamGuard::FORMS[$item->form]['label'] ?? $item->form,
                'name' => $item->name,
                'email' => $item->email,
                'phone' => $item->phone,
                'message' => $item->message,
                'reasons' => array_values((array) $item->reasons),
                'score' => $item->score,
                'likely_bot' => $item->status === SpamSubmission::SPAM,
                'ip' => $item->ip,
                'page_url' => $item->meta['referer'] ?? null,
                // Every submitted field, for the "details" view.
                'fields' => collect(Arr::dot((array) $item->payload))
                    ->reject(fn ($value) => $value === null || $value === '' || $value === [])
                    ->map(fn ($value, $field) => ['label' => str_replace(['_', '.'], [' ', ' › '], $field), 'value' => is_scalar($value) ? (string) $value : json_encode($value)])
                    ->values(),
                'files' => collect((array) $item->files)->pluck('name')->filter()->values(),
                'created_at' => $item->created_at?->toIso8601String(),
            ]),
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'total' => $items->total(),
                'from' => $items->firstItem(),
                'to' => $items->lastItem(),
            ],
            'filters' => ['tab' => 'spam', 'search' => $search],
            'tabs' => self::TABS,
            'counts' => ['spam' => SpamSubmission::count()],
            // The Website Leads tabs shown beside these.
            'lead_statuses' => WebsiteLeadController::STATUSES,
            'lead_counts' => [
                'pool' => VisitorLead::inPool()->count(),
                'routed' => VisitorLead::routed()->count(),
                'all' => VisitorLead::count(),
            ],
            'keep_days' => SpamSubmission::KEEP_DAYS,
            'settings_url' => route('cms.spam-enquiries.settings'),
        ]);
    }

    /**
     * Not spam
     *
     * Turns it into the normal enquiry / lead, exactly as if it had never been held (so the person shows in
     * Website Leads — Lead Pool, or routed to the listing's agent), and trusts the sender.
     *
     * @response 200 {"message": "Moved to the normal leads — sara@example.com is now trusted."}
     */
    public function release(SpamSubmission $submission, SpamGuard $guard)
    {
        $this->authorizeAdmin();
        try {
            $guard->release($submission);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => 'Could not restore it: ' . collect($e->errors())->flatten()->first()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Could not restore it: ' . $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Moved to the leads — ' . ($submission->email ?: $submission->phone ?: 'this sender') . ' is now in Website Leads and trusted from now on.']);
    }

    /**
     * Block sender
     *
     * Their email / phone counts as spam from now on (the entry stays in Spam, marked as a likely bot).
     */
    public function block(SpamSubmission $submission)
    {
        $this->authorizeAdmin();
        $added = $submission->blockSender();

        return response()->json(['message' => $added ? 'Sender blocked — their next forms go straight to Spam.' : 'This entry has no email or phone to block.']);
    }

    /** Delete one entry. */
    public function destroy(SpamSubmission $submission)
    {
        $this->authorizeAdmin();
        $submission->remove();

        return response()->json(['message' => 'Deleted.']);
    }

    /**
     * Bulk action
     *
     * Not spam or delete for the ticked entries, or for every entry of a tab (`all` + `tab`).
     *
     * @bodyParam action string required release | delete. Example: delete
     * @bodyParam ids integer[] The ticked entries. Example: [12, 13]
     * @bodyParam all boolean Every entry of `tab` instead (delete only). Example: false
     * @bodyParam tab string review | spam, with `all`. Example: spam
     */
    public function bulk(Request $request, SpamGuard $guard)
    {
        $this->authorizeAdmin();
        $data = $request->validate([
            'action' => 'required|in:release,delete',
            'ids' => 'required_without:all|array|max:100',
            'ids.*' => 'integer',
            'all' => 'nullable|boolean',
        ]);

        if (!empty($data['all'])) {
            abort_unless($data['action'] === 'delete', 422, 'Not spam works on ticked entries only — check them first.');
            $count = 0;
            SpamSubmission::query()->chunkById(200, function ($chunk) use (&$count) {
                $chunk->each(function (SpamSubmission $item) use (&$count) {
                    $item->remove();
                    $count++;
                });
            });

            return response()->json(['message' => "Deleted {$count}."]);
        }

        $done = 0;
        $failed = [];
        foreach (SpamSubmission::whereIn('id', $data['ids'])->get() as $item) {
            try {
                $data['action'] === 'delete' ? $item->remove() : $guard->release($item);
                $done++;
            } catch (\Throwable $e) {
                $failed[] = $item->name ?: $item->email ?: "#{$item->id}";
            }
        }

        $message = $data['action'] === 'delete' ? "Deleted {$done}." : "Moved {$done} to the normal leads.";
        if ($failed) {
            $message .= ' Could not restore: ' . implode(', ', array_slice($failed, 0, 10)) . '.';
        }

        return response()->json(['message' => $message, 'failed' => count($failed)]);
    }
}
