<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account 360 summaries (docs/SPEC.md section 17), kept a day per account and viewer: each viewer's
 * summary holds only what they may see.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('summary');                 // the AI's paragraph, or the standard lines joined by new lines
            $table->string('next_step', 300)->nullable();
            $table->boolean('by_ai')->default(false);
            $table->json('facts');
            $table->timestamp('generated_at');
            $table->timestamps();
            $table->unique(['account_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_summaries');
    }
};
