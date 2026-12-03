<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Changes made on the field app offline, as they reached the server (docs/SPEC.md section 14).
 * The phone's id for each change makes sending it twice harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('field_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('client_id');
            $table->string('kind', 20);                       // SyncRules::KINDS
            $table->string('status', 10);                     // applied | conflict | failed
            $table->timestamp('made_at')->nullable();         // on the phone
            $table->json('payload');
            $table->json('result')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'client_id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('field_changes');
    }
};
