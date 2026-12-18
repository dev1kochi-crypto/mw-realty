<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRM › Ads groundwork (the ad accounts themselves are in ad_connections, 2026_12_18_000003).
 *
 * facebook_leads gets the lead's campaign / ad set ids, so each campaign's "Leads received" can be
 * counted from the CRM's own leads.
 *
 * Plan feature `facebook_ads` goes to the plans that already include every other gated section.
 */
return new class extends Migration
{
    private const PREVIOUS_ALL = ['lead_insights', 'property_insights', 'listing_settings', 'facebook', 'property_finder', 'agent_insights', 'market_demand'];

    public function up(): void
    {
        Schema::table('facebook_leads', function (Blueprint $table) {
            $table->string('campaign_id', 40)->nullable()->after('ad_name');
            $table->string('adset_id', 40)->nullable()->after('campaign_id');
            $table->index('campaign_id');
        });

        DB::table('plans')->where('billing_cycle', '!=', 'free')->get(['id', 'plan_features'])
            ->each(function ($plan) {
                $features = json_decode((string) $plan->plan_features, true) ?: [];
                if (array_diff(self::PREVIOUS_ALL, $features) || in_array('facebook_ads', $features, true)) {
                    return;
                }
                DB::table('plans')->where('id', $plan->id)->update(['plan_features' => json_encode([...$features, 'facebook_ads'])]);
            });
    }

    public function down(): void
    {
        DB::table('plans')->get(['id', 'plan_features'])->each(function ($plan) {
            $features = json_decode((string) $plan->plan_features, true) ?: [];
            if (in_array('facebook_ads', $features, true)) {
                DB::table('plans')->where('id', $plan->id)->update(['plan_features' => json_encode(array_values(array_diff($features, ['facebook_ads'])))]);
            }
        });

        Schema::table('facebook_leads', function (Blueprint $table) {
            $table->dropIndex(['campaign_id']);
            $table->dropColumn(['campaign_id', 'adset_id']);
        });
    }
};
