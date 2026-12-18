<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google_translate' => [
        'key' => env('GOOGLE_TRANSLATE_API_KEY'),
    ],

    // Which auto-translate service App\Services\AutoTranslator uses:
    //   google   — Google Cloud Translation (needs GOOGLE_TRANSLATE_API_KEY; production)
    //   mymemory — MyMemory free API, no key (testing; ~5,000 chars/day, 50,000 with an email)
    'translate' => [
        'driver' => env('TRANSLATE_DRIVER', 'google'),
        'mymemory_email' => env('MYMEMORY_EMAIL'),
    ],

    'recaptcha' => [
        'site_key' => env('RECAPTCHA_SITE_KEY'),
        'secret_key' => env('RECAPTCHA_SECRET_KEY'),
        'min_score' => env('RECAPTCHA_MIN_SCORE', 0.5),
    ],

    // Basemap for the listing pages' map view (PropertyMap.vue). A vector style (MapLibre), so place
    // labels follow the site language — English names, or Arabic when the site is in Arabic.
    // Default: OpenFreeMap "Liberty" (full colour) — free, no key, no usage limits. Any MapLibre style URL works
    // (e.g. MapTiler https://api.maptiler.com/maps/streets-v2/style.json?key=KEY).
    // fallback_*: plain raster tiles, only used if the browser can't run WebGL.
    'map_tiles' => [
        'style' => env('MAP_STYLE_URL', 'https://tiles.openfreemap.org/styles/liberty'),
        'attribution' => env('MAP_ATTRIBUTION', '<a href="https://openfreemap.org">OpenFreeMap</a> &copy; <a href="https://www.openmaptiles.org/">OpenMapTiles</a> Data from <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'),
        'fallback_url' => env('MAP_FALLBACK_TILE_URL', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
        'fallback_attribution' => '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
    ],

    // "Continue with Google" — customer accounts only (see Customer\CustomerAuthController).
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    // Power the AI chat widget (see App\Services\ChatbotService + config('chatbot.provider') /
    // CHATBOT_PROVIDER, which picks which of these two is actually bound and used).
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.6-flash'),
    ],
    'groq' => [
        'api_key' => env('GROQ_API_KEY'),
        'model' => env('GROQ_MODEL', 'openai/gpt-oss-120b'),
        // Speech → text for the chat widget's mic / voice chat (App\Services\Chatbot\SpeechTranscriber).
        'transcribe_model' => env('GROQ_TRANSCRIBE_MODEL', 'whisper-large-v3-turbo'),
    ],
    // Grok (xAI) — chat when CHATBOT_PROVIDER=grok, and speech → text (its /v1/stt) whenever the key is set.
    'grok' => [
        'api_key' => env('GROK_API_KEY'),
        'model' => env('GROK_MODEL', 'grok-4.20-0309-non-reasoning'),
    ],

    // Live rates for the website currency switcher (`currencies:sync-rates`). Off by default so the
    // rates Admin types in General Settings › Currencies aren't overwritten; when on, every active
    // currency's rate is refreshed hourly from this free, keyless AED-based feed.
    'exchange_rates' => [
        'auto_sync' => (bool) env('CURRENCY_RATES_AUTO_SYNC', false),
        'url' => env('CURRENCY_RATES_URL', 'https://open.er-api.com/v6/latest/AED'),
    ],

    // Plan subscriptions (see App\Services\StripeBillingService). Without a secret key the portal
    // falls back to the manual "request upgrade → Super Admin approves" flow.
    // All public media (images/videos) — see App\Services\CloudinaryMedia. Blank = local disk.
    'cloudinary' => [
        'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),
        'api_key' => env('CLOUDINARY_API_KEY'),
        'api_secret' => env('CLOUDINARY_API_SECRET'),
        'folder' => env('CLOUDINARY_FOLDER', 'MW'),
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'currency' => env('STRIPE_CURRENCY', 'aed'),
    ],

    // Facebook Lead Ads → CRM leads (CRM › Integrations, App\Services\Integrations\FacebookLeadAds).
    // A Meta app with Facebook Login + the Webhooks product ("Page" object, "leadgen" field).
    // Property Finder Enterprise API (CRM › Integrations): each account enters its own API key + secret.
    'property_finder' => [
        'base_url' => env('PROPERTY_FINDER_API_URL', 'https://atlas.propertyfinder.com'),
    ],

    'facebook_leads' => [
        'app_id' => env('FACEBOOK_APP_ID'),
        'app_secret' => env('FACEBOOK_APP_SECRET'),
        // Any random string — entered again as the "Verify token" of the app's Page webhook.
        'verify_token' => env('FACEBOOK_WEBHOOK_VERIFY_TOKEN'),
        'graph_version' => env('FACEBOOK_GRAPH_VERSION', 'v21.0'),
    ],

    // CRM › Ads: each agency / agent connects its own ad accounts (Meta, Google Ads, Microsoft Advertising).
    // Every OAuth app needs <APP>/crm/ad-manager/callback/{meta|google|microsoft} as a redirect URI.
    // Meta defaults to the same Facebook app as Integrations › Facebook (Pages); it needs the Marketing API.
    'meta' => [
        'app_id' => env('META_APP_ID', env('FACEBOOK_APP_ID')),
        'app_secret' => env('META_APP_SECRET', env('FACEBOOK_APP_SECRET')),
        'version' => env('META_GRAPH_VERSION', 'v23.0'),
        'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN', env('FACEBOOK_WEBHOOK_VERIFY_TOKEN')),
    ],

    'google_ads' => [
        'client_id' => env('GOOGLE_ADS_CLIENT_ID'),
        'client_secret' => env('GOOGLE_ADS_CLIENT_SECRET'),
        'version' => env('GOOGLE_ADS_API_VERSION', 'v26'),
    ],

    'microsoft_ads' => [
        'client_id' => env('MICROSOFT_ADS_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_ADS_CLIENT_SECRET'),
        'developer_token' => env('MICROSOFT_ADS_DEVELOPER_TOKEN'),
        'tenant' => env('MICROSOFT_ADS_TENANT', 'common'),
        // "Sign in with Google" for Microsoft Advertising users with a Google login (by default the Google Ads client).
        'google_client_id' => env('MICROSOFT_ADS_GOOGLE_CLIENT_ID') ?: env('GOOGLE_ADS_CLIENT_ID'),
        'google_client_secret' => env('MICROSOFT_ADS_GOOGLE_CLIENT_SECRET') ?: env('GOOGLE_ADS_CLIENT_SECRET'),
    ],

];
