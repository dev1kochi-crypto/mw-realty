<?php

/*
| Cross-border comparison (/cross-border-compare): visitors compare listings from several countries.
| The countries are managed in Admin › General Settings › Cross-border Countries. Each one is either
|   - "local":  listings in THIS database (properties.country_code; empty = the home country), or
|   - "remote": another country website (its own domain and database, running this same code) —
|               fetched from that site's feed (/api/cross-border/feed/*) with its feed key.
*/
return [
    // This website's own country (its listings have an empty country_code).
    'home_country' => env('CROSS_BORDER_HOME_COUNTRY', 'AE'),

    // Key another country site must send (X-Cross-Border-Key) to read THIS site's feed.
    // Empty = this site's feed is switched off.
    'feed_key' => env('CROSS_BORDER_FEED_KEY'),

    // Listings per search page (the page loads more as the visitor scrolls).
    'per_page' => 20,

    // Most listings in one comparison.
    'max_items' => 4,

    // Remote sites: request timeout (seconds) and how long their results are cached (seconds).
    'timeout' => 8,
    'cache_ttl' => 600,
];
