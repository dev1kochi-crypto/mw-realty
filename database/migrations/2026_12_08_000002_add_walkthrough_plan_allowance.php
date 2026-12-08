<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cinematic walkthroughs become a plan feature: plans.plan_features gets `walkthrough`, and
 * plans.walkthroughs_per_month says how many are included each month (once used, more are paid with
 * credits). Paid plans start at 5 / 10 / 20 / 30 by price — Super Admin changes them in CMS › Plans.
 * property_walkthroughs.credit_transaction_id links a credit-paid run to its spend (refunded if it fails).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedInteger('walkthroughs_per_month')->default(0)->after('ad_max_hours');
        });
        Schema::table('property_walkthroughs', function (Blueprint $table) {
            $table->unsignedBigInteger('credit_transaction_id')->nullable()->after('requested_by');
            $table->unsignedInteger('credits')->default(0)->after('credit_transaction_id');
            $table->timestamp('refunded_at')->nullable()->after('credits');
        });

        $allowances = [5, 10, 20, 30];
        $plans = DB::table('plans')->where('billing_cycle', '!=', 'free')->where('price', '>', 0)->orderBy('price')->get();
        foreach ($plans->values() as $i => $plan) {
            $features = json_decode($plan->plan_features ?: '[]', true) ?: [];
            if (!in_array('walkthrough', $features, true)) {
                $features[] = 'walkthrough';
            }
            DB::table('plans')->where('id', $plan->id)->update([
                'plan_features' => json_encode(array_values($features)),
                'walkthroughs_per_month' => $allowances[min($i, count($allowances) - 1)],
            ]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('plans')->get() as $plan) {
            $features = array_values(array_diff(json_decode($plan->plan_features ?: '[]', true) ?: [], ['walkthrough']));
            DB::table('plans')->where('id', $plan->id)->update(['plan_features' => json_encode($features)]);
        }
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('walkthroughs_per_month'));
        Schema::table('property_walkthroughs', fn (Blueprint $table) => $table->dropColumn(['credit_transaction_id', 'credits', 'refunded_at']));
    }
};
