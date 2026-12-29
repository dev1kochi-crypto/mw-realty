<?php

namespace App\Http\Controllers\Api;

use App\Models\CmsKit\Language;
use App\Models\Visitors\ChatConversation;
use App\Models\Visitors\ChatMessage;
use App\Models\Visitors\VisitorBrowser;
use App\Models\Visitors\VisitorEvent;
use App\Models\Visitors\VisitorLead;
use App\Rules\PhoneNumber;
use App\Rules\RecaptchaRule;
use App\Services\Chatbot\PageContext;
use App\Services\Chatbot\PropertyHighlights;
use App\Services\Chatbot\SpeechTranscriber;
use App\Services\ChatbotService;
use App\Services\Visitors\VisitorTracker;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The site-wide AI chat widget. Anyone can ask their first question straight away; to keep going
 * they give their name, email and phone (start) — that makes them a website lead (VisitorTracker)
 * and the anonymous part of the chat is attached to them. Every message is saved, so Super Admin /
 * the agency they're routed to can read the transcript. A signed-in customer is already known.
 * The history sent to the model comes from the database, not the browser. See ChatbotService.
 *
 * @group AI Chat
 */
class ChatbotController extends Controller
{
    private const HISTORY_LIMIT = 20;
    /** Questions a visitor can ask before sharing their details — counted per browser, so clearing the chat doesn't reset it. */
    private const ANONYMOUS_MESSAGES = 1;

    public function __construct(
        private readonly ChatbotService $chatbot,
        private readonly VisitorTracker $tracker,
    ) {
    }

    /**
     * Open chat
     *
     * Call when the chat screen opens: is this device's user known yet, and the latest
     * conversation to continue. Needs the `X-Device-Id` header; a customer token makes the
     * user known automatically.
     *
     * Widget opened: is this visitor known yet, and the latest conversation to pick up from.
     *
     * `languages` are the languages the assistant chats in (show them as "Choose your language");
     * `language` is the one this conversation is in (null until the user picks one). Send the
     * chosen code as `language` with each message.
     *
     * @response 200 {"identified": false, "details_required": false, "conversation_id": null, "requirements": null, "language": null, "default_language": "en", "languages": [{"code": "ar", "name": "Arabic", "native": "العربية", "dir": "rtl", "speech": "ar-AE", "strings": {"welcome": "…", "placeholder": "…", "switch_offer": "…", "switched": "…", "error": "…"}}], "messages": []}
     */
    public function session(Request $request)
    {
        $lead = $this->tracker->currentLead($request);
        $browser = $this->tracker->browser($request);
        $conversation = $this->latestConversation($browser, $lead);

        return response()->json([
            'identified' => (bool) $lead,
            'details_required' => !$lead && $this->anonymousLimitReached($browser),
            'conversation_id' => $conversation?->id,
            'requirements' => $conversation?->requirements,
            'language' => $conversation?->language,
            'default_language' => config('chatbot.default_language'),
            'languages' => ChatbotService::languages(),
            'messages' => $conversation ?$conversation->messages->map(fn ($m) => [
                'role' => $m->role,
                'text' => $m->text,
                'properties' => $m->properties ?? [],
            ]) : [],
        ]);
    }

    /**
     * Share contact details
     *
     * Shown when a reply has `details_required: true` (after the first free question, for
     * guests). Identifies the user and continues the conversation they started.
     *
     * The details form — identifies the visitor (switching this browser to them; their anonymous
     * chat is attached by VisitorTracker).
     *
     * @bodyParam name string required Example: Sara Ahmed
     * @bodyParam email string required Example: buyer@example.com
     * @bodyParam phone string required Example: 501234567
     * @bodyParam phone_country_code string Example: +971
     * @bodyParam conversation_id integer The current conversation, if any. No-example
     * @bodyParam recaptcha_token string See "Forms & reCAPTCHA" in the introduction. No-example
     *
     * @response 200 {"conversation_id": 44, "name": "Sara Ahmed"}
     */
    public function start(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => PhoneNumber::emailRules(),
            'phone' => PhoneNumber::rules(true),
            'phone_country_code' => PhoneNumber::countryCodeRules(),
            'conversation_id' => 'nullable|integer',
            'recaptcha_token' => ['nullable', new RecaptchaRule()],
        ]);

        $lead = $this->tracker->identify($request, $data, VisitorLead::SOURCE_CHATBOT);
        $conversation = (!empty($data['conversation_id'])
            ? ChatConversation::where('visitor_lead_id', $lead->id)->find($data['conversation_id'])
            : null) ?? $this->newConversation($request, $lead);

        return response()->json(['conversation_id' => $conversation->id, 'name' => $data['name']]);
    }

    /**
     * New conversation
     *
     * "Clear chat" — the old transcript is kept on the server, the user just starts fresh.
     *
     * @response 200 {"conversation_id": 45}
     */
    public function reset(Request $request)
    {
        $lead = $this->tracker->currentLead($request);

        // Guests too: an empty anonymous conversation becomes this browser's latest, so a reload
        // doesn't bring the cleared chat back. The free-question limit counts every anonymous
        // conversation of the browser, so clearing doesn't reset it.
        if (!$lead && !$this->tracker->browser($request)) {
            return response()->json(['conversation_id' => null]);
        }

        return response()->json(['conversation_id' => $this->newConversation($request, $lead)->id]);
    }

    /**
     * Send a message
     *
     * Ask the AI assistant. The reply may include matching property cards. Limited to 8
     * messages/minute and 150/day per IP.
     *
     * @bodyParam message string required Example: Show me 2 bedroom apartments in Dubai Marina under 2M
     * @bodyParam conversation_id integer From open chat / share details. No-example
     * @bodyParam lang string Website language — the listing text on the cards. Example: en
     * @bodyParam language string Chat language the user picked (a `languages` code from Open chat) — the assistant replies in it whatever language the message is in. Example: ar
     * @bodyParam page object Where the user is in the app/website, so "this property" questions and page-specific help work. No-example
     * @bodyParam page.type string One of: home, listing, map, property, commercial, agents, agent, agencies, agency, calculator, market_insights, compare, blog, contact, other. Example: property
     * @bodyParam page.slug string On a property page: the listing slug. Example: virella-2
     * @bodyParam page.filters object On the listing page: the filters it shows (its URL query keys). No-example
     * @bodyParam page.other_filters string[] On the listing page: keys of its other active filters (amenities, floor_plans, …). No-example
     * @bodyParam page.removed string[] Keys of listing filters the user removed by hand since their last message: those requirements are dropped too. No-example
     * @bodyParam page.scope string On a listing page that shows only part of the listings: premium or marketing. No-example
     *
     * `page.site_pages` ([{path, title}], the website's pages) and `page.sections` ([{key, label}], parts of the
     * current screen) make the assistant a guide: then a reply may carry `navigate` ({path} to open a page,
     * or {section} to point at part of the current one) — the assistant's own words are in `reply`.
     *
     * When a search runs, `listing_query` is that search as listing-page filters (the same query keys as
     * the /properties page: listing_type, location, property_type, bedrooms, min_price, …) — apply them to
     * the listing screen. The chat never sets `max_sqft`, `category`, `completion_status=ready` or any other filter:
     * keep those as they are on the screen. `open_listing: true` means the user asked to see the results there.
     * `clear_listing: true` (only on the listing page, with `listing_query` null) means they dropped the
     * last filter: remove these filters from the listing screen. `remove_filters` (e.g. ["max_sqft"]) are
     * other filters they asked to remove: take those off the listing screen too, also when `listing_query` is null.
     *
     * The buyer can describe what they want in their own words (budget, area, near schools,
     * rental income, commute, …): `requirements` is everything captured so far in this
     * conversation, and the cards are ranked against it — each has `match` with a 0-100 `score`
     * (null when there's nothing to score on), `reasons` and `misses`.
     *
     * @response 200 {"reply": "Here are some 2-bedroom apartments in Dubai Marina:", "properties": [{"id": 111, "slug": "virella-2", "image": "https://.../photo.jpg", "match": {"score": 92, "reasons": ["Within budget", "2 bedrooms", "Near school"], "misses": []}, "...": "same card shape as GET /api/properties"}], "pagination": {"current_page": 1, "last_page": 1, "total": 6}, "requirements": {"location": "Dubai Marina", "bedrooms": "2", "max_price": 2000000, "nearby": ["school"], "purpose": "invest"}, "error": false, "conversation_id": 44, "details_required": false}
     * @response 422 scenario="Guest must share details first" {"details_required": true, "message": "Please share your details to keep chatting."}
     */
    public function send(Request $request)
    {
        $data = $request->validate([
            'message' => 'required|string|max:1000',
            'conversation_id' => 'nullable|integer',
            'lang' => 'nullable|string|max:5',
            'language' => 'nullable|string|max:10',
            'page' => 'nullable|array',
        ]);

        $lead = $this->tracker->currentLead($request);
        $browser = $this->tracker->browser($request);

        if (!$lead && (!$browser || $this->anonymousLimitReached($browser))) {
            return response()->json(['details_required' => true, 'message' => 'Please share your details to keep chatting.'], 422);
        }

        $conversation = (!empty($data['conversation_id'])
            ? ChatConversation::where($lead ? ['visitor_lead_id' => $lead->id] : ['visitor_browser_id' => $browser->id, 'visitor_lead_id' => null])
                ->find($data['conversation_id'])
            : null) ?? $this->newConversation($request, $lead);

        $history = $conversation->messages()->reorder()->latest('id')->limit(self::HISTORY_LIMIT)->get()
            ->reverse()->map(fn ($m) => ['role' => $m->role, 'text' => $m->text])->values()->all();

        // Chat language: what they picked (kept on the conversation, so it carries on after a reload).
        // The listing text on the cards follows it when the website has that language too.
        $language = ChatbotService::language($data['language'] ?? $conversation->language);
        $lang = Language::where('status', true)->where('code', $language)->exists() ? $language : ($data['lang'] ?? app()->getLocale());

        // What they've described wanting so far — the reply carries it back with this turn's additions.
        $reply = $this->chatbot->reply($data['message'], $history, $lang, $conversation->requirements ?? [], $language, PageContext::sanitize($data['page'] ?? null));

        DB::transaction(function () use ($conversation, $data, $reply, $request, $language) {
            $conversation->messages()->create(['role' => 'user', 'text' => $data['message']]);
            // Provider failures ("something went wrong") aren't part of the conversation.
            if (filled($reply['reply'] ?? null) && empty($reply['error'])) {
                $conversation->messages()->create([
                    'role' => 'model',
                    'text' => $reply['reply'],
                    'properties' => !empty($reply['properties']) ? $reply['properties'] : null,
                ]);
            }

            // A just-created conversation has no message_count attribute yet (DB default), hence the cast.
            $firstMessage = (int) $conversation->message_count === 0;
            $conversation->forceFill([
                'requirements' => $reply['requirements'] ?: null,
                'language' => $language,
                'message_count' => $conversation->messages()->count(),
                'last_message_at' => now(),
            ])->save();

            // Anonymous too — the event moves to the lead with the rest of the browser's history.
            if ($firstMessage) {
                $this->tracker->record($request, VisitorEvent::CHAT_STARTED, [
                    'chat_conversation_id' => $conversation->id,
                    'title' => Str::limit($data['message'], 200),
                    'url' => $request->header('referer'),
                ]);
            }
        });

        return response()->json($reply + [
            'conversation_id' => $conversation->id,
            // Free question used up — the widget asks for their details before the next one.
            'details_required' => !$lead && $this->anonymousLimitReached($browser),
        ]);
    }

    /**
     * Speech to text (voice chat)
     *
     * The chat's mic button and voice chat. Record what the user says (one spoken turn), upload it
     * here as `multipart/form-data`, and you get the words back as text. Then send that text with
     * `POST /api/chatbot/message` exactly like a typed message (same `conversation_id`, `language`).
     * Nothing is saved here and no AI reply is produced — this only converts speech to text.
     *
     * - `text` is `""` when no clear speech was heard (silence / background noise): show
     *   "Didn't catch that" and do not send a message.
     * - `503` means no speech service is available right now: hide or disable the mic and let the
     *   user type instead.
     * - Limits: 15 recordings per minute and 300 per day per IP (`429` above that). Max 5 MB per
     *   recording — keep turns short (under ~60 seconds).
     *
     * Server side it tries Grok (xAI) speech-to-text first, then Groq Whisper, then Gemini — whichever
     * key is set in `.env` (`GROK_API_KEY`, `GROQ_API_KEY`, `GEMINI_API_KEY`).
     *
     * @bodyParam audio file required The recording: webm, ogg, m4a/mp4, mp3, wav or aac, max 5 MB. On iOS / Android record AAC in an .m4a (mp4) container.
     * @bodyParam language string ISO-639-1 code of the chat language (the selected chat language, e.g. "en" or "ar") — a hint that improves accuracy; longer codes like "ar-AE" are cut to "ar". Example: en
     * @response 200 {"text": "Show me two bedroom apartments in Dubai Marina"}
     * @response 200 scenario="No speech heard" {"text": ""}
     * @response 422 scenario="Missing or unsupported file" {"message": "The audio field is required.", "errors": {"audio": ["The audio field is required."]}}
     * @response 429 scenario="Too many recordings" {"message": "Too Many Attempts."}
     * @response 503 scenario="Transcription unavailable" {"text": null, "message": "Voice input is unavailable right now."}
     */
    public function transcribe(Request $request, SpeechTranscriber $transcriber)
    {
        $data = $request->validate([
            'audio' => 'required|file|max:5120|mimetypes:audio/webm,video/webm,audio/ogg,audio/mp4,video/mp4,audio/mpeg,audio/wav,audio/x-wav,audio/aac,application/octet-stream',
            'language' => 'nullable|string|max:10',
        ]);

        $language = filled($data['language'] ?? null) ? strtolower(substr($data['language'], 0, 2)) : null;
        $text = $transcriber->transcribe($request->file('audio'), $language);

        // Local only: keep the last recording (storage/app/voice-debug/) to check what the mic sent.
        if (app()->isLocal()) {
            $request->file('audio')->storeAs('voice-debug', 'last.' . ($request->file('audio')->getClientOriginalExtension() ?: 'webm'), 'local');
        }

        if ($text === null) {
            return response()->json(['text' => null, 'message' => 'Voice input is unavailable right now.'], 503);
        }

        return response()->json(['text' => $text]);
    }

    /**
     * Property highlights
     *
     * The assistant's "why this one" card for a property page: the automated market verdict
     * (`headline`, `signals` — same keys as the Market & investment insights endpoint), key `stats`
     * (price vs market %, estimated gross yield, 1-year price change, buyer demand level) and, when
     * AI is available, `teaser` (one inviting line) and `points` (up to 3 highlights) written in the
     * chat `language` from those facts only. `source` is `ai` or `rules` (word the signals yourself).
     * Cached per listing and language. Free — no lead details needed.
     *
     * @urlParam slug string required Example: virella-2
     * @queryParam language string Chat language code. Example: en
     * @queryParam lang string Website language (listing text). Example: en
     *
     * @response 200 {"slug": "virella-2", "purpose": "sale", "headline": {"key": "below_market", "tone": "positive"}, "signals": [{"key": "below_market", "tone": "positive", "value": 8}], "stats": {"price_vs_market_pct": -8.2, "gross_yield_pct": 6.4, "demand_level": "high", "area": "Dubai Marina"}, "source": "ai", "teaser": "Priced about 8% under similar Marina flats — want the details?", "points": ["Est. 6.4% gross rental yield", "High buyer demand in Dubai Marina", "Sea view with private balcony"]}
     * @response 404 {"message": "Not found"}
     */
    public function highlights(Request $request, string $slug, PropertyHighlights $highlights)
    {
        $data = $request->validate([
            'language' => 'nullable|string|max:10',
            'lang' => 'nullable|string|max:5',
        ]);
        $language = ChatbotService::language($data['language'] ?? null);
        $lang = Language::where('status', true)->where('code', $language)->exists() ? $language : ($data['lang'] ?? app()->getLocale());
        $card = $highlights->forSlug($slug, $lang, $language);

        return $card ? response()->json($card) : response()->json(['message' => 'Not found'], 404);
    }

    /**
     * Assistant action (activity)
     *
     * Records something the assistant did for the user on the page — applied a search to the listing
     * screen, opened a property's highlights, jumped to a section, started a viewing request — on
     * their website activity (Lead Insights), so the agent sees what they were looking for.
     *
     * @bodyParam action string required filters_applied, highlights_opened, section_opened, page_opened, viewing_requested, tour_started or walkthrough_played. Example: filters_applied
     * @bodyParam title string Short description. Example: 2 bed apartment · Dubai Marina · under AED 2,000,000
     * @bodyParam url string The page it happened on. No-example
     * @bodyParam property_id integer On a property page. No-example
     *
     * @response 200 {"ok": true}
     */
    public function assist(Request $request)
    {
        $data = $request->validate([
            'action' => 'required|string|in:filters_applied,highlights_opened,section_opened,page_opened,viewing_requested,tour_started,walkthrough_played,spot_opened',
            'title' => 'nullable|string|max:200',
            'url' => 'nullable|string|max:500',
            'property_id' => 'nullable|integer|exists:properties,id',
        ]);

        $this->tracker->record($request, VisitorEvent::AI_ASSIST, [
            'title' => $data['title'] ?? Str::headline($data['action']),
            'url' => $data['url'] ?? $request->header('referer'),
            'property_id' => $data['property_id'] ?? null,
            'meta' => ['action' => $data['action']],
        ]);

        return response()->json(['ok' => true]);
    }

    private function newConversation(Request $request, ?VisitorLead $lead): ChatConversation
    {
        return ChatConversation::create([
            'visitor_lead_id' => $lead?->id,
            'visitor_browser_id' => $this->tracker->browser($request)?->id,
        ]);
    }

    /** Questions this browser has asked without being identified. */
    private function anonymousLimitReached(?VisitorBrowser $browser): bool
    {
        if (!$browser) {
            return true;
        }

        return ChatMessage::where('role', 'user')
            ->whereHas('conversation', fn ($q) => $q->where('visitor_browser_id', $browser->id)->whereNull('visitor_lead_id'))
            ->count() >= self::ANONYMOUS_MESSAGES;
    }

    /** The latest conversation in this browser (theirs, or the anonymous one) — a fresh, empty one after "clear". */
    private function latestConversation(?VisitorBrowser $browser, ?VisitorLead $lead): ?ChatConversation
    {
        if (!$browser) {
            return null;
        }

        return ChatConversation::where('visitor_browser_id', $browser->id)
            ->where('visitor_lead_id', $lead?->id)
            ->where('created_at', '>=', now()->subDays(30))
            ->with('messages')->latest('id')->first();
    }
}
