<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    protected $fillable = [
        'translations',
        'price',
        'billing_cycle',
        'property_limit',
        'featured_per_month',
        'featured_max_days',
        'featured_period',
        'ads_per_month',
        'ad_max_hours',
        'walkthroughs_per_month',
        'agent_limit',
        'reports_access',
        'plan_features',
        'is_popular',
        'order_index',
        'status',
        'stripe_product_id',
        'stripe_price_id',
        'stripe_price_amount',
        'yearly_price',
        'stripe_yearly_price_id',
        'stripe_yearly_price_amount',
    ];

    protected $casts = [
        'translations' => 'array',
        'price' => 'decimal:2',
        'yearly_price' => 'decimal:2',
        'is_popular' => 'boolean',
        'status' => 'boolean',
        'featured_per_month' => 'integer',
        'featured_max_days' => 'integer',
        'ads_per_month' => 'integer',
        'ad_max_hours' => 'integer',
        'walkthroughs_per_month' => 'integer',
        'agent_limit' => 'integer',
        'reports_access' => 'boolean',
        'plan_features' => 'array',
    ];

    /**
     * CRM sections a plan has to unlock (plans.plan_features), with their pricing-card line.
     * Enforced by the `plan.feature` middleware and padlocked in CrmNavigation.
     */
    public const GATED_FEATURES = [
        'lead_insights' => 'Lead insights',
        'property_insights' => 'Property insights',
        'listing_settings' => 'Listing settings (watermark)',
        'facebook' => 'Facebook Lead Ads integration',
        'facebook_ads' => 'Ads — Meta, Google Ads and Microsoft Advertising accounts, campaigns and their leads',
        'property_finder' => 'Property Finder integration',
        'agent_insights' => 'Agent insights (team performance)',
        'market_demand' => 'Market demand insights',
        'walkthrough' => 'Cinematic walkthrough videos',
    ];

    public function allows(string $feature): bool
    {
        return in_array($feature, $this->plan_features ?? [], true);
    }

    public function subscribers()
    {
        return $this->hasMany(PortalUser::class);
    }

    public function payments()
    {
        return $this->hasMany(PlanPayment::class);
    }

    public function upgradeRequests()
    {
        return $this->hasMany(PlanUpgradeRequest::class);
    }

    /** Whether this is the highest-order active plan — drives whether the Upgrade CTA still shows. */
    public function isTopTier(): bool
    {
        $maxOrderIndex = static::active()->max('order_index');

        return $maxOrderIndex !== null && (int) $this->order_index === (int) $maxOrderIndex;
    }

    public function getTranslation($attribute, $lang = null)
    {
        $lang = $lang ?? app()->getLocale();
        return $this->translations[$lang][$attribute] ?? ($this->translations[config('app.fallback_locale')][$attribute] ?? null);
    }

    public function getFeaturesAttribute()
    {
        return $this->getTranslation('features') ?? [];
    }

    public function isUnlimited(): bool
    {
        return $this->property_limit === null;
    }

    /**
     * Paid plans grant property_limit new listings per calendar month (deleting one doesn't hand
     * the slot back, and unused slots don't carry over); the free plan's property_limit is a cap
     * on listings held at once.
     */
    public function listingsPerMonth(): bool
    {
        return $this->billing_cycle !== 'free';
    }

    public const INTERVALS = ['monthly', 'yearly'];

    public function hasYearly(): bool
    {
        return $this->yearly_price !== null && (float) $this->yearly_price > 0;
    }

    /** Price for one billing period of the given interval (`price` is the monthly price). */
    public function priceFor(string $interval = 'monthly'): float
    {
        return $interval === 'yearly' && $this->hasYearly() ? (float) $this->yearly_price : (float) $this->price;
    }

    /** How much cheaper yearly is than 12 × monthly, as a whole percentage (0 if no yearly option). */
    public function yearlySavingsPercent(): int
    {
        $twelveMonths = (float) $this->price * 12;

        return $this->hasYearly() && $twelveMonths > 0
            ? (int) round((1 - (float) $this->yearly_price / $twelveMonths) * 100)
            : 0;
    }

    public function includesFeatured(): bool
    {
        return (int) $this->featured_per_month > 0;
    }

    /** true = featured_per_month is a monthly allowance; false = how many can be featured at once. */
    public function featuredPerMonth(): bool
    {
        return $this->featured_period === 'month';
    }

    /**
     * Website advertising (CRM › Advertisements): ad_max_hours is the longest single booking — 0 means
     * the plan has no advertising at all; ads_per_month are included, more are paid with credits.
     */
    public function includesAds(): bool
    {
        return (int) $this->ad_max_hours > 0;
    }

    /** "6 hours", "1 day", "3 days". */
    public static function adDurationLabel(int $hours): string
    {
        return $hours >= 24 && $hours % 24 === 0
            ? ($hours / 24) . ' day' . ($hours === 24 ? '' : 's')
            : $hours . ' hour' . ($hours === 1 ? '' : 's');
    }

    /** null = unlimited team agents, 0 = team accounts not included. */
    public function agentsUnlimited(): bool
    {
        return $this->agent_limit === null;
    }

    /**
     * The plan's enforced entitlements as pricing-card lines, generated from the real limits so
     * the card can never disagree with what's enforced: [text, included?].
     */
    public function entitlementLines(): array
    {
        $featured = $this->includesFeatured()
            ? $this->featured_per_month . ' premium listing' . ($this->featured_per_month === 1 ? '' : 's')
                . ($this->featuredPerMonth() ? ' / month' : '')
                . ($this->featured_max_days ? ' (max ' . $this->featured_max_days . ' days)' : '')
            : 'Premium listings';

        // Website advertising: what's included, how long one ad can run, and its report — or one crossed-out line.
        $ads = $this->includesAds()
            ? [
                [(int) $this->ads_per_month > 0
                    ? $this->ads_per_month . ' website banner ad' . ($this->ads_per_month === 1 ? '' : 's') . ' / month'
                    : 'Website banner ads (paid with credits)', true],
                ['Ads run up to ' . self::adDurationLabel((int) $this->ad_max_hours) . ' each', true],
                ['Ad impressions & clicks report', true],
            ]
            : [['Website banner ads', false]];

        $agents = match (true) {
            $this->agentsUnlimited() => 'Unlimited team agents',
            (int) $this->agent_limit > 0 => 'Add up to ' . $this->agent_limit . ' team agent' . ($this->agent_limit === 1 ? '' : 's'),
            default => 'Team agent accounts',
        };

        $gated = collect(self::GATED_FEATURES)->map(fn ($label, $key) => [
            $key === 'walkthrough' && $this->allows($key) ? $this->walkthroughLine() : $label,
            $this->allows($key),
        ])->values()->all();

        return [
            [$this->isUnlimited() ? 'Unlimited listings' : $this->property_limit . ' listings' . ($this->listingsPerMonth() ? ' / month' : ''), true],
            [$featured, $this->includesFeatured()],
            ...$ads,
            [$agents, $this->agentsUnlimited() || (int) $this->agent_limit > 0],
            ['Leads reports & analytics', (bool) $this->reports_access],
            ...$gated,
        ];
    }

    /** Pricing-card line for the cinematic walkthrough allowance. */
    public function walkthroughLine(): string
    {
        $n = (int) $this->walkthroughs_per_month;

        return $n > 0
            ? $n . ' cinematic walkthrough video' . ($n === 1 ? '' : 's') . ' / month'
            : 'Cinematic walkthrough videos (paid with credits)';
    }

    public function scopeActive($query)
    {
        return $query->where('status', true);
    }

    public function scopeFree($query)
    {
        return $query->where('billing_cycle', 'free');
    }

    /**
     * New agent/company accounts default onto this plan; admin upgrades manually later.
     */
    public static function defaultFree(): ?self
    {
        return static::active()->free()->orderBy('order_index')->first();
    }
}
