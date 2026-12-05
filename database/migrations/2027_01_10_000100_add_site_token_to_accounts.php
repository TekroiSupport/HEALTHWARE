<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The code in a hospital's site QR (docs/SPEC.md section 14): scanning it checks the visit in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('site_token', 40)->nullable()->unique();
            $table->timestamp('site_token_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropUnique(['site_token']);
            $table->dropColumn(['site_token', 'site_token_at']);
        });
    }
};
