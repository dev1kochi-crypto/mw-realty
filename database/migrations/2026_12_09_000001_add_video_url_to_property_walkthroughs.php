<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The finished film: all clips joined into one Cloudinary video (null = play the clips one after another). */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('property_walkthroughs', 'video_url')) {
            Schema::table('property_walkthroughs', function (Blueprint $table) {
                $table->string('video_url', 500)->nullable()->after('segments');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('property_walkthroughs', 'video_url')) {
            Schema::table('property_walkthroughs', function (Blueprint $table) {
                $table->dropColumn('video_url');
            });
        }
    }
};
