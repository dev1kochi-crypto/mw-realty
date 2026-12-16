<?php

return [
    /*
    | Property page "AI Overview" (App\Services\Properties\PropertyAiOverview).
    |
    | Buying rules are edited by admins in CMS › Calculators › Mortgage ("Buying rules"); these are
    | only the defaults used until an admin saves them. Down payments follow the UAE Central Bank
    | minimums for a first home (residents 20% up to AED 5M, 30% above; UAE nationals 15% / 25%;
    | non-residents 40%).
    */
    'buying_rules' => [
        'resident_down_pct' => 20,
        'resident_down_pct_over_limit' => 30,
        'national_down_pct' => 15,
        'national_down_pct_over_limit' => 25,
        'non_resident_down_pct' => 40,
        'price_limit' => 5000000,      // AED — above this the higher down payment applies
        'mortgage_rate_pct' => 4.5,    // example rate for the monthly payment
        'mortgage_years' => 25,
        // Used for off-plan listings that have no payment plan of their own: "label | percent | when".
        'default_offplan_plan' => "On booking | 20 | At signing\nDuring construction | 40 | In instalments until completion\nOn handover | 40 | At completion",
        'notes' => '',
    ],

    // One overview is reused for the same listing facts + language.
    'cache_ttl' => 60 * 60 * 24 * 7,
    'nearby_per_category' => 3,
];
