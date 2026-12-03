<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The audit log (docs/SPEC.md section 23.8): every Admin change, with who, when, old and new.
 * Rows are only ever added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 20);                 // created | changed | retired | restored | password reset …
            $table->string('kind', 30);                   // User, Picklist, …
            $table->string('target_type', 60)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('target_label', 200);
            $table->json('old')->nullable();
            $table->json('new')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company', 'created_at']);
            $table->index(['kind', 'created_at']);
            $table->index(['target_type', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
