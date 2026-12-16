<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Listing payment plan (CRM listing form › Specifications) for the property page's AI Overview:
 * `payment_plan` = [{label, percent, due}] milestones (e.g. 20% on booking, 50% during construction,
 * 30% on handover) and `handover_date` (free text such as "Q4 2027").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_details', function (Blueprint $table) {
            if (!Schema::hasColumn('property_details', 'payment_plan')) {
                $table->json('payment_plan')->nullable()->after('cheques');
            }
            if (!Schema::hasColumn('property_details', 'handover_date')) {
                $table->string('handover_date', 40)->nullable()->after('payment_plan');
            }
        });
    }

    public function down(): void
    {
        Schema::table('property_details', function (Blueprint $table) {
            foreach (['handover_date', 'payment_plan'] as $column) {
                if (Schema::hasColumn('property_details', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
