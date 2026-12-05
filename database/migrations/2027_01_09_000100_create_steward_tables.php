<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The steward queue (docs/SPEC.md section 23.5): merges, with what the merged record held, and
 * pairs marked "different" so they are not offered again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_merges', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('kind', 10);                     // account | doctor
            $table->unsignedBigInteger('kept_id');
            $table->unsignedBigInteger('merged_id');
            $table->string('merged_name', 150);
            $table->json('snapshot');                       // the merged record as it was, and what moved
            $table->string('reason', 250)->nullable();
            $table->foreignId('merged_by')->constrained('users');
            $table->timestamps();
            $table->index(['kind', 'merged_id']);
        });

        Schema::create('duplicate_dismissals', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10);
            $table->unsignedBigInteger('low_id');
            $table->unsignedBigInteger('high_id');
            $table->foreignId('dismissed_by')->constrained('users');
            $table->timestamps();
            $table->unique(['kind', 'low_id', 'high_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duplicate_dismissals');
        Schema::dropIfExists('record_merges');
    }
};
