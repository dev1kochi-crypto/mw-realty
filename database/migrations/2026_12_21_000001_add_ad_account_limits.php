<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ads › Ad accounts gets a per-plan limit: plans.ad_accounts_per_platform is how many ad accounts the
 * plan includes on EACH platform (Meta, Google Ads, Microsoft Advertising). Past it, one more account on
 * a platform is bought with credits (credit_settings.ad_account_credits each); every purchase is a row in
 * ad_account_extras, and the slot stays the account's (disconnecting and connecting another reuses it).
 *
 * Starting values (Super Admin changes them in CMS › Plans): Pro 1, Business 2, Enterprise 3 per platform —
 * Pro gets the Ads feature for the first time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedInteger('ad_accounts_per_platform')->default(0)->after('walkthroughs_per_month');
        });
        Schema::table('credit_settings', function (Blueprint $table) {
            $table->unsignedInteger('ad_account_credits')->default(100)->after('max_topup');
        });
        Schema::create('ad_account_extras', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('portal_user_id')->index();
            $table->string('provider', 20);
            $table->unsignedBigInteger('credit_transaction_id')->nullable();
            $table->unsignedInteger('credits')->default(0);
            $table->string('bought_by')->nullable();
            $table->timestamps();
            $table->index(['portal_user_id', 'provider']);
        });

        $names = ['pro' => 1, 'business' => 2, 'enterprise' => 3];
        foreach (DB::table('plans')->get() as $plan) {
            $name = strtolower(trim((string) (json_decode($plan->translations ?: '[]', true)['en']['name'] ?? '')));
            if (!isset($names[$name])) {
                continue;
            }
            $features = json_decode($plan->plan_features ?: '[]', true) ?: [];
            in_array('facebook_ads', $features, true) || $features[] = 'facebook_ads';
            DB::table('plans')->where('id', $plan->id)->update([
                'plan_features' => json_encode(array_values($features)),
                'ad_accounts_per_platform' => $names[$name],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_account_extras');
        Schema::table('credit_settings', fn (Blueprint $table) => $table->dropColumn('ad_account_credits'));
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('ad_accounts_per_platform'));
    }
};
