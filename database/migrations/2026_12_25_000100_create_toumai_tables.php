<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Toumai programme after a robotic sale (docs/SPEC.md section 23.5): one programme per
 * site, its steps R1 to R5, its instruments and the cases done.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('toumai_programmes', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->foreignId('opportunity_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();   // the Sales Exec
            $table->foreignId('cae_id')->nullable()->constrained('users')->nullOnDelete();     // the Clinical Apps engineer
            $table->string('step', 4)->default('R1');                                          // R1..R5, LIVE
            $table->json('survey')->nullable();                                                // survey item code => OK | PENDING | ACTION
            $table->date('first_case_on')->nullable();
            $table->unsignedSmallInteger('surgeons_trained')->default(0);
            $table->unsignedSmallInteger('theatre_trained')->default(0);
            $table->unsignedSmallInteger('committed_cases')->nullable();                       // per month
            $table->date('live_on')->nullable();
            $table->timestamps();
            $table->index(['company', 'step']);
        });

        Schema::create('toumai_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('toumai_programme_id')->constrained()->cascadeOnDelete();
            $table->string('step', 4);
            $table->date('done_on');
            $table->string('note', 500)->nullable();
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('toumai_instruments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('toumai_programme_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('serial', 50)->nullable();
            $table->unsignedSmallInteger('max_uses');
            $table->timestamps();
        });

        Schema::create('toumai_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('toumai_programme_id')->constrained()->cascadeOnDelete();
            $table->date('done_on');
            $table->string('surgeon', 120);
            $table->string('procedure', 150);
            $table->string('remarks', 500)->nullable();
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['toumai_programme_id', 'done_on']);
        });

        Schema::create('toumai_case_instruments', function (Blueprint $table) {
            $table->foreignId('toumai_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('toumai_instrument_id')->constrained()->restrictOnDelete();
            $table->primary(['toumai_case_id', 'toumai_instrument_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('toumai_case_instruments');
        Schema::dropIfExists('toumai_cases');
        Schema::dropIfExists('toumai_instruments');
        Schema::dropIfExists('toumai_steps');
        Schema::dropIfExists('toumai_programmes');
    }
};
