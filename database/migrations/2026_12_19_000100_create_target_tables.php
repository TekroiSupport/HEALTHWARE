<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Targets per Sales Exec and month, overall and by principal (docs/SPEC.md section 15),
 * every change to them, and the months Finance has locked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('targets', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->foreignId('user_id')->constrained();
            $table->char('month', 7);                                  // Y-m
            $table->foreignId('principal_id')->nullable()->constrained(); // null: the overall value target
            $table->decimal('value', 15, 2)->default(0);
            $table->decimal('quantity', 10, 2)->nullable();             // by principal only
            $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['company', 'month']);
            $table->index(['user_id', 'month']);
        });

        Schema::create('target_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->char('month', 7);
            $table->unsignedBigInteger('principal_id')->nullable();
            $table->decimal('from_value', 15, 2)->nullable();
            $table->decimal('to_value', 15, 2);
            $table->decimal('from_quantity', 10, 2)->nullable();
            $table->decimal('to_quantity', 10, 2)->nullable();
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
        });

        Schema::create('target_locks', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->char('month', 7);
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('locked_at');
            $table->unique(['company', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('target_locks');
        Schema::dropIfExists('target_events');
        Schema::dropIfExists('targets');
    }
};
