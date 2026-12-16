<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Cross-border comparison: the countries a visitor can pick on /cross-border-compare, and where each
 * country's listings come from ("local" = this database, "remote" = another country website's feed).
 * Also gives each listing a country (properties.country_code — empty = this site's home country), so
 * one database can hold several countries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cross_border_countries', function (Blueprint $table) {
            $table->id();
            $table->string('code', 2)->unique();          // ISO 3166-1 alpha-2, e.g. AE, IN, GB
            $table->string('name', 80);
            $table->string('flag', 16)->nullable();       // emoji flag, e.g. 🇦🇪
            $table->string('currency', 3);                // the currency its listings are priced in
            $table->string('source', 10)->default('local'); // local | remote
            $table->string('base_url')->nullable();       // remote: https://other-country-site.com
            $table->text('api_key')->nullable();          // remote: its feed key (encrypted)
            $table->boolean('status')->default(true);
            $table->unsignedInteger('order_index')->default(0);
            $table->timestamps();
        });

        Schema::table('properties', function (Blueprint $table) {
            $table->string('country_code', 2)->nullable()->index()->after('emirate');
        });

        $now = now();
        DB::table('cross_border_countries')->insert([
            'code' => strtoupper((string) config('cross_border.home_country', 'AE')),
            'name' => 'United Arab Emirates', 'flag' => '🇦🇪', 'currency' => 'AED', 'source' => 'local',
            'status' => true, 'order_index' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $permissions = collect(['view', 'create', 'edit', 'delete'])
            ->map(fn ($action) => Permission::firstOrCreate(['name' => "cross-border.{$action}", 'guard_name' => 'cms']));
        Role::where('name', 'superadmin')->where('guard_name', 'cms')->first()?->givePermissionTo($permissions);
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->dropIndex(['country_code']);
            $table->dropColumn('country_code');
        });
        Schema::dropIfExists('cross_border_countries');
        Permission::where('guard_name', 'cms')->where('name', 'like', 'cross-border.%')->delete();
    }
};
