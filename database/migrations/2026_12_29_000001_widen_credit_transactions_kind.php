<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** `kind` held 10 letters, too short for "walkthrough": paying for a walkthrough with credits failed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_transactions', function (Blueprint $table) {
            $table->string('kind', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Not narrowed again: rows with a longer kind would be cut or refused.
    }
};
