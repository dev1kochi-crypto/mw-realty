<?php

/*
 * Cinematic property walkthroughs (CRM › listing › Images › "Create walkthrough"), made with xAI's
 * Grok Imagine video API using GROK_API_KEY. Each pair of consecutive photos becomes one clip whose
 * first frame is photo N and last frame photo N+1, so the clips join into one continuous camera
 * move; the property page plays them back to back. Needs a queue worker (php artisan queue:work).
 */
return [
    // Admin switch: false hides the button in the CRM and stops new generations.
    'enabled' => env('WALKTHROUGH_ENABLED', true),

    'endpoint' => env('WALKTHROUGH_ENDPOINT', 'https://api.x.ai/v1'),
    // grok-imagine-video-1.5 supports a last frame (needed for continuous moves); ~$0.08 per second.
    'model' => env('WALKTHROUGH_MODEL', 'grok-imagine-video-1.5'),
    'resolution' => env('WALKTHROUGH_RESOLUTION', '720p'),
    'segment_seconds' => (int) env('WALKTHROUGH_SEGMENT_SECONDS', 5),

    // Photos used, in gallery order: N photos → N-1 clips (2 minimum). 0 = every photo of the listing.
    'max_photos' => (int) env('WALKTHROUGH_MAX_PHOTOS', 0),

    // xAI price per second of video, for the cost estimate shown before creating (grok-imagine-video-1.5).
    'usd_per_second' => (float) env('WALKTHROUGH_USD_PER_SECOND', 0.08),

    // How many are included per month comes from the owner's plan (CMS › Plans: "Cinematic walkthrough
    // videos" + walkthroughs_per_month). Past that they're paid with credits: the xAI cost in USD →
    // AED (aed_per_usd) × credit_markup ÷ CMS › Credits price per credit, rounded up. Admin listings are free.
    'aed_per_usd' => (float) env('WALKTHROUGH_AED_PER_USD', 3.6725),
    'credit_markup' => (float) env('WALKTHROUGH_CREDIT_MARKUP', 1.0),

    // Give up on clips still not finished after this many minutes.
    'timeout_minutes' => (int) env('WALKTHROUGH_TIMEOUT_MINUTES', 45),

    // Creative direction sent with every clip (the photo pair is the content; this is the camera).
    'prompt' => env('WALKTHROUGH_PROMPT', 'Cinematic luxury property walkthrough. The first frame and the last frame are photographs of ONE SINGLE REAL PROPERTY. This is not a photo slideshow: do not zoom, pan or Ken Burns the still image. A real camera operator physically moves through the property in one continuous, smooth, stabilised gimbal shot, travelling from the space in the first frame into the space in the last frame, as if walking through a doorway or along a corridor. Premium luxury villa / boutique hospitality commercial feel: soft natural light, elegant slow pace, realistic parallax and depth, true-to-life architecture, materials and furniture exactly as photographed. The camera is the viewer. No people, no text, no logos, no cuts, no morphing.'),
];
