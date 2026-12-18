<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spam Enquiries: website form submissions the spam checks held back (App\Services\Spam\SpamGuard),
 * plus the admin-editable rules those checks use. A held submission keeps everything needed to
 * replay it as a normal enquiry/lead when an admin marks it "Not spam".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('spam_submissions', function (Blueprint $table) {
            $table->id();
            $table->string('form', 60);                    // SpamGuard::FORMS key — which form it came from
            $table->string('status', 20)->index();         // review = maybe a real person, spam = almost certainly a bot
            $table->unsignedSmallInteger('score')->default(0);
            $table->json('reasons')->nullable();           // why it was held, in plain words
            $table->string('name')->nullable();
            $table->string('email')->nullable()->index();
            $table->string('phone', 60)->nullable();
            $table->text('message')->nullable();
            $table->json('payload');                       // the submitted fields, to replay on "Not spam"
            $table->json('files')->nullable();             // uploads kept on the private disk (careers CV)
            $table->json('meta')->nullable();              // page URL, route params, signed-in user, user agent
            $table->string('ip', 45)->nullable();
            $table->timestamps();
            $table->index('created_at');
        });

        Schema::create('spam_rules', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30);                    // keyword, email_domain, blocked_sender, trusted_sender
            $table->string('value');
            $table->timestamps();
            $table->unique(['type', 'value']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spam_rules');
        Schema::dropIfExists('spam_submissions');
    }
};
