<?php

use App\Support\ApiDocs\AppScreens;
use Knuckles\Scribe\Config\Defaults;

/*
|--------------------------------------------------------------------------
| AI assistant & walkthrough updates — API docs (/docs/ai-updates)
|--------------------------------------------------------------------------
| Only the endpoints added or changed after the voice-chat update (/docs/updates): the cinematic
| walkthrough video, the CRM AI assistant, the PDF / image auto-fill and photo editor of the listing
| form, and the website assistant (property highlights, activity, page context in chat).
| Same screen-map mechanism as the other docs (App\Support\ApiDocs\AppScreens).
| Regenerate with `php artisan docs:generate`.
*/
$base = require __DIR__ . '/scribe.php';

$features = [
    [
        'group' => 'Cinematic walkthrough',
        'description' => <<<'MD'
        **An AI film of the listing, made from its gallery photos** (xAI Grok Imagine video). Each pair of consecutive photos becomes one 5-second clip; the clips are joined into **one MP4 on Cloudinary**.

        **Agent app — make one (Add / Edit Property › Images)**

        1. Open the panel → `GET /api/crm/properties/{id}/walkthrough`. Show `estimate` (clips, seconds) and `payment` (`plan` = included this month, `credits` = costs `payment.credits`, `free`).
        2. Create is allowed only when `can_create` is `true`; otherwise show `blocker` (`blocker_code`: `off`, `plan`, `running`, `photos`, `credits`). Ask the user to confirm the cost, then `POST /api/crm/properties/{id}/walkthrough`.
        3. Making it takes a few minutes: poll `GET` every 10–15 s while `walkthrough.status` is `queued` or `generating`; show `progress.done / progress.total`.
        4. `ready` → `walkthrough.clips` holds the video URL. `failed` → show `walkthrough.error`; the credits are refunded (`refunded: true`).
        5. Remove → `DELETE /api/crm/properties/{id}/walkthrough`.

        **Customer app — play it**

        - Property cards (home, listing, commercial, map, similar) have a new boolean **`walkthrough`** → show a play-icon badge on the photo.
        - `GET /api/properties/{slug}` has a new **`walkthrough`** object (`null` when none): `clips` (play back to back — new films have one URL), `poster`, `seconds`. Show a "Watch walkthrough" button.
        - When it plays → `POST /api/chatbot/assist` with `action: walkthrough_played` (shows on the agent's Lead Insights).
        MD,
        'screens' => [
            'Agent app — Images tab' => [
                'GET /api/crm/properties/{id}/walkthrough',
                'POST /api/crm/properties/{id}/walkthrough',
                'DELETE /api/crm/properties/{id}/walkthrough',
            ],
            'Customer app — Property Details' => [
                'GET /api/properties/{slug}',
            ],
        ],
        'also' => [
            'POST /api/chatbot/assist',
        ],
    ],
    [
        'group' => 'CRM AI assistant',
        'description' => <<<'MD'
        **The agent app's assistant** — answers "how do I…" from the Help Desk guides and can open a screen for the user.

        1. Send `message`, the earlier turns in `history` (`{role: user|model, text}`, oldest first, max 16), the current screen in `page` and **the app's own screens in `routes`** (`{name, title, nav, help}`) — the assistant only offers screens you list.
        2. Show `reply`. When `navigate` is set, open `navigate.route` (one of your `routes` names); `navigate.url` is a web-only screen (open in the browser or ignore); `navigate.help` = also show that screen's help.
        3. Without an AI key on the server the reply is "The assistant is not set up yet…" with `navigate: null` — show it as text, not as an error.

        Limit: 20 messages/min.
        MD,
        'screens' => [
            'Assistant (floating button)' => [
                'POST /api/crm/assistant',
            ],
        ],
    ],
    [
        'group' => 'Listing form — auto-fill & photo editor',
        'description' => <<<'MD'
        **Auto-fill from a PDF or photo.** The agent uploads a brochure, listing sheet, permit or a photo of one; the AI returns the form fields it found. **Nothing is saved** — show the values for review, fill the form, and the listing is saved with the existing create / update endpoints. A scanned PDF (no text inside) returns `422`: ask for photos of the pages instead. Limit: 10/min.

        **Photo editor.** After crop / compress on the device, upload the edited photo to preview it **exactly as the gallery will save it** (JPEG + the owner's watermark). The response is the image itself (`image/jpeg`), not JSON. Nothing is stored. Limit: 60/min.
        MD,
        'screens' => [
            'Auto-fill' => [
                'POST /api/crm/properties/autofill',
            ],
            'Photo editor' => [
                'POST /api/crm/properties/images/preview',
            ],
        ],
    ],
    [
        'group' => 'Website assistant',
        'description' => <<<'MD'
        **The customer chat now knows where the user is, can set the listing filters, and has a property card.**

        - **Page context** — `POST /api/chatbot/message` takes an optional `page` (`type`, `slug` on a property screen, `title`, `filters` on the listing screen), so "is this one a good deal?" works.
        - **Search → listing screen** — the reply has `listing_query` (listing filters: `listing_type`, `location`, `property_type`, `bedrooms`, `min_price`, `max_price`, `min_sqft`, `furnishing`, …). `open_listing: true` = open the listing screen with those filters. Then `POST /api/chatbot/assist` with `filters_applied`.
        - **"Why this one" card** on Property Details → `GET /api/chatbot/highlights/{slug}`. `source: ai` has `teaser` + `points`; `source: rules` has none — word `headline` / `signals` / `stats` yourself.
        - **Activity** — `POST /api/chatbot/assist` records what the assistant did (`filters_applied`, `highlights_opened`, `section_opened`, `page_opened`, `viewing_requested`, `tour_started`, `walkthrough_played`); the agent sees it as **"AI assistant helped"** (`ai_assist`) on Lead Insights.
        - `navigate` in the chat reply is for the website's guided tours (it needs `page.site_pages` / `page.sections`, which the app does not send) — the app can ignore it.

        No other chat endpoint changed.
        MD,
        'screens' => [
            'Chat' => [
                'POST /api/chatbot/message',
            ],
            'Property Details' => [
                'GET /api/chatbot/highlights/{slug}',
            ],
            'Activity' => [
                'POST /api/chatbot/assist',
            ],
        ],
    ],
];

$intro = <<<'INTRO'
    **Only the endpoints added or changed after the voice-chat update**, filed by feature. Each
    feature's introduction explains how its endpoints fit together. Everything else is unchanged —
    earlier updates are in [/docs/updates](/docs/updates); the app references are
    [/docs/app-customer](/docs/app-customer) and [/docs/app-agent](/docs/app-agent).

    | Feature | App | Where |
    |---|---|---|
    | Cinematic walkthrough video | Agent: create · Customer: play | **Cinematic walkthrough** |
    | AI assistant in the CRM | Agent | **CRM AI assistant** |
    | PDF / image auto-fill, photo editor preview | Agent | **Listing form — auto-fill & photo editor** |
    | Property highlights, page context, listing filters from chat | Customer | **Website assistant** |

    **Changed responses (all additive — nothing removed or renamed):** `walkthrough` on property
    details and on every property card; `listing_query`, `open_listing`, `navigate` on the chat reply;
    a new `ai_assist` event on Lead Insights.

    Endpoints under `/api/crm/…` need a CRM token (`POST /api/crm/auth/login`, then
    `Authorization: Bearer {token}`); the rest are the public website / app API described below.


    INTRO;

return array_replace($base, [
    'title' => 'MW Realty — API Updates: AI Assistant & Walkthrough',
    'description' => 'Only the endpoints added or changed after the voice-chat update: cinematic walkthrough video, CRM AI assistant, PDF / image auto-fill, photo editor preview, property highlights and the website assistant.',
    'intro_text' => $intro . $base['intro_text'],

    'app_screens' => $features,

    'routes' => [
        [
            'match' => ['prefixes' => [], 'domains' => ['*']],
            // Every endpoint in the map (inline: Scribe is a dev dependency, so no class calls at config load).
            'include' => array_values(array_unique(array_merge(...array_map(fn ($f) => array_merge(...array_values($f['screens'])), $features)))),
            'exclude' => [],
        ],
    ],

    'static' => ['output_path' => 'public/docs/_scribe/ai-updates'],

    'groups' => [
        'default' => 'Other',
        'order' => array_column($features, 'group'),
    ],

    'strategies' => array_replace($base['strategies'], [
        'metadata' => [...Defaults::METADATA_STRATEGIES, AppScreens::class],
    ]),
]);
