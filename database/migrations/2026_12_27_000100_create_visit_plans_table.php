<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Week plans and visit check-in (docs/SPEC.md sections 14 and 23.7, decision D12).
 * A plan's visits are site-visit activities carrying the plan's id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visit_plans', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->date('week_start');                          // a Monday
            $table->string('status', 10)->default('DRAFT');      // VisitPlanRules
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('return_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['owner_id', 'week_start']);
            $table->index(['status', 'week_start']);
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->foreignId('visit_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->string('visit_purpose', 40)->nullable();     // lookup visit_purpose
            $table->string('unplanned_reason', 40)->nullable();  // lookup unplanned_visit_reason
            $table->timestamp('checked_in_at')->nullable();
            $table->string('check_in_method', 10)->nullable();   // GPS | NO_FIX
            $table->decimal('check_in_lat', 9, 6)->nullable();
            $table->decimal('check_in_lng', 9, 6)->nullable();
            $table->unsignedInteger('check_in_accuracy_m')->nullable();
            $table->string('check_in_note', 250)->nullable();

            $table->index(['owner_id', 'checked_in_at']);
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropIndex(['owner_id', 'checked_in_at']);
            $table->dropConstrainedForeignId('visit_plan_id');
            $table->dropColumn(['visit_purpose', 'unplanned_reason', 'checked_in_at', 'check_in_method', 'check_in_lat', 'check_in_lng', 'check_in_accuracy_m', 'check_in_note']);
        });
        Schema::dropIfExists('visit_plans');
    }
};
