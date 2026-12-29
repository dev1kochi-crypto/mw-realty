<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The house ad "Off-Plan Projects in Dubai" linked to every off-plan listing in the UAE. Point it at
 * the same Dubai off-plan search as the footer's "Off-Plan in Dubai". Only an ad still on the old
 * link is changed, so a link edited in the CRM is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('ads')
            ->whereNull('portal_user_id')
            ->where('link_url', '/properties?category=off_plan')
            ->where('translations->en->title', 'Off-Plan Projects in Dubai')
            ->update(['link_url' => '/properties?completion_status=off_plan&location=Dubai']);
    }

    public function down(): void
    {
        // Data correction only.
    }
};
