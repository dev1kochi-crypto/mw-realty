<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CRM › Ads (ported from LeadSnap): an agency's / agent's own ad accounts on Meta (Facebook & Instagram),
 * Google Ads and Microsoft Advertising, each connected with its own OAuth sign-in.
 *  - ad_connections:     one connected ad account (tokens encrypted, lead settings, webhook secret)
 *  - ad_leads:           leads lead-form ads collected, kept as received so each is imported once
 *  - ad_campaign_drafts: new campaigns saved in the CRM before they are published to the platform
 * Facebook Pages for lead delivery stay in Integrations › Facebook (facebook_page_connections).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_connections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('portal_user_id')->constrained('portal_users')->cascadeOnDelete();
            $t->string('provider', 20);                        // meta | google | microsoft
            $t->string('external_account_id')->nullable();     // the chosen ad account; null until picked
            $t->string('name')->nullable();
            $t->string('currency', 3)->nullable();
            $t->text('access_token')->nullable();              // encrypted cast
            $t->text('refresh_token')->nullable();             // encrypted cast
            $t->timestamp('expires_at')->nullable();
            $t->longText('meta')->nullable();                  // encrypted json: accounts list, Meta page tokens, provider ids
            $t->string('webhook_token', 64)->unique();         // secret in lead-delivery URLs
            $t->foreignId('agent_id')->nullable()->constrained('portal_users')->nullOnDelete();   // agency agent who gets its ad leads (null: assignment rules)
            $t->string('status', 20)->default('active');       // active | needs_reconnect
            $t->string('connected_by')->nullable();
            $t->timestamp('leads_synced_at')->nullable();      // Meta: lead forms were read up to here
            $t->string('sync_error')->nullable();              // the last lead-sync failure
            $t->timestamp('last_synced_at')->nullable();       // the last successful read
            $t->string('last_error')->nullable();              // why the last hourly sync failed
            $t->timestamps();
            $t->index('portal_user_id');
            $t->unique(['portal_user_id', 'provider', 'external_account_id'], 'ad_connections_owner_account_unique');
        });

        Schema::create('ad_leads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('portal_user_id')->constrained('portal_users')->cascadeOnDelete();
            $t->foreignId('ad_connection_id')->nullable()->constrained()->nullOnDelete();
            $t->string('provider', 20);                 // meta | google | microsoft
            $t->string('external_id');                  // the platform's lead id
            $t->json('answers');                        // [{key, label, value}] as the form collected them
            $t->json('info')->nullable();               // campaign / form / ad names and ids
            $t->boolean('is_test')->default(false);
            $t->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $t->foreignId('duplicate_of')->nullable()->constrained('leads')->nullOnDelete();
            $t->string('error')->nullable();            // why it is not a lead yet
            $t->dateTime('submitted_at')->nullable();
            $t->timestamps();
            $t->unique(['portal_user_id', 'provider', 'external_id'], 'ad_leads_owner_external_unique');
            $t->index(['ad_connection_id', 'submitted_at'], 'ad_leads_connection_submitted_index');
        });

        Schema::create('ad_campaign_drafts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('portal_user_id')->constrained('portal_users')->cascadeOnDelete();
            $t->foreignId('ad_connection_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->json('data');                           // the New campaign form as filled in (no image file)
            $t->string('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_campaign_drafts');
        Schema::dropIfExists('ad_leads');
        Schema::dropIfExists('ad_connections');
    }
};
